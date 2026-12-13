"""Sending the evidence: resumable, checked, and never given up on silently.

A file goes in pieces (the size the ERP asks for). The ERP says which pieces
it already has, so after a dropped connection only the rest are sent. The
SHA-256 is worked out here, before sending, and the ERP checks the whole
file against it; a damaged file is refused and sent again.
"""

from __future__ import annotations

import logging
import shutil
from pathlib import Path
from typing import Any, Iterator

from packing_agent.api import Api, ApiError
from packing_agent.clock import now_ms
from packing_agent.store import Store

log = logging.getLogger(__name__)


def chunk_ranges(total: int, chunk: int) -> Iterator[tuple[int, int, int]]:
    """(index, offset, length) for each piece, as the ERP numbers them."""
    if chunk <= 0:
        raise ValueError("chunk size must be positive")
    count = max(1, -(-total // chunk))
    for i in range(count):
        off = i * chunk
        yield i, off, min(chunk, total - off)


def read_chunk(path: Path, offset: int, length: int) -> bytes:
    with open(path, "rb") as f:
        f.seek(offset)
        data = f.read(length)
    if len(data) != length:
        raise OSError(f"{path} is shorter than expected")
    return data


class Uploader:
    def __init__(self, api: Api, store: Store, work_dir: Path) -> None:
        self.api = api
        self.store = store
        self.work_dir = work_dir

    def send(self, row: dict[str, Any]) -> None:
        path = Path(row["path"])
        if not path.is_file():
            raise FileNotFoundError(f"{path} is gone from this PC")
        meta = row["meta"]
        payload = {
            "kind": row["kind"],
            "camera_id": row["camera_id"],
            "bytes": row["bytes"],
            "sha256": row["sha256"],
            "started_at_ms": meta.get("started_at_ms"),
            "ended_at_ms": meta.get("ended_at_ms"),
            "duration_ms": meta.get("duration_ms"),
            "gaps": meta.get("gaps") or None,
            "meta": meta.get("extra") or None,
        }
        state = self.api.begin_upload(row["session_uuid"], {k: v for k, v in payload.items() if v is not None})
        upload_id = state["upload_id"]
        if state.get("status") == "receiving":
            have = set(int(i) for i in state.get("received") or [])
            for index, offset, length in chunk_ranges(int(row["bytes"]), int(state["chunk_bytes"])):
                if index in have:
                    continue
                self.api.put_chunk(upload_id, index, read_chunk(path, offset, length))
        self.api.finish_upload(upload_id)

    def run_once(self) -> int:
        sent = 0
        for row in self.store.due_uploads(now_ms()):
            label = f"{row['session_uuid']} {row['kind']} cam {row['camera_id']}"
            try:
                self.send(row)
            except FileNotFoundError as e:
                self.store.upload_rejected(row["id"], str(e))
                self.store.add_problem(row["session_uuid"], f"{row['kind']} was lost on the recording PC before it was sent")
                log.error("%s: %s", label, e)
            except ApiError as e:
                if e.rejected:
                    self.store.upload_rejected(row["id"], e.message)
                    self.store.add_problem(row["session_uuid"], f"{row['kind']} refused by the ERP: {e.message}"[:200])
                    log.error("%s: refused: %s", label, e.message)
                else:
                    wait = self.store.upload_retry(row["id"], str(e), now_ms())
                    log.warning("%s: %s; trying again in %ds", label, e, wait // 1000)
            except OSError as e:
                wait = self.store.upload_retry(row["id"], str(e), now_ms())
                log.warning("%s: %s; trying again in %ds", label, e, wait // 1000)
            else:
                self.store.upload_done(row["id"])
                sent += 1
                log.info("%s: sent (%d bytes)", label, row["bytes"])
        return sent

    def close_ready(self) -> int:
        closed = 0
        for s in self.store.ready_to_close():
            try:
                self.api.close_session(s["uuid"], s["problems"])
            except ApiError as e:
                if not e.rejected:
                    log.warning("close %s: %s", s["uuid"], e)
                    continue
                log.error("close %s refused: %s", s["uuid"], e.message)
            self.store.set_session_state(s["uuid"], "closed", now_ms())
            closed += 1
            if self.store.session(s["uuid"])["ai_state"] != "pending":  # type: ignore[index]
                shutil.rmtree(self.work_dir / s["uuid"], ignore_errors=True)
        return closed

    def send_ai(self) -> int:
        n = 0
        for row in self.store.ai_due():
            try:
                self.api.post_ai(row["uuid"], row["result"])
            except ApiError as e:
                if not e.rejected:
                    continue
                log.error("ai %s refused: %s", row["uuid"], e.message)
            self.store.set_ai(row["uuid"], "done")
            s = self.store.session(row["uuid"])
            if s and s["state"] == "closed":
                shutil.rmtree(self.work_dir / row["uuid"], ignore_errors=True)
            n += 1
        return n
