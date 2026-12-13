"""Cutting a packing's video and photographs out of the rolling buffer."""

from __future__ import annotations

import hashlib
import json
import logging
import subprocess
from dataclasses import dataclass, field
from pathlib import Path

from packing_agent.segments import Gap, Segment, segment_at, select

log = logging.getLogger(__name__)


class ClipError(Exception):
    pass


@dataclass
class Clip:
    path: Path
    start_ms: int          # PC clock: first frame of the first segment used
    end_ms: int
    gaps: list[Gap] = field(default_factory=list)
    segments: int = 0

    @property
    def duration_ms(self) -> int:
        return self.end_ms - self.start_ms


def sha256_file(path: Path, block: int = 1024 * 1024) -> str:
    h = hashlib.sha256()
    with open(path, "rb") as f:
        while chunk := f.read(block):
            h.update(chunk)
    return h.hexdigest()


def _run(args: list[str], timeout: float) -> None:
    try:
        res = subprocess.run(args, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, timeout=timeout)
    except subprocess.TimeoutExpired as e:
        raise ClipError(f"ffmpeg took longer than {timeout:.0f}s") from e
    except OSError as e:
        raise ClipError(f"ffmpeg could not run: {e}") from e
    if res.returncode != 0:
        raise ClipError(res.stderr.decode("utf-8", "replace").strip().splitlines()[-1:][0] if res.stderr else f"ffmpeg exit {res.returncode}")


def cut_video(ffmpeg: str, segs: list[Segment], start_ms: int, end_ms: int, out: Path) -> Clip:
    """Join the segments covering [start, end] into one MP4 (no re-encoding: the picture is exactly what was recorded)."""
    chosen, gaps = select(segs, start_ms, end_ms)
    if not chosen:
        raise ClipError("Nothing was recorded at that time")
    out.parent.mkdir(parents=True, exist_ok=True)
    listing = out.with_suffix(".txt")
    listing.write_text("".join(f"file '{s.path.as_posix()}'\n" for s in chosen), encoding="utf-8")
    first = chosen[0]
    offset = max(0, start_ms - first.start_ms) / 1000
    length = (min(end_ms, chosen[-1].end_ms) - max(start_ms, first.start_ms)) / 1000
    tmp = out.with_name(out.stem + ".part.mp4")
    _run([ffmpeg, "-hide_banner", "-nostdin", "-loglevel", "error", "-y", "-f", "concat", "-safe", "0",
          # Seeking on the input lands on the key frame at or before the start: the clip
          # may begin a moment early, never a moment late, and never on a broken frame.
          "-ss", f"{offset:.3f}", "-i", str(listing), "-t", f"{max(length, 0.5) + 1:.3f}", "-map", "0", "-c", "copy",
          "-movflags", "+faststart", "-avoid_negative_ts", "make_zero", str(tmp)],
         timeout=600)
    tmp.replace(out)
    listing.unlink(missing_ok=True)
    real_start = max(start_ms, first.start_ms)
    return Clip(out, real_start, real_start + int(length * 1000), gaps, len(chosen))


def extract_photo(ffmpeg: str, segs: list[Segment], at_ms: int, out: Path, max_width: int = 1920, quality: int = 3) -> int:
    """One full-quality frame at (or nearest to) this moment. Returns the moment actually taken (PC clock)."""
    seg = segment_at(segs, at_ms)
    if seg is None:
        raise ClipError("Nothing was recorded at that moment")
    within = min(max(at_ms, seg.start_ms), seg.end_ms)
    # Never ask for the very end of a segment: its last frame sits a frame-interval before it.
    offset = max(0.0, min((within - seg.start_ms) / 1000, seg.duration_ms / 1000 - 0.25))
    out.parent.mkdir(parents=True, exist_ok=True)
    # Seek after decoding (segments are only seconds long): exact frame, and reliable on
    # MPEG-TS whose timestamps do not start at zero.
    _run([ffmpeg, "-hide_banner", "-nostdin", "-loglevel", "error", "-y", "-i", str(seg.path), "-ss", f"{offset:.3f}",
          "-frames:v", "1", "-update", "1", "-vf", f"scale='min({max_width},iw)':-2", "-q:v", str(quality), str(out)], timeout=60)
    if not out.is_file() or out.stat().st_size == 0:
        raise ClipError("No picture at that moment")
    return within


def latest_jpeg(ffmpeg: str, seg: Segment, width: int = 640) -> bytes:
    """A small picture from the end of the newest segment, for the live view."""
    res = subprocess.run([ffmpeg, "-hide_banner", "-nostdin", "-loglevel", "error", "-i", str(seg.path),
                          "-ss", f"{max(0.0, seg.duration_ms / 1000 - 0.5):.3f}", "-frames:v", "1", "-vf", f"scale={width}:-2", "-q:v", "6", "-f", "image2", "-c:v", "mjpeg", "pipe:1"],
                         stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=15)
    if res.returncode != 0 or not res.stdout.startswith(b"\xff\xd8"):
        raise ClipError("Could not take a preview picture")
    return res.stdout


def probe(ffprobe: str, path_or_url: str, timeout: float = 20, rtsp_timeout_us: int = 10_000_000) -> dict:
    args = [ffprobe, "-hide_banner", "-loglevel", "error", "-print_format", "json", "-show_streams", "-select_streams", "v:0"]
    if path_or_url.startswith("rtsp"):
        args += ["-rtsp_transport", "tcp", "-timeout", str(rtsp_timeout_us)]
    args.append(path_or_url)
    res = subprocess.run(args, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=timeout)
    if res.returncode != 0:
        raise ClipError(res.stderr.decode("utf-8", "replace").strip()[-300:] or "ffprobe failed")
    streams = json.loads(res.stdout or b"{}").get("streams") or []
    if not streams:
        raise ClipError("No video in the stream")
    return streams[0]


def fps_of(stream: dict) -> float | None:
    rate = stream.get("avg_frame_rate") or stream.get("r_frame_rate") or ""
    try:
        num, den = rate.split("/")
        return round(int(num) / int(den), 2) if int(den) else None
    except ValueError:
        return None
