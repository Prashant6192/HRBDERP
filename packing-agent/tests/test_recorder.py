import subprocess

import pytest

from packing_agent.recorder import STREAM_INFO, CameraRecorder, ffmpeg_args
from tests.conftest import needs_ffmpeg


def test_audio_is_off_unless_switched_on(tmp_path):
    args = ffmpeg_args("ffmpeg", "rtsp://cam/ch1/main", tmp_path, {"segment_seconds": 2}, {"record_audio": False}, 5)
    assert "-an" in args and "-rtsp_transport" in args and "tcp" in args
    assert args[-1].endswith("seg_%s.ts") and "-strftime" in args
    with_audio = ffmpeg_args("ffmpeg", "rtsp://cam", tmp_path, {}, {"record_audio": True}, 5)
    assert "-an" not in with_audio and "aac" in with_audio


def test_stream_info_parsing():
    line = "  Stream #0:0: Video: h264 (Main), yuvj420p(pc, bt709, progressive), 1920x1080, 15 fps, 15 tbr, 90k tbn"
    m = STREAM_INFO.search(line)
    assert m.group(1) == "h264" and m.group(2) == "1920x1080" and m.group(3) == "15"


@needs_ffmpeg
@pytest.mark.parametrize("mode", ["copy", "h264"])
def test_recorder_command_produces_segments(tmp_path, mode):
    src = tmp_path / "cam.mp4"
    subprocess.run(["ffmpeg", "-hide_banner", "-loglevel", "error", "-f", "lavfi", "-i", "testsrc=size=320x240:rate=10:duration=3",
                    "-c:v", "libx264", "-g", "10", "-pix_fmt", "yuv420p", str(src)], check=True)
    out = tmp_path / "buf"
    out.mkdir()
    args = ffmpeg_args("ffmpeg", str(src), out, {"segment_seconds": 2, "video_mode": mode, "max_height": 120}, {}, 5_000_000)
    res = subprocess.run(args, capture_output=True, timeout=60)
    assert res.returncode == 0, res.stderr.decode()[-500:]
    assert list(out.glob("seg_*.ts"))


def test_health_is_offline_without_a_process(tmp_path):
    rec = CameraRecorder({"id": 3, "protocol": "rtsp", "ip_address": "10.0.0.9"}, tmp_path, "ffmpeg", {}, 5, None)
    assert rec.health(2)["health"] == "offline"
