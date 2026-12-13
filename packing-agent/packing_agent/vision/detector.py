"""Optional product detector: YOLO (ultralytics) with ByteTrack tracking.

The model is trained on your own products (see dataset.py / train.py) with
one class per product code, plus `hand` and `person`. Each product that
enters the parcel area gets a track id; the count at sealing is the number of
distinct tracks per product inside the area in the last seconds before the
seal. Hands covering the area count as "view blocked".
"""

from __future__ import annotations

from pathlib import Path
from typing import Any

from packing_agent.vision.frames import iter_frames
from packing_agent.vision.verify import DetectorResult

OCCLUDERS = {"hand", "person", "arm"}


def _inside(cx: float, cy: float, area: dict[str, float] | None) -> bool:
    if not area:
        return True
    return area["x"] <= cx <= area["x"] + area["w"] and area["y"] <= cy <= area["y"] + area["h"]


def _overlap(box: tuple[float, float, float, float], area: dict[str, float] | None) -> float:
    a = area or {"x": 0, "y": 0, "w": 1, "h": 1}
    x1, y1, x2, y2 = box
    ix = max(0.0, min(x2, a["x"] + a["w"]) - max(x1, a["x"]))
    iy = max(0.0, min(y2, a["y"] + a["h"]) - max(y1, a["y"]))
    return ix * iy / max(1e-6, a["w"] * a["h"])


class Detector:
    def __init__(self, model_path: str, min_box_conf: float = 0.35) -> None:
        from ultralytics import YOLO  # type: ignore
        self.model = YOLO(model_path)
        self.names: dict[int, str] = dict(self.model.names)
        self.min_box_conf = min_box_conf

    def run(self, video: Path, area: dict[str, float] | None, from_ms: float, seal_ms: float,
            expected_codes: set[str], every_ms: int = 250, settle_ms: float = 3000) -> DetectorResult:
        tracks: dict[int, tuple[str, float]] = {}      # track id → (class, best conf), seen in area near sealing
        frames = blocked = 0
        for t, frame in iter_frames(video, every_ms, from_ms, seal_ms):
            frames += 1
            res = self.model.track(frame, persist=True, tracker="bytetrack.yaml", conf=self.min_box_conf, verbose=False)[0]
            if res.boxes is None:
                continue
            h, w = frame.shape[:2]
            occluded = 0.0
            for box in res.boxes:
                cls = self.names.get(int(box.cls), str(int(box.cls)))
                x1, y1, x2, y2 = (float(v) for v in box.xyxy[0])
                nb = (x1 / w, y1 / h, x2 / w, y2 / h)
                if cls in OCCLUDERS:
                    occluded = max(occluded, _overlap(nb, area))
                    continue
                if box.id is None or t < seal_ms - settle_ms:
                    continue
                if _inside((nb[0] + nb[2]) / 2, (nb[1] + nb[3]) / 2, area):
                    tid = int(box.id)
                    conf = float(box.conf)
                    if tid not in tracks or tracks[tid][1] < conf:
                        tracks[tid] = (cls, conf)
            if occluded > 0.6:
                blocked += 1
        self.model.predictor = None  # forget tracks before the next packing

        counts: dict[str, int] = {}
        unknown: dict[str, int] = {}
        confs: list[float] = []
        for cls, conf in tracks.values():
            target = counts if cls in expected_codes else unknown
            target[cls] = target.get(cls, 0) + 1
            confs.append(conf)
        obstructed = blocked / frames if frames else 1.0
        confidence = sum(confs) / len(confs) if confs else (1.0 - obstructed if frames else 0.0)
        return DetectorResult(counts=counts, confidence=confidence, empty_parcel=frames > 0 and not tracks,
                              obstructed_ratio=obstructed, frames=frames, unknown=unknown)
