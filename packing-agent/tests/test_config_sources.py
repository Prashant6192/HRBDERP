import pytest

from packing_agent.config import ConfigError, load
from packing_agent.sources import input_args, mask, rtsp_url, with_credentials


def test_config_needs_https_and_a_key(tmp_path, monkeypatch):
    monkeypatch.delenv("PACKING_AGENT_KEY", raising=False)
    f = tmp_path / "a.json"
    f.write_text('{"erp_url": "http://erp.local", "agent_key": "pka_x"}')
    with pytest.raises(ConfigError, match="https"):
        load(f)
    f.write_text('{"erp_url": "https://erp.local"}')
    with pytest.raises(ConfigError, match="key"):
        load(f)
    monkeypatch.setenv("PACKING_AGENT_KEY", "pka_abc")
    cfg = load(f)
    assert cfg.agent_key == "pka_abc" and cfg.api_base() == "https://erp.local/api/packing-agent"


def test_rtsp_url_and_masking():
    cam = {"ip_address": "192.168.1.50", "rtsp_port": 554, "stream_path": "ch1/main", "username": "admin", "password": "AB@CD/1"}
    url = rtsp_url(cam)
    assert url == "rtsp://admin:AB%40CD%2F1@192.168.1.50:554/ch1/main"
    assert mask(url) == "rtsp://admin:****@192.168.1.50:554/ch1/main"
    assert rtsp_url({**cam, "rtsp_url": "rtsp://given"}) == "rtsp://given"
    assert with_credentials("rtsp://10.0.0.2/stream", "admin", "pw") == "rtsp://admin:pw@10.0.0.2/stream"
    assert input_args(url, 5)[:2] == ["-rtsp_transport", "tcp"]
