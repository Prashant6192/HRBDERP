from packing_agent import segments
from tests.conftest import fake_segment


def test_index_refines_start_from_previous_end(tmp_path):
    fake_segment(tmp_path, 1000, 1_002_100)
    fake_segment(tmp_path, 1002, 1_004_150)
    fake_segment(tmp_path, 1004, 1_006_000)
    segs = segments.index(tmp_path, now_ms=1_006_500, segment_seconds=2)
    assert [s.start_ms for s in segs] == [1_000_000, 1_002_100, 1_004_150]
    assert [s.closed for s in segs] == [True, True, False]  # newest is still being written


def test_newest_closes_after_recording_stops(tmp_path):
    fake_segment(tmp_path, 1000, 1_002_000)
    segs = segments.index(tmp_path, now_ms=1_020_000, segment_seconds=2)
    assert segs[0].closed


def test_select_reports_gaps_inside_and_at_edges(tmp_path):
    fake_segment(tmp_path, 1000, 1_002_000)
    fake_segment(tmp_path, 1002, 1_004_000)
    # camera dropped 1004..1010
    fake_segment(tmp_path, 1010, 1_012_000)
    fake_segment(tmp_path, 1012, 1_014_000)
    segs = segments.index(tmp_path, now_ms=1_100_000)
    chosen, gaps = segments.select(segs, 1_001_000, 1_020_000)
    assert len(chosen) == 4
    assert [(g.from_ms, g.to_ms) for g in gaps] == [(1_004_000, 1_010_000), (1_014_000, 1_020_000)]


def test_select_without_gaps(tmp_path):
    for s in range(1000, 1010, 2):
        fake_segment(tmp_path, s, (s + 2) * 1000)
    segs = segments.index(tmp_path, now_ms=1_100_000)
    chosen, gaps = segments.select(segs, 1_001_500, 1_007_000)
    assert [c.start_ms for c in chosen] == [1_000_000, 1_002_000, 1_004_000, 1_006_000]
    assert gaps == []


def test_segment_at_and_prune(tmp_path):
    for s in range(1000, 1010, 2):
        fake_segment(tmp_path, s, (s + 2) * 1000)
    segs = segments.index(tmp_path, now_ms=1_100_000)
    assert segments.segment_at(segs, 1_005_500).start_ms == 1_004_000
    assert segments.segment_at(segs, 1_010_500).start_ms == 1_008_000  # within a second of the end
    assert segments.segment_at(segs, 1_020_000) is None
    assert segments.prune(tmp_path, older_than_ms=1_006_500) == 3
    assert len(segments.index(tmp_path, now_ms=1_100_000)) == 2
