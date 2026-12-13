"""One ffmpeg per camera, recording all the time into the rolling buffer.

The camera is recorded continuously, not only during packings: that is what
makes the 5-second pre-roll possible, and means a packing's video is cut
from footage that was already on disk when the packer scanned the label.
The employee never starts or stops anything.
"""

from __future__ import annotations

import logging
import re
import subprocess
import threading
import time
from pathlib import Path
from typing import Any

from packing_agent import segments
from packing_agent.clock import now_ms
from packing_agent.sources import EzvizCloud, SourceError, input_args, mask, stream_url

log = logging.getLogger(__name__)

STREAM_INFO = re.compile(r"Video: (\w+).*?, (\d{2,5}x\d{2,5}).*?(?:, ([\d.]+) fps)?", re.S)


def ffmpeg_args(ffmpeg: str, url: str, out_dir: Path, settings: dict[str, Any], camera: dict[str, Any], rtsp_timeout_us: int) -> list[str]:
    seg = int(settings.get("segment_seconds") or 2)
    args = [ffmpeg, "-hide_banner", "-nostdin", "-loglevel", "info", "-nostats",
            "-fflags", "+genpts+discardcorrupt", *input_args(url, rtsp_timeout_us), "-map", "0:v:0"]
    if camera.get("record_audio"):
        args += ["-map", "0:a:0?", "-c:a", "aac", "-b:a", "64k"]
    else:
        args += ["-an"]  # audio is off unless switched on for this camera
    if settings.get("video_mode") == "h264":
        max_h = int(settings.get("max_height") or 720)
        args += ["-c:v", "libx264", "-preset", "veryfast", "-tune", "zerolatency",
                 "-crf", str(int(settings.get("h264_crf") or 28)),
                 "-vf", f"scale=-2:'min({max_h},ih)'", "-pix_fmt", "yuv420p",
                 "-force_key_frames", f"expr:gte(t,n_forced*{seg})"]
    else:
        args += ["-c:v", "copy"]
    args += ["-f", "segment", "-segment_time", str(seg), "-segment_format", "mpegts",
             "-reset_timestamps", "1", "-strftime", "1", str(out_dir / "seg_%s.ts")]
    return args


class CameraRecorder:
    def __init__(self, camera: dict[str, Any], buffer_dir: Path, ffmpeg: str, settings: dict[str, Any],
                 rtsp_timeout_us: int, cloud: EzvizCloud | None) -> None:
        self.camera = camera
        self.id = int(camera["id"])
        self.dir = buffer_dir / f"cam_{self.id}"
        self.dir.mkdir(parents=True, exist_ok=True)
        self.ffmpeg = ffmpeg
        self.settings = settings
        self.rtsp_timeout_us = rtsp_timeout_us
        self.cloud = cloud
        self.proc: subprocess.Popen[bytes] | None = None
        self.error: str | None = None
        self.codec: str | None = None
        self.resolution: str | None = None
        self.fps: float | None = None
        self.restarts = 0
        self._stop = threading.Event()
        self._thread = threading.Thread(target=self._run, name=f"rec-{self.id}", daemon=True)

    # -- life ---------------------------------------------------------------------

    def start(self) -> None:
        self._thread.start()

    def stop(self, wait: float = 10) -> None:
        self._stop.set()
        proc = self.proc
        if proc and proc.poll() is None:
            try:
                proc.stdin and proc.stdin.close()
            except OSError:
                pass
            proc.terminate()  # ffmpeg closes the current segment cleanly on SIGTERM
            try:
                proc.wait(timeout=wait)
            except subprocess.TimeoutExpired:
                proc.kill()
        self._thread.join(timeout=wait)

    def _run(self) -> None:
        backoff = 2.0
        while not self._stop.is_set():
            started = time.monotonic()
            try:
                url = stream_url(self.camera, self.cloud)
            except SourceError as e:
                self.error = str(e)
                log.error("camera %s: %s", self.id, e)
                self._stop.wait(min(backoff, 60))
                backoff = min(backoff * 2, 60)
                continue
            args = ffmpeg_args(self.ffmpeg, url, self.dir, self.settings, self.camera, self.rtsp_timeout_us)
            log.info("camera %s: recording %s", self.id, mask(url))
            try:
                self.proc = subprocess.Popen(args, stdin=subprocess.PIPE, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE)
            except OSError as e:
                self.error = f"ffmpeg could not start: {e}"
                log.error("camera %s: %s", self.id, self.error)
                self._stop.wait(30)
                continue
            self._read_stderr(self.proc)
            code = self.proc.wait()
            if self._stop.is_set():
                break
            self.restarts += 1
            if not self.error:
                self.error = f"recording stopped (ffmpeg exit {code})"
            log.warning("camera %s: ffmpeg exited %s; restarting", self.id, code)
            if time.monotonic() - started > 60:
                backoff = 2.0  # it ran fine for a while: try again quickly
            self._stop.wait(backoff)
            backoff = min(backoff * 2, 60)

    def _read_stderr(self, proc: subprocess.Popen[bytes]) -> None:
        assert proc.stderr is not None
        for raw in iter(proc.stderr.readline, b""):
            line = raw.decode("utf-8", "replace").strip()
            if not line:
                continue
            m = STREAM_INFO.search(line)
            if m and "Stream #" in line:
                self.codec, self.resolution = m.group(1), m.group(2)
                self.fps = float(m.group(3)) if m.group(3) else self.fps
                continue
            low = line.lower()
            if any(w in low for w in ("error", "failed", "refused", "unauthorized", "timed out", "401", "404")):
                self.error = mask(line)[:400]
                log.warning("camera %s: %s", self.id, self.error)

    # -- health -------------------------------------------------------------------

    def health(self, segment_seconds: int) -> dict[str, Any]:
        newest = segments.newest_frame_ms(self.dir)
        running = self.proc is not None and self.proc.poll() is None
        age = None if newest is None else now_ms() - newest
        if not running or age is None or age > 30_000:
            state = "offline"
        elif age > segment_seconds * 3000 + 2000:
            state = "stalled"
        else:
            state = "online"
            self.error = None
        return {"health": state, "newest_ms": newest, "error": self.error, "resolution": self.resolution,
                "fps": self.fps, "codec": self.codec, "restarts": self.restarts}


