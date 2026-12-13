"""Turning the ERP's packings into evidence files.

For each packing the ERP reports (GET /jobs), once it has ended and the
post-roll has been recorded:

* one video per camera at the table, from `pre_roll` seconds before the
  label scan that opened it to `post_roll` seconds after it ended;
* for a sealed packing, the photographs the ERP requires
  (EvidenceService::missingEvidence):
    - open_photo   from the first overview camera, when the last product went in
    - label_photo  from the label camera (else the overview), at the final label scan
    - sealed_photo from the first overview camera, just after the seal.

Then the files are queued for sending, and the visual check runs if the
table has it switched on.
"""

from __future__ import annotations

import logging
from pathlib import Path
from typing import Any, Callable

from packing_agent import segments
from packing_agent.clipper import ClipError, cut_video, extract_photo, sha256_file
from packing_agent.clock import Clock, now_ms
from packing_agent.config import Config
from packing_agent.store import Store

log = logging.getLogger(__name__)

GIVE_UP_WAITING_MS = 90_000      # a camera that has not caught up by then is cut with a gap
SEALED_PHOTO_DELAY_MS = 1500
OPEN_PHOTO_FALLBACK_MS = 2000


def photo_plan(job: dict[str, Any], roles: dict[int, str]) -> list[tuple[str, int, int]]:
    """(kind, camera_id, server_ms) for the photographs a sealed packing needs."""
    if job.get("state") != "sealed" or not job.get("sealed_at_ms"):
        return []
    cams = [int(c) for c in job.get("camera_ids") or []]
    if not cams:
        return []
    overview = next((c for c in cams if roles.get(c) == "overview"), cams[0])
    label = next((c for c in cams if roles.get(c) == "label"), overview)
    sealed = int(job["sealed_at_ms"])
    opened = int(job["all_in_at_ms"]) if job.get("all_in_at_ms") else sealed - OPEN_PHOTO_FALLBACK_MS
    return [
        ("open_photo", overview, opened),
        ("label_photo", label, sealed),
        ("sealed_photo", overview, sealed + SEALED_PHOTO_DELAY_MS),
    ]


def clip_window(job: dict[str, Any], clock: Clock, max_clip_minutes: int) -> tuple[int, int, bool]:
    """(start, end) on the PC clock, and whether it had to be shortened."""
    start = clock.to_local(int(job["started_at_ms"])) - int(job.get("pre_roll_seconds") or 5) * 1000
    end = clock.to_local(int(job["ended_at_ms"])) + int(job.get("post_roll_seconds") or 3) * 1000
    limit = max(1, max_clip_minutes) * 60_000
    if end - start > limit:
        return start, start + limit, True
    return start, end, False


