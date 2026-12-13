"""Keeping the PC's clock against the ERP's.

Every ERP answer carries server_time_ms. The packing moments the ERP sends
(label scan, seal) are in ERP time; the recording buffer is stamped with the
PC's clock. The offset between them is measured on each call (NTP-style,
using the midpoint of the round trip) and the sample with the shortest round
trip of the recent ones is trusted, since it has the least network noise.

    offset_ms = pc_time - erp_time
    pc_time   = erp_time + offset_ms
"""

from __future__ import annotations

import threading
import time
from collections import deque


def now_ms() -> int:
    return time.time_ns() // 1_000_000


def sample_offset(sent_ms: int, received_ms: int, server_ms: int) -> tuple[int, int]:
    """(offset_ms, round_trip_ms) for one call."""
    rtt = max(0, received_ms - sent_ms)
    midpoint = sent_ms + rtt // 2
    return midpoint - server_ms, rtt


class Clock:
    def __init__(self, keep: int = 20) -> None:
        self._samples: deque[tuple[int, int]] = deque(maxlen=keep)
        self._lock = threading.Lock()

    def observe(self, sent_ms: int, received_ms: int, server_ms: int) -> None:
        with self._lock:
            self._samples.append(sample_offset(sent_ms, received_ms, server_ms))

    @property
    def known(self) -> bool:
        return bool(self._samples)

    @property
    def offset_ms(self) -> int:
        with self._lock:
            if not self._samples:
                return 0
            return min(self._samples, key=lambda s: s[1])[0]

    def to_local(self, server_ms: int) -> int:
        return server_ms + self.offset_ms

    def to_server(self, local_ms: int) -> int:
        return local_ms - self.offset_ms