class RecorderSupervisor:
    """Keeps exactly one recorder per active camera, as the ERP has them set up."""

    def __init__(self, buffer_dir: Path, ffmpeg: str, rtsp_timeout_us: int, cloud: EzvizCloud | None) -> None:
        self.buffer_dir = buffer_dir
        self.ffmpeg = ffmpeg
        self.rtsp_timeout_us = rtsp_timeout_us
        self.cloud = cloud
        self.recorders: dict[int, CameraRecorder] = {}
        self.settings: dict[str, Any] = {}
        self._lock = threading.Lock()

    @staticmethod
    def _fingerprint(camera: dict[str, Any], settings: dict[str, Any]) -> tuple[Any, ...]:
        keys = ("protocol", "rtsp_url", "ip_address", "rtsp_port", "onvif_port", "stream_path", "username",
                "password", "serial_number", "channel_no", "cloud_app_key", "cloud_app_secret", "record_audio")
        return tuple(camera.get(k) for k in keys) + (settings.get("video_mode"), settings.get("segment_seconds"),
                                                      settings.get("h264_crf"), settings.get("max_height"))

    def apply(self, config: dict[str, Any]) -> None:
        settings = dict(config.get("settings") or {})
        wanted = {int(c["id"]): c for st in config.get("stations", []) for c in st.get("cameras", [])}
        with self._lock:
            for cam_id in list(self.recorders):
                rec = self.recorders[cam_id]
                cam = wanted.get(cam_id)
                if cam is None or self._fingerprint(cam, settings) != self._fingerprint(rec.camera, self.settings):
                    log.info("camera %s: stopping recorder (%s)", cam_id, "removed" if cam is None else "changed")
                    rec.stop()
                    del self.recorders[cam_id]
            self.settings = settings
            for cam_id, cam in wanted.items():
                if cam_id not in self.recorders:
                    rec = CameraRecorder(cam, self.buffer_dir, self.ffmpeg, settings, self.rtsp_timeout_us, self.cloud)
                    self.recorders[cam_id] = rec
                    rec.start()

    def health(self) -> list[dict[str, Any]]:
        seg = int(self.settings.get("segment_seconds") or 2)
        with self._lock:
            return [{"id": cid, **rec.health(seg)} for cid, rec in self.recorders.items()]

    def directory(self, camera_id: int) -> Path:
        return self.buffer_dir / f"cam_{camera_id}"

    def prune(self, buffer_hours: int) -> int:
        cutoff = now_ms() - buffer_hours * 3_600_000
        removed = 0
        if self.buffer_dir.is_dir():
            for d in self.buffer_dir.iterdir():
                if d.is_dir() and d.name.startswith("cam_"):
                    removed += segments.prune(d, cutoff)
        return removed

    def stop_all(self) -> None:
        with self._lock:
            for rec in self.recorders.values():
                rec.stop()
            self.recorders.clear()
