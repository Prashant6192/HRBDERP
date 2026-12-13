import os
import shutil
import subprocess
import sys
from pathlib import Path

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

HAS_FFMPEG = shutil.which("ffmpeg") is not None and shutil.which("ffprobe") is not None
needs_ffmpeg = pytest.mark.skipif(not HAS_FFMPEG, reason="ffmpeg not installed")


def make_segments(directory: Path, base_s: int, count: int, seg_s: int = 2, skip: set[int] | None = None) -> list[Path]:
    """Real 2-second MPEG-TS segments named and timed as the recorder would leave them."""
    directory.mkdir(parents=True, exist_ok=True)
    tmp = directory / "_gen"
    tmp.mkdir(exist_ok=True)
    subprocess.run(["ffmpeg", "-hide_banner", "-loglevel", "error", "-y", "-f", "lavfi", "-i",
                    f"testsrc=size=320x240:rate=10:duration={count * seg_s}", "-c:v", "libx264", "-g", "10",
                    "-pix_fmt", "yuv420p", "-f", "segment", "-segment_time", str(seg_s), "-segment_format", "mpegts",
                    "-reset_timestamps", "1", str(tmp / "s%03d.ts")], check=True)
    out = []
    for i in range(count):
        src = tmp / f"s{i:03d}.ts"
        if skip and i in skip:
            src.unlink()
            continue
        start = base_s + i * seg_s
        dst = directory / f"seg_{start}.ts"
        src.rename(dst)
        os.utime(dst, (start + seg_s, start + seg_s))
        out.append(dst)
    shutil.rmtree(tmp)
    return out


def fake_segment(directory: Path, start_s: int, end_ms: int) -> Path:
    directory.mkdir(parents=True, exist_ok=True)
    p = directory / f"seg_{start_s}.ts"
    p.write_bytes(b"x")
    os.utime(p, ns=(end_ms * 1_000_000, end_ms * 1_000_000))
    return p
