"""The service: recorders, heartbeat, packings, sending, live view."""

from __future__ import annotations

import argparse
import json
import logging
import logging.handlers
import os
import platform
import shutil
import signal
import subprocess
import sys
import threading
import time
from pathlib import Path
from typing import Any, Callable

from packing_agent import __version__
from packing_agent.api import Api, ApiError
from packing_agent.clock import Clock, now_ms
from packing_agent.commands import Commands
from packing_agent.config import Config, ConfigError, ensure_dirs, find_binary, load
from packing_agent.jobs import JobRunner
from packing_agent.preview import Preview
from packing_agent.recorder import RecorderSupervisor
from packing_agent.sources import EzvizCloud, SourceError, mask, stream_url
from packing_agent.store import Store
from packing_agent.uploader import Uploader

log = logging.getLogger("packing_agent")
MIN_FREE_BYTES = 5 * 1024 ** 3


def setup_logging(cfg: Config) -> None:
    handlers: list[logging.Handler] = [logging.StreamHandler(sys.stdout)]
    if cfg.log_file:
        Path(cfg.log_file).parent.mkdir(parents=True, exist_ok=True)
        handlers.append(logging.handlers.RotatingFileHandler(cfg.log_file, maxBytes=10 * 1024 ** 2, backupCount=5))
    logging.basicConfig(level=getattr(logging, cfg.log_level.upper(), logging.INFO), handlers=handlers,
                        format="%(asctime)s %(levelname)s %(name)s: %(message)s")


