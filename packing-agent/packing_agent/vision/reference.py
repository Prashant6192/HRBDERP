"""Comparing what is on camera with the product master's pictures (ORB features).

A coarse check: it tells "this looks like the right bottle" apart from "this
looks like nothing we know", not two variants with near-identical labels.
"""

from __future__ import annotations

import logging
import time
from pathlib import Path
from typing import Any

import cv2  # type: ignore
import numpy as np  # type: ignore

from packing_agent.api import Api, ApiError

log = logging.getLogger(__name__)
MAX_SIDE = 480


def _prepare(img: Any) -> Any:
    gray = cv2.cvtColor(img, cv2.COLOR_BGR2GRAY) if img.ndim == 3 else img
    h, w = gray.shape[:2]
    scale = MAX_SIDE / max(h, w)
    if scale < 1:
        gray = cv2.resize(gray, (int(w * scale), int(h * scale)))
    return gray


class ReferenceLibrary:
    def __init__(self, api: Api, cache_dir: Path, refresh_seconds: int = 3600) -> None:
        self.api = api
        self.cache_dir = cache_dir
        self.refresh_seconds = refresh_seconds
        self.products: list[dict[str, Any]] = []
        self.known: dict[str, str] = {}
        self._features: dict[int, Any] = {}
        self._loaded = 0.0
        self._orb = cv2.ORB_create(nfeatures=800)
        self._matcher = cv2.BFMatcher(cv2.NORM_HAMMING)

    def load(self) -> None:
        if time.time() - self._loaded < self.refresh_seconds and self.products:
            return
        try:
            self.products = self.api.references()
        except ApiError as e:
            log.warning("product pictures: %s", e)
            return
        self.cache_dir.mkdir(parents=True, exist_ok=True)
        self.known = {}
        for p in self.products:
            for c in (p.get("barcode"), p.get("code")):
                if c:
                    self.known[str(c)] = str(p.get("name") or c)
        self._features = {}
        self._loaded = time.time()

    def _descriptors(self, item_id: int) -> Any | None:
        if item_id in self._features:
            return self._features[item_id]
        path = self.cache_dir / f"{item_id}.img"
        if not path.is_file() or time.time() - path.stat().st_mtime > 86400:
            try:
                data = self.api.reference_image(item_id)
            except ApiError:
                data = None
            if data:
                path.write_bytes(data)
        desc = None
        if path.is_file():
            img = cv2.imdecode(np.frombuffer(path.read_bytes(), np.uint8), cv2.IMREAD_COLOR)
            if img is not None:
                _, desc = self._orb.detectAndCompute(_prepare(img), None)
        self._features[item_id] = desc
        return desc

    def score(self, frame: Any, item_ids: list[int]) -> dict[int, float]:
        """0..1 per product: how much of the frame matches its picture."""
        _, frame_desc = self._orb.detectAndCompute(_prepare(frame), None)
        out: dict[int, float] = {}
        for item_id in item_ids:
            ref = self._descriptors(item_id)
            if ref is None or frame_desc is None or len(ref) < 2 or len(frame_desc) < 2:
                continue
            good = 0
            for pair in self._matcher.knnMatch(ref, frame_desc, k=2):
                if len(pair) == 2 and pair[0].distance < 0.75 * pair[1].distance:
                    good += 1
            out[item_id] = min(1.0, good / 40.0)
        return out