class JobRunner:
    def __init__(self, cfg: Config, store: Store, clock: Clock, directory_of: Callable[[int], Path],
                 analyse: Callable[[dict[str, Any], dict[int, Path], Path], dict[str, Any]] | None = None,
                 collect: Callable[[dict[str, Any], Path, int], None] | None = None) -> None:
        self.cfg = cfg
        self.store = store
        self.clock = clock
        self.directory_of = directory_of
        self.analyse = analyse
        self.collect = collect

    def handle(self, jobs: list[dict[str, Any]], config: dict[str, Any]) -> int:
        if not self.clock.known:
            return 0  # cutting needs the ERP's time first
        settings = config.get("settings") or {}
        cameras = {int(c["id"]): c for st in config.get("stations", []) for c in st.get("cameras", [])}
        done = 0
        for job in jobs:
            if job.get("state") == "open" or not job.get("ended_at_ms"):
                continue
            known = self.store.session(job["uuid"])
            if known and known["state"] != "cutting":
                continue
            if not self._ready(job, settings):
                continue
            try:
                self.cut(job, settings, cameras)
                done += 1
            except Exception:  # one bad packing must not stop the others
                log.exception("packing %s could not be cut", job.get("uuid"))
        return done

    def _ready(self, job: dict[str, Any], settings: dict[str, Any]) -> bool:
        _, end, _ = clip_window(job, self.clock, int(settings.get("max_clip_minutes") or 20))
        now = now_ms()
        if now - end > GIVE_UP_WAITING_MS:
            return True
        seg = int(settings.get("segment_seconds") or 2)
        for cam in job.get("camera_ids") or []:
            segs = segments.index(self.directory_of(int(cam)), now, seg)
            until = segments.covered_until(segs)
            if until is None or until < end:
                return False
        return True

    def cut(self, job: dict[str, Any], settings: dict[str, Any], cameras: dict[int, dict[str, Any]]) -> None:
        uuid = job["uuid"]
        roles = {cid: str(c.get("role") or "overview") for cid, c in cameras.items()}
        names = {cid: str(c.get("name") or f"camera {cid}") for cid, c in cameras.items()}
        out = self.cfg.work_dir / uuid
        self.store.start_session(uuid, now_ms())
        seg_seconds = int(settings.get("segment_seconds") or 2)
        start, end, shortened = clip_window(job, self.clock, int(settings.get("max_clip_minutes") or 20))
        if shortened:
            self.store.add_problem(uuid, f"Packing longer than {settings.get('max_clip_minutes') or 20} minutes: video kept from the start only")
        to_server = self.clock.to_server
        videos: dict[int, Path] = {}
        clip_starts: dict[int, int] = {}  # server ms of each video's first frame (to within a key-frame interval)

        for cam in [int(c) for c in job.get("camera_ids") or []]:
            segs = segments.index(self.directory_of(cam), now_ms(), seg_seconds)
            target = out / f"video-cam{cam}.mp4"
            try:
                clip = cut_video(self.cfg.ffmpeg, segs, start, end, target)
            except ClipError as e:
                self.store.add_problem(uuid, f"No video from {names.get(cam, cam)}: {e}")
                continue
            videos[cam] = clip.path
            clip_starts[cam] = to_server(clip.start_ms)
            self.store.add_upload(uuid, "video", cam, clip.path, clip.path.stat().st_size, sha256_file(clip.path), {
                "started_at_ms": to_server(clip.start_ms),
                "ended_at_ms": to_server(clip.end_ms),
                "duration_ms": clip.duration_ms,
                "gaps": [g.as_dict(to_server) for g in clip.gaps],
                "extra": {"segments": clip.segments, "requested_from_ms": to_server(start), "requested_to_ms": to_server(end),
                          "clock_offset_ms": self.clock.offset_ms},
            })

        for kind, cam, at_server in photo_plan(job, roles):
            segs = segments.index(self.directory_of(cam), now_ms(), seg_seconds)
            target = out / f"{kind}-cam{cam}.jpg"
            try:
                taken = extract_photo(self.cfg.ffmpeg, segs, self.clock.to_local(at_server), target)
            except ClipError as e:
                self.store.add_problem(uuid, f"No {kind.replace('_', ' ')} from {names.get(cam, cam)}: {e}")
                continue
            self.store.add_upload(uuid, kind, cam, target, target.stat().st_size, sha256_file(target), {
                "started_at_ms": to_server(taken), "ended_at_ms": to_server(taken), "duration_ms": 0,
                "extra": {"requested_at_ms": at_server, "taken_at_ms": to_server(taken)},
            })

        if job.get("ai_enabled") and job.get("state") == "sealed":
            self._visual_check({**job, "clip_starts_ms": clip_starts, "cameras": cameras}, videos, out)
        if self.collect is not None and job.get("state") == "sealed":
            overview = next((c for c in videos if roles.get(c) == "overview"), next(iter(videos), None))
            if overview is not None:
                try:
                    self.collect(job, videos[overview], clip_starts[overview])
                except Exception:
                    log.exception("dataset frames for %s", uuid)

        self.store.set_session_state(uuid, "queued")
        log.info("packing %s cut: %d video(s), queued for sending", uuid, len(videos))

    def _visual_check(self, job: dict[str, Any], videos: dict[int, Path], out: Path) -> None:
        uuid = job["uuid"]
        if self.analyse is None:
            result = {"status": "needs_review", "confidence": 0.0,
                      "findings": ["The visual check is switched on for this table but not installed on the recording PC"]}
        elif not videos:
            result = {"status": "needs_review", "confidence": 0.0, "findings": ["No video to check"]}
        else:
            try:
                result = self.analyse(job, videos, out)
            except Exception as e:
                log.exception("visual check %s", uuid)
                result = {"status": "needs_review", "confidence": 0.0, "findings": [f"The visual check failed: {e}"[:300]]}
        self.store.set_ai(uuid, "pending", result)