class Service:
    def __init__(self, cfg: Config) -> None:
        self.cfg = cfg
        ensure_dirs(cfg)
        self.stop = threading.Event()
        self.clock = Clock()
        self.api = Api(cfg, self.clock)
        self.store = Store(cfg.db_path)
        self.cloud = EzvizCloud(cfg.ezviz_api_base)
        self.recorders = RecorderSupervisor(cfg.buffer_dir, cfg.ffmpeg, cfg.rtsp_timeout_us, self.cloud)
        self.uploader = Uploader(self.api, self.store, cfg.work_dir)
        self.preview = Preview(self.api, cfg.ffmpeg, self.recorders.directory)
        self.commands = Commands(self.api, cfg.ffprobe, self.cloud, cfg.rtsp_timeout_us)
        self.config: dict[str, Any] = {"settings": {}, "stations": []}
        self.config_version: str | None = None
        self.started = time.monotonic()
        analyse, collect = self._vision()
        self.jobs = JobRunner(cfg, self.store, self.clock, self.recorders.directory, analyse, collect)
        self._command_queue: list[dict[str, Any]] = []
        self._cq_lock = threading.Lock()

    def _vision(self) -> tuple[Callable | None, Callable | None]:
        if not self.cfg.vision.enabled:
            return None, None
        try:
            from packing_agent.vision.runner import VisionRunner
        except ImportError as e:
            log.warning("visual check not available on this PC (%s); tables with it switched on will ask a person to look", e)
            return None, None
        runner = VisionRunner(self.cfg, self.api)
        return runner.analyse, (runner.collect if self.cfg.vision.collect_dataset else None)

    # -- loops --------------------------------------------------------------------

    def _loop(self, name: str, every: Callable[[], float], fn: Callable[[], Any]) -> threading.Thread:
        def run() -> None:
            while not self.stop.is_set():
                try:
                    fn()
                except ApiError as e:
                    log.warning("%s: %s", name, e)
                except Exception:
                    log.exception("%s failed", name)
                self.stop.wait(every())
        t = threading.Thread(target=run, name=name, daemon=True)
        t.start()
        return t

    def refresh_config(self) -> None:
        cfg = self.api.config()
        self.config = cfg
        self.recorders.apply(cfg)
        cams = sum(len(s.get("cameras", [])) for s in cfg.get("stations", []))
        log.info("setup loaded: %d table(s), %d camera(s)", len(cfg.get("stations", [])), cams)

    def cameras(self) -> dict[int, dict[str, Any]]:
        return {int(c["id"]): c for st in self.config.get("stations", []) for c in st.get("cameras", [])}

    def heartbeat(self) -> None:
        seg = int((self.config.get("settings") or {}).get("segment_seconds") or 2)
        health = self.recorders.health()
        cameras = [{
            "id": h["id"],
            "health": h["health"],
            "last_frame_at_ms": self.clock.to_server(h["newest_ms"]) if h.get("newest_ms") else None,
            "error": (h.get("error") or None) and str(h["error"])[:500],
            "resolution": h.get("resolution"),
            "fps": h.get("fps"),
            "codec": h.get("codec"),
        } for h in health]
        usage = shutil.disk_usage(self.cfg.data_dir)
        status = {
            "host": platform.node()[:64],
            "uptime_s": int(time.monotonic() - self.started),
            "disk_free_bytes": usage.free,
            "disk_total_bytes": usage.total,
            "segment_seconds": seg,
            "recorder_restarts": {str(h["id"]): h.get("restarts", 0) for h in health},
            "clock_synced": self.clock.known,
            **self.store.counts(),
        }
        if abs(self.clock.offset_ms) > 2000:
            status["warning"] = f"PC clock is {self.clock.offset_ms / 1000:.1f}s off the ERP; check NTP on the recording PC"
        answer = self.api.heartbeat({
            "version": __version__,
            "clock_offset_ms": self.clock.offset_ms,
            "status": status,
            "cameras": [{k: v for k, v in c.items() if v is not None} for c in cameras],
        })
        if answer.get("config_version") and answer["config_version"] != self.config_version:
            self.refresh_config()
            self.config_version = answer["config_version"]
        if answer.get("preview_camera_ids"):
            self.preview.want(answer["preview_camera_ids"])
        if answer.get("commands"):
            with self._cq_lock:
                self._command_queue.extend(answer["commands"])

    def run_commands(self) -> None:
        with self._cq_lock:
            queue, self._command_queue = self._command_queue, []
        if queue:
            self.commands.run(queue, self.cameras())

    def cut(self) -> None:
        self.jobs.handle(self.api.jobs(), self.config)

    def send(self) -> None:
        self.uploader.run_once()
        self.uploader.send_ai()
        self.uploader.close_ready()

    def housekeeping(self) -> None:
        hours = int((self.config.get("settings") or {}).get("buffer_hours") or 12)
        removed = self.recorders.prune(hours)
        free = shutil.disk_usage(self.cfg.data_dir).free
        if free < MIN_FREE_BYTES:
            # Disk nearly full: keep recording now rather than old footage.
            removed += self.recorders.prune(max(1, hours // 2))
            log.error("disk nearly full (%.1f GB free): buffer cut to %d hours", free / 1024 ** 3, max(1, hours // 2))
        self.store.forget_closed(now_ms() - 7 * 86_400_000)
        if removed:
            log.debug("pruned %d old segments", removed)

    def run(self) -> None:
        log.info("packing recording service %s starting; data in %s", __version__, self.cfg.data_dir)
        while not self.stop.is_set():
            try:
                self.refresh_config()
                break
            except ApiError as e:
                log.error("cannot load setup from the ERP: %s (retrying)", e)
                self.stop.wait(15)
        hb = lambda: float((self.config.get("settings") or {}).get("heartbeat_seconds") or 3)  # noqa: E731
        self._loop("heartbeat", hb, self.heartbeat)
        self._loop("commands", lambda: 1.0, self.run_commands)
        self._loop("jobs", lambda: self.cfg.jobs_every_seconds, self.cut)
        self._loop("uploads", lambda: 2.0, self.send)
        self._loop("preview", lambda: 1.0, self.preview.run_once)
        self._loop("housekeeping", lambda: 300.0, self.housekeeping)
        self.stop.wait()
        log.info("stopping: closing recordings")
        self.recorders.stop_all()
        self.store.close()


def check(cfg: Config, probe_cameras: bool) -> int:
    ok = True

    def line(good: bool, what: str) -> None:
        nonlocal ok
        ok = ok and good
        print(("  OK   " if good else "  FAIL ") + what)

    print(f"packing-agent {__version__}")
    for name in (cfg.ffmpeg, cfg.ffprobe):
        found = find_binary(name)
        if found:
            ver = subprocess.run([found, "-version"], capture_output=True, text=True).stdout.splitlines()[:1]
            line(True, f"{name}: {found} ({ver[0] if ver else '?'})")
        else:
            line(False, f"{name} not found (install FFmpeg and put it on PATH, or set its path in the settings file)")
    try:
        ensure_dirs(cfg)
        probe_file = cfg.data_dir / ".write-test"
        probe_file.write_text("ok")
        probe_file.unlink()
        free = shutil.disk_usage(cfg.data_dir).free
        line(free > MIN_FREE_BYTES, f"data folder {cfg.data_dir} writable, {free / 1024 ** 3:.1f} GB free")
    except OSError as e:
        line(False, f"data folder {cfg.data_dir}: {e}")
    api = Api(cfg)
    try:
        conf = api.config()
        stations = conf.get("stations", [])
        line(True, f"ERP reached as '{conf.get('agent', {}).get('name')}': {len(stations)} table(s); clock offset {api.clock.offset_ms} ms")
        if abs(api.clock.offset_ms) > 2000:
            line(False, "PC clock differs from the ERP by more than 2 s: turn on time sync (NTP)")
        cloud = EzvizCloud(cfg.ezviz_api_base)
        for st in stations:
            for cam in st.get("cameras", []):
                try:
                    url = stream_url(cam, cloud)
                except SourceError as e:
                    line(False, f"{st['code']} / {cam['name']}: {e}")
                    continue
                if probe_cameras:
                    from packing_agent.commands import test_camera
                    r = test_camera(cam, cfg.ffprobe, cloud, cfg.rtsp_timeout_us)
                    line(bool(r["ok"]), f"{st['code']} / {cam['name']}: {r.get('message')} {r.get('resolution') or ''} {r.get('codec') or ''}")
                else:
                    line(True, f"{st['code']} / {cam['name']}: {mask(url)}")
    except ApiError as e:
        line(False, f"ERP: {e}")
    print("All good." if ok else "Something needs fixing (see FAIL above).")
    return 0 if ok else 1


def cli(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(prog="packing-agent", description="HRBD ERP packing recording service")
    parser.add_argument("-c", "--config", default=os.environ.get("PACKING_AGENT_CONFIG", "packing-agent.yaml"))
    parser.add_argument("--check", action="store_true", help="check settings, FFmpeg and the ERP, then exit")
    parser.add_argument("--probe", action="store_true", help="with --check: also connect to every camera")
    sub = parser.add_subparsers(dest="command")
    sub.add_parser("run", help="run the service (default)")
    ex = sub.add_parser("dataset-export", help="write collected frames as Label Studio tasks")
    ex.add_argument("out")
    cv = sub.add_parser("dataset-convert", help="turn a Label Studio JSON export into a YOLO dataset")
    cv.add_argument("export_json")
    cv.add_argument("out")
    tr = sub.add_parser("train", help="train the product detector (needs ultralytics)")
    tr.add_argument("data_yaml")
    tr.add_argument("--base", default="yolov8n.pt")
    tr.add_argument("--epochs", type=int, default=80)
    tr.add_argument("--imgsz", type=int, default=640)
    args = parser.parse_args(argv)

    if args.command == "dataset-convert":
        from packing_agent.vision.dataset import convert_label_studio
        print(json.dumps(convert_label_studio(Path(args.export_json), Path(args.out)), indent=2))
        return 0
    if args.command == "train":
        from packing_agent.vision.train import train
        print(train(args.data_yaml, base=args.base, epochs=args.epochs, imgsz=args.imgsz))
        return 0

    try:
        cfg = load(args.config if Path(args.config).is_file() else None)
    except ConfigError as e:
        print(f"Settings problem: {e}", file=sys.stderr)
        return 2

    if args.command == "dataset-export":
        from packing_agent.vision.dataset import export_label_studio
        print(json.dumps(export_label_studio(cfg.dataset_dir, Path(args.out)), indent=2))
        return 0
    if args.check:
        return check(cfg, args.probe)

    setup_logging(cfg)
    service = Service(cfg)

    def shutdown(*_: Any) -> None:
        service.stop.set()

    signal.signal(signal.SIGTERM, shutdown)
    signal.signal(signal.SIGINT, shutdown)
    if hasattr(signal, "SIGBREAK"):
        signal.signal(signal.SIGBREAK, shutdown)  # Windows service stop
    service.run()
    return 0
