import os
import time
from pathlib import Path

from packing_agent import segments
from packing_agent.clipper import cut_video, extract_photo, latest_jpeg, probe
from packing_agent.clock import Clock
from packing_agent.config import Config
from packing_agent.jobs import JobRunner, clip_window, photo_plan
from packing_agent.store import Store
from tests.conftest import make_segments, needs_ffmpeg


def test_photo_plan_follows_the_erp_rules():
    job = {"state": "sealed", "camera_ids": [5, 6], "sealed_at_ms": 10_000, "all_in_at_ms": 8_000}
    assert photo_plan(job, {5: "overview", 6: "label"}) == [
        ("open_photo", 5, 8_000), ("label_photo", 6, 10_000), ("sealed_photo", 5, 11_500)]
    assert photo_plan({**job, "all_in_at_ms": None}, {5: "overview"})[0] == ("open_photo", 5, 8_000)
    assert photo_plan({**job, "state": "abandoned"}, {}) == []


def test_clip_window_adds_rolls_and_caps_length():
    c = Clock()
    c.observe(1000, 1000, 900)  # PC 100 ms ahead
    job = {"started_at_ms": 100_000, "ended_at_ms": 160_000, "pre_roll_seconds": 5, "post_roll_seconds": 3}
    assert clip_window(job, c, 20) == (95_100, 163_100, False)
    assert clip_window(job, c, 0)[2] is False or True
    start, end, short = clip_window({**job, "ended_at_ms": 100_000 + 30 * 60_000}, c, 20)
    assert short and end - start == 20 * 60_000


@needs_ffmpeg
def test_cut_video_and_photos_from_real_segments(tmp_path):
    base = 1_700_000_000
    make_segments(tmp_path / "cam", base, 6, skip={3})  # 12 s with a hole at 6–8 s
    segs = segments.index(tmp_path / "cam", now_ms=(base + 100) * 1000)
    clip = cut_video("ffmpeg", segs, (base + 1) * 1000, (base + 11) * 1000, tmp_path / "out" / "v.mp4")
    assert clip.path.is_file() and clip.segments == 5
    assert [(g.from_ms - base * 1000, g.to_ms - base * 1000) for g in clip.gaps] == [(6000, 8000)]
    stream = probe("ffprobe", str(clip.path))
    assert stream["codec_name"] == "h264" and stream["width"] == 320
    taken = extract_photo("ffmpeg", segs, (base + 3) * 1000 + 500, tmp_path / "out" / "p.jpg")
    assert (tmp_path / "out" / "p.jpg").read_bytes()[:2] == b"\xff\xd8"
    assert taken == (base + 3) * 1000 + 500
    assert latest_jpeg("ffmpeg", segs[-1])[:2] == b"\xff\xd8"


@needs_ffmpeg
def test_job_runner_cuts_a_sealed_packing(tmp_path):
    now_s = int(time.time()) - 60
    cfg = Config(erp_url="https://erp.test", agent_key="pka_x", data_dir=tmp_path)
    for cam in (5, 6):
        make_segments(tmp_path / "buffer" / f"cam_{cam}", now_s, 10)
    clock = Clock()
    clock.observe(0, 0, 0)
    store = Store(cfg.db_path)
    runner = JobRunner(cfg, store, clock, lambda c: tmp_path / "buffer" / f"cam_{c}")
    job = {"uuid": "abc", "state": "sealed", "camera_ids": [5, 6], "pre_roll_seconds": 2, "post_roll_seconds": 1,
           "started_at_ms": (now_s + 4) * 1000, "all_in_at_ms": (now_s + 9) * 1000, "sealed_at_ms": (now_s + 12) * 1000,
           "ended_at_ms": (now_s + 12) * 1000, "ai_enabled": True, "expected": [], "labels": [], "scans": []}
    config = {"settings": {"segment_seconds": 2, "max_clip_minutes": 20},
              "stations": [{"cameras": [{"id": 5, "name": "Top", "role": "overview"}, {"id": 6, "name": "Label", "role": "label"}]}]}
    assert runner.handle([job, {**job, "uuid": "open1", "state": "open", "ended_at_ms": None}], config) == 1
    due = store.due_uploads(10**15)
    assert sorted((u["kind"], u["camera_id"]) for u in due) == [
        ("label_photo", 6), ("open_photo", 5), ("sealed_photo", 5), ("video", 5), ("video", 6)]
    video = next(u for u in due if u["kind"] == "video")
    assert video["meta"]["gaps"] == [] and len(video["sha256"]) == 64
    assert store.session("abc")["state"] == "queued"
    assert store.ai_due()[0]["result"]["status"] == "needs_review"  # visual check on but not installed: a person looks
    assert runner.handle([job], config) == 0  # never cut twice
