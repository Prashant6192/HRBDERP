"""Runs only where the vision extras are installed (requirements-vision.txt)."""

import json
from pathlib import Path

import pytest

cv2 = pytest.importorskip("cv2")
np = pytest.importorskip("numpy")
zxingcpp = pytest.importorskip("zxingcpp")

from packing_agent.config import Config, VisionConfig  # noqa: E402
from packing_agent.vision import barcode  # noqa: E402
from packing_agent.vision.runner import VisionRunner  # noqa: E402


def _barcode_image(text: str, fmt) -> "np.ndarray":
    if hasattr(zxingcpp, "create_barcode"):
        img = np.array(zxingcpp.write_barcode_to_image(zxingcpp.create_barcode(text, fmt), scale=3))
    else:  # older zxing-cpp
        img = np.array(zxingcpp.write_barcode(fmt, text, width=380, height=120))
    return cv2.cvtColor(img.astype(np.uint8), cv2.COLOR_GRAY2BGR) if img.ndim == 2 else img


def _video(path: Path, seconds: int, product: str | None, label: str | None, label_from_s: float) -> None:
    w, h, fps = 640, 480, 10
    out = cv2.VideoWriter(str(path), cv2.VideoWriter_fourcc(*"mp4v"), fps, (w, h))
    prod = _barcode_image(product, zxingcpp.BarcodeFormat.EAN13) if product else None
    lab = _barcode_image(label, zxingcpp.BarcodeFormat.Code128) if label else None
    for i in range(seconds * fps):
        frame = np.full((h, w, 3), 255, np.uint8)
        t = i / fps
        img = lab if (lab is not None and t >= label_from_s) else prod
        if img is not None:
            ih, iw = img.shape[:2]
            frame[40:40 + ih, 40:40 + min(iw, w - 80)] = img[:, : min(iw, w - 80)]
        out.write(frame)
    out.release()


class FakeApi:
    def references(self):
        return [{"item_id": 1, "code": "CL100", "name": "Cleanse", "barcode": "8901234567890", "has_image": False},
                {"item_id": 9, "code": "SOAP", "name": "Other Soap", "barcode": "4006381333931", "has_image": False}]

    def reference_image(self, item_id):
        return None


def _runner(tmp_path):
    cfg = Config(erp_url="https://erp.test", agent_key="pka_x", data_dir=tmp_path, vision=VisionConfig(sample_every_ms=500))
    return VisionRunner(cfg, FakeApi())


def _job(**kw):
    job = {"uuid": "s1", "started_at_ms": 100_000, "all_in_at_ms": 104_000, "sealed_at_ms": 106_000, "ended_at_ms": 106_000,
           "expected": [{"item_id": 1, "name": "Cleanse", "code": "CL100", "barcode": "8901234567890", "pieces": 1}],
           "labels": ["AWB12345"], "clip_starts_ms": {5: 100_000}, "cameras": {5: {"role": "overview", "parcel_area": None}}}
    job.update(kw)
    return job


def test_reads_barcodes_from_video(tmp_path):
    v = tmp_path / "v.mp4"
    _video(v, 4, "8901234567890", None, 99)
    seen, frames = barcode.scan(v, 500)
    assert frames >= 6 and seen["8901234567890"] >= 3


def test_right_product_and_label_passes(tmp_path):
    v = tmp_path / "v.mp4"
    _video(v, 8, "8901234567890", "AWB12345", 5.0)
    (tmp_path / "s1").mkdir()
    r = _runner(tmp_path).analyse(_job(), {5: v}, tmp_path / "s1")
    assert r["status"] == "passed", r
    assert json.loads((tmp_path / "s1" / "visual-check.json").read_text())["status"] == "passed"


def test_other_catalogue_product_on_camera_is_flagged(tmp_path):
    v = tmp_path / "v.mp4"
    _video(v, 8, "4006381333931", "AWB12345", 5.0)
    (tmp_path / "s1").mkdir()
    r = _runner(tmp_path).analyse(_job(), {5: v}, tmp_path / "s1")
    assert r["status"] == "discrepancy", r


def test_nothing_visible_needs_a_person(tmp_path):
    v = tmp_path / "v.mp4"
    _video(v, 8, None, None, 99)
    (tmp_path / "s1").mkdir()
    r = _runner(tmp_path).analyse(_job(), {5: v}, tmp_path / "s1")
    assert r["status"] == "needs_review"
