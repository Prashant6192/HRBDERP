"""Runs the visual check on a cut packing and gathers training pictures."""

from __future__ import annotations

import json
import logging
from pathlib import Path
from typing import Any

import cv2  # type: ignore

from packing_agent.api import Api
from packing_agent.config import Config
from packing_agent.vision import barcode
from packing_agent.vision.frames import crop, frame_at, iter_frames
from packing_agent.vision.reference import ReferenceLibrary
from packing_agent.vision.verify import Observations, decide

log = logging.getLogger(__name__)


class VisionRunner:
    def __init__(self, cfg: Config, api: Api) -> None:
        self.cfg = cfg
        self.api = api
        self.refs = ReferenceLibrary(api, cfg.references_dir)
        self.detector = None
        if cfg.vision.model_path:
            try:
                from packing_agent.vision.detector import Detector
                self.detector = Detector(cfg.vision.model_path)
            except Exception as e:  # missing ultralytics / bad model file
                log.warning("product detector not loaded (%s): counting on camera is off", e)

    def analyse(self, job: dict[str, Any], videos: dict[int, Path], out: Path) -> dict[str, Any]:
        cams: dict[int, dict[str, Any]] = {int(k): v for k, v in (job.get("cameras") or {}).items()}
        starts: dict[int, int] = {int(k): int(v) for k, v in (job.get("clip_starts_ms") or {}).items()}
        overview = next((c for c in videos if cams.get(c, {}).get("role") == "overview"), next(iter(videos)))
        label_cam = next((c for c in videos if cams.get(c, {}).get("role") == "label"), overview)
        area = cams.get(overview, {}).get("parcel_area")
        every = self.cfg.vision.sample_every_ms

        clip0 = starts.get(overview, int(job["started_at_ms"]))
        seal = int(job["sealed_at_ms"]) - clip0
        all_in = (int(job["all_in_at_ms"]) - clip0) if job.get("all_in_at_ms") else seal - 2000
        self.refs.load()

        seen, frames = barcode.scan(videos[overview], every, 0, seal)
        lab0 = starts.get(label_cam, clip0)
        label_reads, _ = barcode.scan(videos[label_cam], 200, int(job["sealed_at_ms"]) - lab0 - 1500, int(job["sealed_at_ms"]) - lab0 + 2500)

        ids = [int(r["item_id"]) for r in job.get("expected") or []]
        scores: dict[int, float] = {}
        for _, frame in iter_frames(videos[overview], 500, max(0, all_in - 4000), all_in + 500):
            for k, v in self.refs.score(crop(frame, area), ids).items():
                scores[k] = max(scores.get(k, 0.0), v)

        det = None
        if self.detector is not None:
            codes = {str(r.get("code")) for r in job.get("expected") or [] if r.get("code")}
            det = self.detector.run(videos[overview], area, 0, seal, codes)

        obs = Observations(expected=list(job.get("expected") or []), labels=list(job.get("labels") or []), frames=frames,
                           barcodes=dict(seen), label_reads=dict(label_reads), known_products=self.refs.known,
                           reference_scores=scores, detector=det)
        result = decide(obs, self.cfg.vision.min_confidence, self.cfg.vision.reference_min_score)
        (out / "visual-check.json").write_text(json.dumps(result, indent=2), encoding="utf-8")
        return result

    def collect(self, job: dict[str, Any], video: Path, clip_start_ms: int) -> None:
        """A frame just after each product scan, named with what was scanned: raw material for training."""
        from packing_agent.vision.dataset import add_frame
        expected = {int(r["item_id"]): r for r in job.get("expected") or []}
        for i, scan in enumerate(job.get("scans") or []):
            if scan.get("type") != "product_ok" or not scan.get("item_id"):
                continue
            frame = frame_at(video, int(scan["at_ms"]) - clip_start_ms + 300)
            if frame is None:
                continue
            ok, jpg = cv2.imencode(".jpg", frame, [cv2.IMWRITE_JPEG_QUALITY, 92])
            if ok:
                row = expected.get(int(scan["item_id"]), {})
                add_frame(self.cfg.dataset_dir, f"{job['uuid']}_{i}.jpg", jpg.tobytes(),
                          {"session": job["uuid"], "item_id": scan["item_id"], "code": row.get("code"), "name": row.get("name"),
                           "at_ms": scan["at_ms"]})
