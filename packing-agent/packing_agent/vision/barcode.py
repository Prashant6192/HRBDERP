"""Reading barcodes and QR codes on video frames (zxing-cpp if installed, else OpenCV)."""

from __future__ import annotations

from collections import Counter
from pathlib import Path
from typing import Any

import cv2  # type: ignore

from packing_agent.vision.frames import iter_frames

try:  # zxing-cpp reads 1D codes on small/blurry frames far better than OpenCV
    import zxingcpp  # type: ignore
except ImportError:  # pragma: no cover
    zxingcpp = None

_cv_barcode = cv2.barcode.BarcodeDetector() if hasattr(cv2, "barcode") else None
_cv_qr = cv2.QRCodeDetector()


def _strings(value: Any) -> list[str]:
    if isinstance(value, str):
        return [value] if value else []
    if isinstance(value, (list, tuple)):
        out: list[str] = []
        for v in value:
            if isinstance(v, str) and v:
                out.append(v)
            elif isinstance(v, (list, tuple)) and v and all(isinstance(x, str) for x in v):
                out.extend(x for x in v if x)
        return out
    return []


def decode(frame: Any) -> list[str]:
    if zxingcpp is not None:
        return [r.text for r in zxingcpp.read_barcodes(frame) if r.text]
    found: list[str] = []
    gray = cv2.cvtColor(frame, cv2.COLOR_BGR2GRAY) if frame.ndim == 3 else frame
    if _cv_barcode is not None:
        try:
            found += _strings(_cv_barcode.detectAndDecodeMulti(gray)[1])
        except cv2.error:
            pass
    try:
        ok, texts, *_ = _cv_qr.detectAndDecodeMulti(gray)
        if ok:
            found += _strings(texts)
    except cv2.error:
        pass
    return found


def scan(video: Path, every_ms: int, from_ms: float = 0, to_ms: float | None = None) -> tuple[Counter[str], int]:
    """How many sampled frames each code was read in, and how many frames were looked at."""
    seen: Counter[str] = Counter()
    frames = 0
    for _, frame in iter_frames(video, every_ms, from_ms, to_ms):
        frames += 1
        for text in set(decode(frame)):
            seen[text.strip()] += 1
    return seen, frames
