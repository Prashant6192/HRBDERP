"""Reading frames from a cut clip (OpenCV)."""

from __future__ import annotations

from pathlib import Path
from typing import Any, Iterator

import cv2  # type: ignore
import numpy as np  # type: ignore  # noqa: F401  (OpenCV needs it)


def iter_frames(video: Path, every_ms: int, from_ms: float = 0, to_ms: float | None = None) -> Iterator[tuple[float, Any]]:
    """(time in the clip in ms, BGR frame) every `every_ms`."""
    cap = cv2.VideoCapture(str(video))
    if not cap.isOpened():
        return
    try:
        fps = cap.get(cv2.CAP_PROP_FPS) or 15.0
        total = cap.get(cv2.CAP_PROP_FRAME_COUNT) or 0
        length_ms = total / fps * 1000 if total else None
        end = to_ms if to_ms is not None else length_ms
        t = max(0.0, from_ms)
        while end is None or t <= end:
            cap.set(cv2.CAP_PROP_POS_MSEC, t)
            ok, frame = cap.read()
            if not ok:
                break
            yield t, frame
            t += every_ms
    finally:
        cap.release()


def frame_at(video: Path, at_ms: float) -> Any | None:
    for _, f in iter_frames(video, 1000, at_ms, at_ms):
        return f
    return None


def crop(frame: Any, area: dict[str, float] | None) -> Any:
    """The parcel area (fractions of the picture, set per camera in the ERP), or the whole frame."""
    if not area:
        return frame
    h, w = frame.shape[:2]
    x, y = int(area["x"] * w), int(area["y"] * h)
    return frame[y:y + max(1, int(area["h"] * h)), x:x + max(1, int(area["w"] * w))]
