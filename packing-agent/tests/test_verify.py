from packing_agent.vision.verify import DetectorResult, Observations, decide

EXPECTED = [
    {"item_id": 1, "name": "Cleanse 100ml", "code": "CL100", "barcode": "8900000000011", "pieces": 1},
    {"item_id": 2, "name": "Rahat Oil", "code": "RO50", "barcode": "8900000000022", "pieces": 2},
]
KNOWN = {"8900000000011": "Cleanse 100ml", "8900000000022": "Rahat Oil", "8900000000033": "Other Soap"}


def obs(**kw):
    base = dict(expected=EXPECTED, labels=["AWB123"], frames=40, known_products=KNOWN, label_reads={"AWB123": 3})
    base.update(kw)
    return Observations(**base)


def good_detector(**kw):
    d = dict(counts={"CL100": 1, "RO50": 2}, confidence=0.91, frames=40)
    d.update(kw)
    return DetectorResult(**d)


def test_no_frames_needs_a_person():
    r = decide(obs(frames=0))
    assert r["status"] == "needs_review" and r["confidence"] == 0.0


def test_everything_counted_confidently_passes():
    r = decide(obs(detector=good_detector()))
    assert r["status"] == "passed"
    assert r["confidence"] >= 0.8


def test_low_confidence_never_passes():
    r = decide(obs(detector=good_detector(confidence=0.6)))
    assert r["status"] == "needs_review"


def test_without_a_detector_quantities_cannot_be_confirmed():
    r = decide(obs(barcodes={"8900000000011": 3, "8900000000022": 4}))
    assert r["status"] == "needs_review"
    assert any("could not be counted" in f for f in r["findings"])


def test_single_pieces_seen_by_barcode_pass_without_detector():
    single = [dict(EXPECTED[0])]
    r = decide(obs(expected=single, barcodes={"8900000000011": 3}))
    assert r["status"] == "passed"


def test_product_not_on_the_order_is_a_discrepancy():
    r = decide(obs(detector=good_detector(), barcodes={"8900000000033": 2}))
    assert r["status"] == "discrepancy"
    assert "Other Soap" in r["findings"][0]


def test_one_stray_read_is_not_enough():
    r = decide(obs(detector=good_detector(), barcodes={"8900000000033": 1}))
    assert r["status"] == "passed"


def test_wrong_count_is_a_discrepancy():
    r = decide(obs(detector=good_detector(counts={"CL100": 1, "RO50": 1})))
    assert r["status"] == "discrepancy"
    assert any("1 seen in the parcel, 2 expected" in f for f in r["findings"])


def test_empty_parcel_is_a_discrepancy():
    r = decide(obs(detector=good_detector(counts={}, empty_parcel=True, confidence=0.95)))
    assert r["status"] == "discrepancy"


def test_blocked_view_needs_a_person():
    r = decide(obs(detector=good_detector(obstructed_ratio=0.7)))
    assert r["status"] == "needs_review"


def test_wrong_label_on_camera_is_a_discrepancy():
    r = decide(obs(detector=good_detector(), label_reads={"AWB999": 4}))
    assert r["status"] == "discrepancy"


def test_product_not_seen_at_all_needs_a_person():
    r = decide(obs(expected=[dict(EXPECTED[0])], barcodes={}, reference_scores={1: 0.05}))
    assert r["status"] == "needs_review"
    assert r["confidence"] == 0.0
