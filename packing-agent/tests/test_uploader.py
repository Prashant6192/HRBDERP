import hashlib

import pytest

from packing_agent.api import ApiError
from packing_agent.store import Store
from packing_agent.uploader import Uploader, chunk_ranges


class FakeApi:
    """Behaves like EvidenceService: pieces by index, exact sizes, checksum at the end."""

    def __init__(self, chunk_bytes=4, fail_on_chunk=None, refuse=None):
        self.chunk_bytes = chunk_bytes
        self.uploads = {}
        self.fail_on_chunk = fail_on_chunk
        self.refuse = refuse
        self.closed = {}
        self.ai = {}
        self.kept = {}

    def begin_upload(self, uuid, payload):
        if self.refuse:
            raise ApiError(422, self.refuse)
        key = (uuid, payload["kind"], payload.get("camera_id"), payload["sha256"])
        up = self.uploads.setdefault(key, {"id": f"u{len(self.uploads)}", "parts": {}, "payload": payload})
        return {"upload_id": up["id"], "status": "receiving", "chunk_bytes": self.chunk_bytes, "received": sorted(up["parts"])}

    def _up(self, upload_id):
        return next(u for u in self.uploads.values() if u["id"] == upload_id)

    def put_chunk(self, upload_id, index, body):
        if self.fail_on_chunk == index:
            self.fail_on_chunk = None
            raise ApiError(0, "connection reset")
        up = self._up(upload_id)
        total = up["payload"]["bytes"]
        count = -(-total // self.chunk_bytes)
        expected = total - index * self.chunk_bytes if index == count - 1 else self.chunk_bytes
        assert len(body) == expected
        up["parts"][index] = body
        return {}

    def finish_upload(self, upload_id):
        up = self._up(upload_id)
        whole = b"".join(up["parts"][i] for i in sorted(up["parts"]))
        assert hashlib.sha256(whole).hexdigest() == up["payload"]["sha256"]
        self.kept[upload_id] = whole
        return {"ok": True}

    def close_session(self, uuid, problems):
        self.closed[uuid] = problems
        return {"ok": True}

    def post_ai(self, uuid, result):
        self.ai[uuid] = result
        return {"ok": True}


def test_chunk_ranges_match_the_erp_numbering():
    assert list(chunk_ranges(10, 4)) == [(0, 0, 4), (1, 4, 4), (2, 8, 2)]
    assert list(chunk_ranges(8, 4)) == [(0, 0, 4), (1, 4, 4)]
    assert list(chunk_ranges(1, 8 * 1024 * 1024)) == [(0, 0, 1)]
    with pytest.raises(ValueError):
        list(chunk_ranges(5, 0))


def _queue(tmp_path, store, data=b"hello evidence!"):
    f = tmp_path / "out" / "s1" / "video.mp4"
    f.parent.mkdir(parents=True)
    f.write_bytes(data)
    store.start_session("s1", 0)
    store.add_upload("s1", "video", 7, f, len(data), hashlib.sha256(data).hexdigest(), {"started_at_ms": 1, "gaps": []})
    store.set_session_state("s1", "queued")
    return f


def test_upload_survives_a_dropped_piece_and_a_restart(tmp_path):
    db = tmp_path / "agent.db"
    store = Store(db)
    _queue(tmp_path, store)
    api = FakeApi(fail_on_chunk=2)
    Uploader(api, store, tmp_path / "out").run_once()
    assert store.counts().get("uploads_pending") == 1  # failed mid-way, will retry later
    store.close()

    store = Store(db)  # the PC restarted
    store._q("UPDATE uploads SET next_try_ms = 0")
    up = Uploader(api, store, tmp_path / "out")
    assert up.run_once() == 1
    assert list(api.kept.values()) == [b"hello evidence!"]
    up.close_ready()
    assert api.closed == {"s1": []}
    assert not (tmp_path / "out" / "s1").exists()  # cleaned up once closed


def test_refused_file_becomes_a_problem_on_close(tmp_path):
    store = Store(tmp_path / "agent.db")
    _queue(tmp_path, store)
    api = FakeApi(refuse="Evidence is written once: a different file is already kept for this packing.")
    up = Uploader(api, store, tmp_path / "out")
    up.run_once()
    up.close_ready()
    assert "written once" in api.closed["s1"][0]


def test_delivered_file_is_never_replaced(tmp_path):
    store = Store(tmp_path / "agent.db")
    f = _queue(tmp_path, store)
    up = Uploader(FakeApi(), store, tmp_path / "out")
    up.run_once()
    store.add_upload("s1", "video", 7, f, 3, "0" * 64, {})
    assert store.due_uploads(10**15) == []


def test_ai_result_is_kept_until_sent(tmp_path):
    store = Store(tmp_path / "agent.db")
    _queue(tmp_path, store)
    store.set_ai("s1", "pending", {"status": "needs_review", "confidence": 0.1, "findings": ["x"]})
    api = FakeApi()
    up = Uploader(api, store, tmp_path / "out")
    up.run_once()
    up.close_ready()
    assert (tmp_path / "out" / "s1").exists()  # kept: visual check not yet sent
    up.send_ai()
    assert api.ai["s1"]["status"] == "needs_review"
    assert not (tmp_path / "out" / "s1").exists()
