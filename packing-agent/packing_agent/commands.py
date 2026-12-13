"""Things the ERP asks the service to do (sent in the heartbeat answer)."""

from __future__ import annotations

import logging
from typing import Any

from packing_agent.api import Api, ApiError
from packing_agent.clipper import ClipError, fps_of, probe
from packing_agent.sources import EzvizCloud, SourceError, mask, stream_url

log = logging.getLogger(__name__)


def test_camera(camera: dict[str, Any], ffprobe: str, cloud: EzvizCloud | None, rtsp_timeout_us: int) -> dict[str, Any]:
    """Connect to the camera the way the recorder does and report what comes back."""
    try:
        url = stream_url(camera, cloud)
    except SourceError as e:
        return {"ok": False, "message": str(e)[:500]}
    try:
        stream = probe(ffprobe, url, timeout=25, rtsp_timeout_us=rtsp_timeout_us)
    except (ClipError, OSError) as e:
        return {"ok": False, "message": mask(str(e))[:500], "url": mask(url)[:255]}
    except Exception as e:  # subprocess timeout etc.
        return {"ok": False, "message": f"No answer from the camera: {e}"[:500], "url": mask(url)[:255]}
    codec = str(stream.get("codec_name") or "")
    result: dict[str, Any] = {
        "ok": True,
        "resolution": f"{stream.get('width')}x{stream.get('height')}",
        "codec": codec[:16],
        "fps": fps_of(stream),
        "url": mask(url)[:255],
        "message": "Connected." + (" H.265 plays in Edge/Safari but not every browser; set video mode to h264 in the ERP if needed." if codec in ("hevc", "h265") else ""),
    }
    return result


class Commands:
    def __init__(self, api: Api, ffprobe: str, cloud: EzvizCloud | None, rtsp_timeout_us: int) -> None:
        self.api = api
        self.ffprobe = ffprobe
        self.cloud = cloud
        self.rtsp_timeout_us = rtsp_timeout_us

    def run(self, commands: list[dict[str, Any]], cameras: dict[int, dict[str, Any]]) -> None:
        for cmd in commands:
            ctype = cmd.get("type")
            camera = cameras.get(int(cmd.get("camera_id") or 0))
            if ctype == "test":
                result = test_camera(camera, self.ffprobe, self.cloud, self.rtsp_timeout_us) if camera else \
                    {"ok": False, "message": "This service does not have that camera in its setup yet; try again in a few seconds."}
            else:
                result = {"ok": False, "message": f"Unknown command {ctype!r}"}
            try:
                self.api.command_done(int(cmd["id"]), {k: v for k, v in result.items() if v is not None})
            except ApiError as e:
                log.warning("command %s: %s", cmd.get("id"), e)
