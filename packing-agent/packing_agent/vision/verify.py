"""Putting the visual observations together into one answer (no OpenCV needed here)."""

from __future__ import annotations

from dataclasses import dataclass, field
from typing import Any

PASSED, DISCREPANCY, NEEDS_REVIEW = "passed", "discrepancy", "needs_review"

# Without a trained detector, a product seen by barcode or picture is present,
# but how many of it went in cannot be counted from the video.
PRESENCE_ONLY_CONFIDENCE = 0.70
BARCODE_SEEN_CONFIDENCE = 0.92


@dataclass
class DetectorResult:
    counts: dict[str, int]                 # product code → pieces seen in the parcel at sealing
    confidence: float                      # mean detection confidence of what was counted
    empty_parcel: bool = False
    obstructed_ratio: float = 0.0          # share of frames where hands/body covered the parcel area
    frames: int = 0
    unknown: dict[str, int] = field(default_factory=dict)  # detector classes not on the order


@dataclass
class Observations:
    expected: list[dict[str, Any]]         # [{item_id, name, code, barcode, pieces}]
    labels: list[str]                      # AWB / order numbers the label may carry
    frames: int = 0
    barcodes: dict[str, int] = field(default_factory=dict)        # text → frames it was read in, while packing
    label_reads: dict[str, int] = field(default_factory=dict)     # text → frames, on the label camera at sealing
    known_products: dict[str, str] = field(default_factory=dict)  # any product's barcode/code → its name
    reference_scores: dict[int, float] = field(default_factory=dict)  # item_id → picture match 0..1
    detector: DetectorResult | None = None


def _norm(code: Any) -> str:
    return str(code or "").strip().upper()


def decide(obs: Observations, min_confidence: float = 0.80, reference_min_score: float = 0.25) -> dict[str, Any]:
    findings: list[str] = []
    holds: list[str] = []      # reasons a person must look
    wrong: list[str] = []      # things seen that are wrong

    if obs.frames <= 0:
        return {"status": NEEDS_REVIEW, "confidence": 0.0, "findings": ["No usable picture in the video"], "details": {"frames": 0}}

    expected_codes: dict[str, dict[str, Any]] = {}
    for row in obs.expected:
        for c in (row.get("barcode"), row.get("code")):
            if c:
                expected_codes[_norm(c)] = row
    labels = {_norm(lbl) for lbl in obs.labels if lbl}

    # A product from the catalogue that is not on this order, read clearly (2+ frames).
    for text, frames in obs.barcodes.items():
        code = _norm(text)
        if frames >= 2 and code not in expected_codes and code not in labels and code in {_norm(k) for k in obs.known_products}:
            name = next((v for k, v in obs.known_products.items() if _norm(k) == code), code)
            wrong.append(f"{name} ({code}) seen in the video but it is not on this order")

    # The label on the parcel, if the camera could read it, must be this order's.
    label_seen = {_norm(t): n for t, n in obs.label_reads.items() if n >= 1}
    if label_seen and labels and not (set(label_seen) & labels):
        wrong.append("The label read on camera (" + ", ".join(sorted(label_seen)[:3]) + ") is not this order's")
    elif not label_seen:
        findings.append("Label not readable on camera (the scanner did read it)")

    det = obs.detector
    if det is not None:
        if det.obstructed_ratio > 0.5:
            holds.append(f"View of the parcel blocked in {det.obstructed_ratio:.0%} of the frames")
        if det.empty_parcel and det.confidence >= min_confidence and det.obstructed_ratio <= 0.5:
            wrong.append("The parcel looked empty when it was sealed")
        for code, n in det.unknown.items():
            if n > 0 and det.confidence >= min_confidence:
                wrong.append(f"{n} × {code} seen in the parcel but not on this order")

    item_conf: list[float] = []
    for row in obs.expected:
        pieces = int(row.get("pieces") or 1)
        name = row.get("name") or row.get("code") or f"item {row.get('item_id')}"
        codes = {_norm(row.get("barcode")), _norm(row.get("code"))} - {""}
        by_barcode = any(obs.barcodes.get(c, 0) >= 1 for c in codes) or any(_norm(t) in codes and n >= 1 for t, n in obs.barcodes.items())
        ref = float(obs.reference_scores.get(int(row.get("item_id") or 0), 0.0))

        if det is not None:
            seen = sum(det.counts.get(c, 0) for c in {row.get("code"), row.get("barcode")} if c)
            if seen and seen != pieces and det.confidence >= min_confidence:
                wrong.append(f"{name}: {seen} seen in the parcel, {pieces} expected")
                continue
            if seen == pieces:
                item_conf.append(det.confidence)
                continue
            # detector did not see it: fall through to weaker evidence

        if by_barcode or ref >= reference_min_score:
            conf = BARCODE_SEEN_CONFIDENCE if by_barcode else min(0.85, 0.5 + ref)
            if pieces > 1 or det is not None:
                # Present, but the count is not confirmed on camera.
                conf = min(conf, PRESENCE_ONLY_CONFIDENCE)
                holds.append(f"{name}: seen, but {pieces} piece(s) could not be counted on camera")
            item_conf.append(conf)
        else:
            item_conf.append(0.0)
            holds.append(f"{name} not seen clearly on camera")

    confidence = round(min(item_conf) if item_conf else 0.0, 3)
    if det is not None:
        confidence = round(min(confidence, 1.0 - det.obstructed_ratio * 0.5), 3)

    details = {
        "frames": obs.frames,
        "barcodes": dict(sorted(obs.barcodes.items(), key=lambda kv: -kv[1])[:20]),
        "label_reads": dict(list(label_seen.items())[:5]),
        "reference_scores": {str(k): round(v, 3) for k, v in obs.reference_scores.items()},
        "detector": None if det is None else {"counts": det.counts, "confidence": round(det.confidence, 3),
                                              "empty_parcel": det.empty_parcel, "obstructed_ratio": round(det.obstructed_ratio, 3),
                                              "unknown": det.unknown, "frames": det.frames},
    }

    if wrong:
        return {"status": DISCREPANCY, "confidence": confidence, "findings": (wrong + holds + findings)[:50], "details": details}
    if holds or confidence < min_confidence:
        if confidence < min_confidence and not holds:
            holds.append(f"Not sure enough ({confidence:.0%} < {min_confidence:.0%})")
        return {"status": NEEDS_REVIEW, "confidence": confidence, "findings": (holds + findings)[:50], "details": details}
    return {"status": PASSED, "confidence": confidence, "findings": findings[:50], "details": details}
