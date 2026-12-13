"""The rolling recording on disk, and finding the stretch a packing needs.

ffmpeg writes each camera as short MPEG-TS segments named after the second
they start in (seg_<unix seconds>.ts). A name is only accurate to the second,
so the start is refined from the previous segment's last-write time: while
recording continuously, one segment ends exactly where the next begins. The
end of a segment is its own last-write time.

Times here are the PC's clock, in milliseconds.
"""

from __future__ import annotations

import os
import re
from dataclasses import dataclass
from pathlib import Path

NAME = re.compile(r"^seg_(\d+)\.ts$")
GAP_TOLERANCE_MS = 1500


@dataclass(frozen=True)
class Segment:
    path: Path
    start_ms: int
    end_ms: int
    closed: bool

    @property
    def duration_ms(self) -> int:
        return max(0, self.end_ms - self.start_ms)


@dataclass(frozen=True)
class Gap:
    from_ms: int
    to_ms: int

    @property
    def ms(self) -> int:
        return self.to_ms - self.from_ms

    def as_dict(self, to_server=lambda t: t) -> dict[str, int]:
        return {"from_ms": int(to_server(self.from_ms)), "to_ms": int(to_server(self.to_ms)), "ms": self.ms}


def _mtime_ms(path: Path) -> int:
    return os.stat(path).st_mtime_ns // 1_000_000


def index(directory: Path, now_ms: int, segment_seconds: int = 2) -> list[Segment]:
    """Every segment in the folder, oldest first."""
    if not directory.is_dir():
        return []
    named: list[tuple[int, Path]] = []
    for entry in os.scandir(directory):
        m = NAME.match(entry.name)
        if m and entry.is_file():
            named.append((int(m.group(1)) * 1000, Path(entry.path)))
    named.sort()

    out: list[Segment] = []
    prev_end: int | None = None
    for i, (name_ms, path) in enumerate(named):
        try:
            end = _mtime_ms(path)
        except FileNotFoundError:
            continue
        if prev_end is not None and name_ms - 500 <= prev_end < name_ms + 1500:
            start = prev_end
        else:
            start = name_ms
        end = max(end, start)
        newest = i == len(named) - 1
        closed = not newest or now_ms - end > segment_seconds * 3000
        out.append(Segment(path, start, end, closed))
        prev_end = end
    return out


def newest_frame_ms(directory: Path) -> int | None:
    segs = index(directory, now_ms=0)
    return segs[-1].end_ms if segs else None


def select(segments: list[Segment], start_ms: int, end_ms: int, tolerance_ms: int = GAP_TOLERANCE_MS) -> tuple[list[Segment], list[Gap]]:
    """The closed segments covering [start, end], and where the recording has holes in that stretch."""
    chosen = [s for s in segments if s.closed and s.end_ms > start_ms and s.start_ms < end_ms]
    gaps: list[Gap] = []
    cursor = start_ms
    for s in chosen:
        if s.start_ms - cursor > tolerance_ms:
            gaps.append(Gap(cursor, s.start_ms))
        cursor = max(cursor, s.end_ms)
    if end_ms - cursor > tolerance_ms:
        gaps.append(Gap(cursor, end_ms))
    return chosen, gaps


def segment_at(segments: list[Segment], at_ms: int) -> Segment | None:
    """The closed segment holding this moment (or the nearest one within a second)."""
    best: Segment | None = None
    best_distance = 1001
    for s in segments:
        if not s.closed:
            continue
        if s.start_ms <= at_ms < s.end_ms:
            return s
        distance = min(abs(at_ms - s.start_ms), abs(at_ms - s.end_ms))
        if distance < best_distance:
            best, best_distance = s, distance
    return best


def covered_until(segments: list[Segment]) -> int | None:
    closed = [s for s in segments if s.closed]
    return closed[-1].end_ms if closed else None


def prune(directory: Path, older_than_ms: int) -> int:
    """Delete segments that ended before this moment. Returns how many."""
    removed = 0
    if not directory.is_dir():
        return 0
    for entry in os.scandir(directory):
        if NAME.match(entry.name):
            try:
                if entry.stat().st_mtime_ns // 1_000_000 < older_than_ms:
                    os.unlink(entry.path)
                    removed += 1
            except FileNotFoundError:
                pass
    return removed
