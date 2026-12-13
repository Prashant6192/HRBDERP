"""The ERP's recording-service API (routes/packing-agent.php)."""

from __future__ import annotations

import logging
import random
import time
from typing import Any

import requests

from packing_agent import __version__
from packing_agent.clock import Clock, now_ms
from packing_agent.config import Config

log = logging.getLogger(__name__)


class ApiError(Exception):
    def __init__(self, status: int, message: str) -> None:
        super().__init__(f"{status}: {message}")
        self.status = status
        self.message = message

    @property
    def rejected(self) -> bool:
        """The ERP refused this on its merits (422/404/409): sending it again will not help."""
        return self.status in (404, 409, 422)


class Api:
    def __init__(self, cfg: Config, clock: Clock | None = None, session: requests.Session | None = None) -> None:
        self.cfg = cfg
        self.clock = clock or Clock()
        self.http = session or requests.Session()
        self.http.headers.update({
            "Authorization": f"Bearer {cfg.agent_key}",
            "Accept": "application/json",
            "User-Agent": f"hrbd-packing-agent/{__version__}",
        })
        self.http.verify = cfg.verify_tls

    # -- plumbing -----------------------------------------------------------------

    def _call(self, method: str, path: str, *, retries: int = 3, raw: bool = False, **kw: Any) -> Any:
        url = self.cfg.api_base() + path
        kw.setdefault("timeout", self.cfg.request_timeout)
        delay = 1.0
        for attempt in range(retries + 1):
            sent = now_ms()
            try:
                resp = self.http.request(method, url, **kw)
            except requests.RequestException as e:
                if attempt >= retries:
                    raise ApiError(0, f"ERP not reachable: {e}") from e
                time.sleep(delay + random.random())
                delay = min(delay * 2, 30)
                continue
            received = now_ms()
            if resp.status_code >= 500 or resp.status_code == 429:
                if attempt >= retries:
                    raise ApiError(resp.status_code, resp.text[:300])
                retry_after = resp.headers.get("Retry-After")
                time.sleep(float(retry_after) if retry_after and retry_after.isdigit() else delay + random.random())
                delay = min(delay * 2, 30)
                continue
            if resp.status_code >= 400:
                raise ApiError(resp.status_code, self._message(resp))
            if raw:
                return resp
            data = resp.json() if resp.content else {}
            if isinstance(data, dict) and "server_time_ms" in data:
                self.clock.observe(sent, received, int(data["server_time_ms"]))
            return data
        raise ApiError(0, "unreachable")  # pragma: no cover

    @staticmethod
    def _message(resp: requests.Response) -> str:
        try:
            data = resp.json()
            if isinstance(data, dict):
                if data.get("errors"):
                    return "; ".join(f"{k}: {', '.join(v)}" for k, v in data["errors"].items())
                return str(data.get("message") or resp.text[:300])
        except ValueError:
            pass
        return resp.text[:300]

    # -- calls --------------------------------------------------------------------

    def config(self) -> dict[str, Any]:
        return self._call("GET", "/config")

    def heartbeat(self, report: dict[str, Any]) -> dict[str, Any]:
        return self._call("POST", "/heartbeat", json=report, retries=0)

    def jobs(self) -> list[dict[str, Any]]:
        return list(self._call("GET", "/jobs").get("jobs", []))

    def begin_upload(self, session_uuid: str, payload: dict[str, Any]) -> dict[str, Any]:
        return self._call("POST", f"/sessions/{session_uuid}/uploads", json=payload)

    def put_chunk(self, upload_id: str, index: int, body: bytes) -> dict[str, Any]:
        return self._call("PUT", f"/uploads/{upload_id}/chunks/{index}", data=body,
                          headers={"Content-Type": "application/octet-stream"}, timeout=max(self.cfg.request_timeout, 120))

    def finish_upload(self, upload_id: str) -> dict[str, Any]:
        return self._call("POST", f"/uploads/{upload_id}/finish", timeout=max(self.cfg.request_timeout, 300))

    def close_session(self, session_uuid: str, problems: list[str]) -> dict[str, Any]:
        return self._call("POST", f"/sessions/{session_uuid}/close", json={"problems": problems[:50]})

    def post_ai(self, session_uuid: str, result: dict[str, Any]) -> dict[str, Any]:
        return self._call("POST", f"/sessions/{session_uuid}/ai", json=result)

    def post_preview(self, camera_id: int, jpeg: bytes) -> None:
        self._call("POST", f"/cameras/{camera_id}/preview", data=jpeg, headers={"Content-Type": "image/jpeg"}, retries=0, timeout=10)

    def command_done(self, command_id: int, result: dict[str, Any]) -> None:
        self._call("POST", f"/commands/{command_id}", json=result)

    def references(self) -> list[dict[str, Any]]:
        return list(self._call("GET", "/references").get("products", []))

    def reference_image(self, item_id: int) -> bytes | None:
        try:
            return self._call("GET", f"/references/{item_id}/image", raw=True).content
        except ApiError as e:
            if e.status == 404:
                return None
            raise
