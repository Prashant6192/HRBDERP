"""The service's own settings file (YAML or JSON).

Only what the PC needs to reach the ERP lives here. Everything about the
cameras and packing tables is set up in the ERP (Packing > Setup) and fetched
from it, so a camera is changed in one place.
"""

from __future__ import annotations

import json
import os
import shutil
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any


class ConfigError(Exception):
    pass


@dataclass
class VisionConfig:
    enabled: bool = True
    model_path: str | None = None  # a YOLO .pt trained on your products; optional
    sample_every_ms: int = 500
    min_confidence: float = 0.80
    reference_min_score: float = 0.25
    collect_dataset: bool = False


@dataclass
class Config:
    erp_url: str
    agent_key: str
    data_dir: Path
    ffmpeg: str = "ffmpeg"
    ffprobe: str = "ffprobe"
    verify_tls: bool | str = True
    request_timeout: float = 30.0
    rtsp_timeout_us: int = 10_000_000
    ezviz_api_base: str = "https://open.ezvizlife.com"
    jobs_every_seconds: float = 5.0
    log_level: str = "INFO"
    log_file: str | None = None
    vision: VisionConfig = field(default_factory=VisionConfig)

    @property
    def buffer_dir(self) -> Path:
        return self.data_dir / "buffer"

    @property
    def work_dir(self) -> Path:
        return self.data_dir / "out"

    @property
    def db_path(self) -> Path:
        return self.data_dir / "agent.db"

    @property
    def dataset_dir(self) -> Path:
        return self.data_dir / "dataset"

    @property
    def references_dir(self) -> Path:
        return self.data_dir / "references"

    def api_base(self) -> str:
        return self.erp_url.rstrip("/") + "/api/packing-agent"


def _read(path: Path) -> dict[str, Any]:
    text = path.read_text(encoding="utf-8")
    if path.suffix.lower() in (".yaml", ".yml"):
        try:
            import yaml  # type: ignore
        except ImportError as e:  # pragma: no cover
            raise ConfigError("PyYAML is needed for a .yaml settings file (pip install pyyaml), or use .json") from e
        data = yaml.safe_load(text) or {}
    else:
        data = json.loads(text or "{}")
    if not isinstance(data, dict):
        raise ConfigError(f"{path} must hold a mapping of settings")
    return data


def load(path: str | os.PathLike[str] | None) -> Config:
    raw: dict[str, Any] = {}
    if path:
        p = Path(path)
        if not p.is_file():
            raise ConfigError(f"Settings file not found: {p}")
        raw = _read(p)

    erp_url = os.environ.get("PACKING_ERP_URL") or raw.get("erp_url")
    if not erp_url:
        raise ConfigError("erp_url is not set (the ERP's address, e.g. https://erp.example.com)")
    if not str(erp_url).startswith("https://") and not raw.get("allow_insecure_http"):
        raise ConfigError("erp_url must be https:// (the key and the camera passwords travel on it)")

    key = os.environ.get("PACKING_AGENT_KEY") or raw.get("agent_key")
    key_file = os.environ.get("PACKING_AGENT_KEY_FILE") or raw.get("agent_key_file")
    if not key and key_file:
        kp = Path(key_file)
        if not kp.is_file():
            raise ConfigError(f"agent_key_file not found: {kp}")
        key = kp.read_text(encoding="utf-8").strip()
    if not key or not str(key).startswith("pka_"):
        raise ConfigError("No recording service key. Create one in the ERP (Packing > Setup) and put it in "
                          "PACKING_AGENT_KEY or agent_key_file.")

    data_dir = Path(os.environ.get("PACKING_DATA_DIR") or raw.get("data_dir") or "./packing-data").expanduser()
    vision_raw = raw.get("vision") or {}
    vision = VisionConfig(**{k: v for k, v in vision_raw.items() if k in VisionConfig.__dataclass_fields__})

    cfg = Config(
        erp_url=str(erp_url),
        agent_key=str(key),
        data_dir=data_dir,
        ffmpeg=str(raw.get("ffmpeg") or "ffmpeg"),
        ffprobe=str(raw.get("ffprobe") or "ffprobe"),
        verify_tls=raw.get("verify_tls", True),
        request_timeout=float(raw.get("request_timeout", 30)),
        rtsp_timeout_us=int(raw.get("rtsp_timeout_us", 10_000_000)),
        ezviz_api_base=str(raw.get("ezviz_api_base") or "https://open.ezvizlife.com"),
        jobs_every_seconds=float(raw.get("jobs_every_seconds", 5)),
        log_level=str(raw.get("log_level") or "INFO"),
        log_file=raw.get("log_file"),
        vision=vision,
    )
    return cfg


def ensure_dirs(cfg: Config) -> None:
    for d in (cfg.data_dir, cfg.buffer_dir, cfg.work_dir, cfg.dataset_dir, cfg.references_dir):
        d.mkdir(parents=True, exist_ok=True)


def find_binary(name: str) -> str | None:
    if os.path.sep in name or (os.altsep and os.altsep in name):
        return name if Path(name).is_file() else None
    return shutil.which(name)
