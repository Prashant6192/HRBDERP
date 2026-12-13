"""The service's own small database (SQLite in the data folder).

It remembers which packings have been cut, which files still have to reach
the ERP, and what went wrong — so a restart or a week-long internet outage
loses nothing: sending simply carries on.
"""

from __future__ import annotations

import json
import sqlite3
import threading
from pathlib import Path
from typing import Any

SCHEMA = """
CREATE TABLE IF NOT EXISTS sessions (
    uuid TEXT PRIMARY KEY,
    state TEXT NOT NULL,              -- cutting | queued | closed
    problems TEXT NOT NULL DEFAULT '[]',
    ai_state TEXT NOT NULL DEFAULT 'none', -- none | pending | done
    ai_result TEXT,
    created_ms INTEGER NOT NULL,
    closed_ms INTEGER
);
CREATE TABLE IF NOT EXISTS uploads (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    session_uuid TEXT NOT NULL,
    kind TEXT NOT NULL,
    camera_id INTEGER,
    path TEXT NOT NULL,
    bytes INTEGER NOT NULL,
    sha256 TEXT NOT NULL,
    meta TEXT NOT NULL DEFAULT '{}',
    status TEXT NOT NULL DEFAULT 'pending', -- pending | done | rejected
    attempts INTEGER NOT NULL DEFAULT 0,
    next_try_ms INTEGER NOT NULL DEFAULT 0,
    last_error TEXT,
    UNIQUE (session_uuid, kind, camera_id)
);
CREATE INDEX IF NOT EXISTS uploads_due ON uploads (status, next_try_ms);
"""


class Store:
    def __init__(self, path: Path) -> None:
        path.parent.mkdir(parents=True, exist_ok=True)
        self._db = sqlite3.connect(str(path), check_same_thread=False, isolation_level=None)
        self._db.row_factory = sqlite3.Row
        self._db.execute("PRAGMA journal_mode=WAL")
        self._db.execute("PRAGMA synchronous=FULL")
        self._db.executescript(SCHEMA)
        self._lock = threading.RLock()

    def close(self) -> None:
        self._db.close()

    def _q(self, sql: str, args: tuple[Any, ...] = ()) -> list[sqlite3.Row]:
        with self._lock:
            return self._db.execute(sql, args).fetchall()

    # -- sessions -----------------------------------------------------------------

    def session(self, uuid: str) -> dict[str, Any] | None:
        rows = self._q("SELECT * FROM sessions WHERE uuid = ?", (uuid,))
        if not rows:
            return None
        row = dict(rows[0])
        row["problems"] = json.loads(row["problems"])
        return row

    def start_session(self, uuid: str, now_ms: int) -> None:
        self._q("INSERT OR IGNORE INTO sessions (uuid, state, created_ms) VALUES (?, 'cutting', ?)", (uuid, now_ms))

    def set_session_state(self, uuid: str, state: str, now_ms: int | None = None) -> None:
        if state == "closed":
            self._q("UPDATE sessions SET state = ?, closed_ms = ? WHERE uuid = ?", (state, now_ms, uuid))
        else:
            self._q("UPDATE sessions SET state = ? WHERE uuid = ?", (state, uuid))

    def add_problem(self, uuid: str, problem: str) -> None:
        with self._lock:
            s = self.session(uuid)
            if s is None:
                return
            problems = s["problems"]
            if problem not in problems:
                problems.append(problem[:200])
            self._q("UPDATE sessions SET problems = ? WHERE uuid = ?", (json.dumps(problems), uuid))

    def set_ai(self, uuid: str, state: str, result: dict[str, Any] | None = None) -> None:
        self._q("UPDATE sessions SET ai_state = ?, ai_result = COALESCE(?, ai_result) WHERE uuid = ?",
                (state, json.dumps(result) if result is not None else None, uuid))

    def ai_due(self) -> list[dict[str, Any]]:
        rows = self._q("SELECT uuid, ai_result FROM sessions WHERE ai_state = 'pending' AND ai_result IS NOT NULL")
        return [{"uuid": r["uuid"], "result": json.loads(r["ai_result"])} for r in rows]

    def ready_to_close(self) -> list[dict[str, Any]]:
        rows = self._q(
            "SELECT s.uuid FROM sessions s WHERE s.state = 'queued' AND NOT EXISTS "
            "(SELECT 1 FROM uploads u WHERE u.session_uuid = s.uuid AND u.status = 'pending')"
        )
        return [self.session(r["uuid"]) for r in rows]  # type: ignore[misc]

    def forget_closed(self, before_ms: int) -> int:
        with self._lock:
            uuids = [r["uuid"] for r in self._q("SELECT uuid FROM sessions WHERE state = 'closed' AND ai_state != 'pending' AND closed_ms < ?", (before_ms,))]
            for u in uuids:
                self._q("DELETE FROM uploads WHERE session_uuid = ?", (u,))
                self._q("DELETE FROM sessions WHERE uuid = ?", (u,))
            return len(uuids)

    # -- uploads ------------------------------------------------------------------

    def add_upload(self, uuid: str, kind: str, camera_id: int | None, path: Path, size: int, sha256: str, meta: dict[str, Any]) -> None:
        # A file already delivered is never swapped for a re-cut one: the ERP keeps the first.
        done = self._q("SELECT 1 FROM uploads WHERE session_uuid = ? AND kind = ? AND camera_id IS ? AND status = 'done'", (uuid, kind, camera_id))
        if done:
            return
        self._q(
            "INSERT OR REPLACE INTO uploads (session_uuid, kind, camera_id, path, bytes, sha256, meta) VALUES (?, ?, ?, ?, ?, ?, ?)",
            (uuid, kind, camera_id, str(path), size, sha256, json.dumps(meta)),
        )

    def due_uploads(self, now_ms: int, limit: int = 20) -> list[dict[str, Any]]:
        rows = self._q("SELECT * FROM uploads WHERE status = 'pending' AND next_try_ms <= ? ORDER BY id LIMIT ?", (now_ms, limit))
        out = []
        for r in rows:
            d = dict(r)
            d["meta"] = json.loads(d["meta"])
            out.append(d)
        return out

    def upload_done(self, upload_id: int) -> None:
        self._q("UPDATE uploads SET status = 'done', last_error = NULL WHERE id = ?", (upload_id,))

    def upload_rejected(self, upload_id: int, error: str) -> None:
        self._q("UPDATE uploads SET status = 'rejected', last_error = ? WHERE id = ?", (error[:500], upload_id))

    def upload_retry(self, upload_id: int, error: str, now_ms: int) -> int:
        with self._lock:
            attempts = self._q("SELECT attempts FROM uploads WHERE id = ?", (upload_id,))[0]["attempts"] + 1
            wait = min(5_000 * 2 ** min(attempts, 10), 600_000)
            self._q("UPDATE uploads SET attempts = ?, next_try_ms = ?, last_error = ? WHERE id = ?",
                    (attempts, now_ms + wait, error[:500], upload_id))
            return wait

    def counts(self) -> dict[str, int]:
        rows = self._q("SELECT status, COUNT(*) AS n, COALESCE(SUM(bytes), 0) AS b FROM uploads GROUP BY status")
        out = {f"uploads_{r['status']}": int(r["n"]) for r in rows}
        out["bytes_pending"] = sum(int(r["b"]) for r in rows if r["status"] == "pending")
        out["sessions_open"] = int(self._q("SELECT COUNT(*) AS n FROM sessions WHERE state != 'closed'")[0]["n"])
        return out
