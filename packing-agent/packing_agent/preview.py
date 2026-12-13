"""Live view for the ERP's setup and dashboard pages.

Nothing is streamed and no port is opened: while someone in the ERP is
looking at a camera, the ERP lists it in the heartbeat answer, and this sends
a small JPEG about once a second from the newest recorded segment.
"""

from __future__ import annotations

import logging
import threading
import time
from pathlib import Path
from typing import Callable

from packing_agent import segments
from packing_agent.api import Api, ApiError
from packing_agent.clipper import ClipError, latest_jpeg
from packing_agent.clock import now_ms

log = logging.getLogger(__name__)
WATCH_SECONDS = 15


class Preview:
    def __init__(self, api: Api, ffmpeg: str, directory_of: Callable[[int], Path]) -> None:
        self.api = api
        self.ffmpeg = ffmpeg
        self.directory_of = directory_of
        self._wanted: dict[int, float] = {}
        self._lock = threading.Lock()

    def want(self, camera_ids: list[int]) -> None:
        until = time.monotonic() + WATCH_SECONDS
        with self._lock:
            for cid in camera_ids:
                self._wanted[int(cid)] = until

    def run_once(self) -> int:
        now = time.monotonic()
        with self._lock:
            wanted = [cid for cid, until in self._wanted.items() if until > now]
            self._wanted = {cid: u for cid, u in self._wanted.items() if u > now}
        sent = 0
        for cid in wanted:
            segs = segments.index(self.directory_of(cid), now_ms())
            closed = [s for s in segs if s.closed]
            if not closed:
                continue
            try:
                self.api.post_preview(cid, latest_jpeg(self.ffmpeg, closed[-1]))
                sent += 1
            except (ClipError, ApiError, OSError) as e:
                log.debug("preview %s: %s", cid, e)
        return sent
