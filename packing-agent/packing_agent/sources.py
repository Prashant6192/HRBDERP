"""Where a camera's picture comes from.

* rtsp        – the camera's own RTSP stream on the local network (preferred).
                EZVIZ: turn RTSP on in the EZVIZ app (or iVMS/SADP), user
                "admin", password = the 6-letter verification code printed on
                the camera. Common paths: /ch1/main, /h264/ch1/main/av_stream,
                /Streaming/Channels/101 (Hikvision-family firmware).
* onvif       – asks the camera for its stream address over ONVIF
                (needs `onvif-zeep`), then records that RTSP stream.
* ezviz_cloud – for models without local RTSP: the EZVIZ Open Platform hands
                out a live HLS address for the device serial. This goes through
                the internet and EZVIZ's servers, adds several seconds of delay
                and is the weakest option for evidence; use only if RTSP is
                impossible.
"""

from __future__ import annotations

import logging
import threading
import time
from typing import Any
from urllib.parse import quote, urlsplit, urlunsplit

import requests

log = logging.getLogger(__name__)


class SourceError(Exception):
    pass


def rtsp_url(camera: dict[str, Any]) -> str:
    if camera.get("rtsp_url"):
        return str(camera["rtsp_url"])
    ip = camera.get("ip_address")
    if not ip:
        raise SourceError(f"Camera {camera.get('name')} has no IP address")
    user = camera.get("username") or ""
    password = camera.get("password") or ""
    auth = ""
    if user:
        auth = quote(user, safe="") + (":" + quote(password, safe="") if password else "") + "@"
    path = "/" + str(camera.get("stream_path") or "/ch1/main").lstrip("/")
    return f"rtsp://{auth}{ip}:{int(camera.get('rtsp_port') or 554)}{path}"


def with_credentials(url: str, user: str | None, password: str | None) -> str:
    parts = urlsplit(url)
    if not user or "@" in parts.netloc:
        return url
    auth = quote(user, safe="") + (":" + quote(password or "", safe="") if password else "")
    return urlunsplit((parts.scheme, f"{auth}@{parts.netloc}", parts.path, parts.query, parts.fragment))


def mask(url: str) -> str:
    """The address with any password hidden, for logs and the ERP."""
    parts = urlsplit(url)
    if "@" not in parts.netloc:
        return url
    creds, host = parts.netloc.rsplit("@", 1)
    user = creds.split(":", 1)[0]
    return urlunsplit((parts.scheme, f"{user}:****@{host}", parts.path, "", ""))


def onvif_stream_url(camera: dict[str, Any]) -> str:
    try:
        from onvif import ONVIFCamera  # type: ignore
    except ImportError as e:
        raise SourceError("ONVIF cameras need the onvif-zeep package (pip install onvif-zeep)") from e
    ip = camera.get("ip_address")
    port = int(camera.get("onvif_port") or 80)
    user = camera.get("username") or "admin"
    password = camera.get("password") or ""
    try:
        cam = ONVIFCamera(ip, port, user, password)
        media = cam.create_media_service()
        profiles = media.GetProfiles()
        if not profiles:
            raise SourceError("The camera reports no ONVIF media profiles")
        req = media.create_type("GetStreamUri")
        req.ProfileToken = profiles[0].token  # first profile = main stream
        req.StreamSetup = {"Stream": "RTP-Unicast", "Transport": {"Protocol": "RTSP"}}
        uri = media.GetStreamUri(req).Uri
    except SourceError:
        raise
    except Exception as e:  # zeep/network errors
        raise SourceError(f"ONVIF failed: {e}") from e
    return with_credentials(str(uri), user, password)


class EzvizCloud:
    """EZVIZ Open Platform: app key + secret → access token → live HLS address."""

    def __init__(self, base: str, timeout: float = 15) -> None:
        self.base = base.rstrip("/")
        self.timeout = timeout
        self._tokens: dict[str, tuple[str, float]] = {}
        self._lock = threading.Lock()

    def _post(self, path: str, data: dict[str, Any]) -> dict[str, Any]:
        try:
            r = requests.post(self.base + path, data=data, timeout=self.timeout)
            body = r.json()
        except (requests.RequestException, ValueError) as e:
            raise SourceError(f"EZVIZ cloud not reachable: {e}") from e
        if str(body.get("code")) != "200":
            raise SourceError(f"EZVIZ cloud said {body.get('code')}: {body.get('msg')}")
        return body.get("data") or {}

    def token(self, app_key: str, app_secret: str) -> str:
        with self._lock:
            cached = self._tokens.get(app_key)
            if cached and cached[1] - 3600 > time.time():
                return cached[0]
            data = self._post("/api/lapp/token/get", {"appKey": app_key, "appSecret": app_secret})
            token = str(data["accessToken"])
            expires = float(data.get("expireTime", 0)) / 1000 or time.time() + 6 * 86400
            self._tokens[app_key] = (token, expires)
            return token

    def live_url(self, camera: dict[str, Any]) -> str:
        key, secret, serial = camera.get("cloud_app_key"), camera.get("cloud_app_secret"), camera.get("serial_number")
        if not (key and secret and serial):
            raise SourceError("EZVIZ cloud cameras need the app key, app secret and device serial")
        data = self._post("/api/lapp/v2/live/address/get", {
            "accessToken": self.token(str(key), str(secret)),
            "deviceSerial": str(serial),
            "channelNo": int(camera.get("channel_no") or 1),
            "protocol": 2,  # HLS
            "quality": 1,   # HD
            "expireTime": 86400,
        })
        url = data.get("url")
        if not url:
            raise SourceError("EZVIZ cloud returned no live address")
        return str(url)


def stream_url(camera: dict[str, Any], cloud: EzvizCloud | None = None) -> str:
    protocol = camera.get("protocol") or "rtsp"
    if protocol == "rtsp":
        return rtsp_url(camera)
    if protocol == "onvif":
        return onvif_stream_url(camera)
    if protocol == "ezviz_cloud":
        if cloud is None:
            raise SourceError("EZVIZ cloud is not configured on this PC")
        return cloud.live_url(camera)
    raise SourceError(f"Unknown camera protocol {protocol!r}")


def input_args(url: str, rtsp_timeout_us: int) -> list[str]:
    """ffmpeg input options for this address."""
    if url.startswith("rtsp://") or url.startswith("rtsps://"):
        # TCP: no lost packets (= no grey smears) on a busy network.
        return ["-rtsp_transport", "tcp", "-timeout", str(rtsp_timeout_us), "-i", url]
    return ["-rw_timeout", str(rtsp_timeout_us), "-i", url]
