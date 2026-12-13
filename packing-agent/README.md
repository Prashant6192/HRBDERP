# Packing recording service

Runs on a PC in the warehouse, next to the packing cameras. It records every
camera continuously into a rolling buffer on its own disk, and cuts each
packing's video and photographs out of that buffer when the ERP reports the
packing, then sends them to the ERP over HTTPS.

- Cameras are only reached on the local network. The service opens **no**
  listening port; it only makes outgoing HTTPS calls to the ERP.
- Nothing is set up here except how to reach the ERP: cameras and packing
  tables are configured in the ERP (Packing › Setup).

Quick start (Linux):

```bash
sudo apt install ffmpeg python3-venv
python3 -m venv .venv && .venv/bin/pip install -r requirements.txt
cp packing-agent.example.yaml packing-agent.yaml   # set erp_url, key file, data_dir
.venv/bin/python -m packing_agent -c packing-agent.yaml --check --probe
.venv/bin/python -m packing_agent -c packing-agent.yaml
```

Run as a service: `deploy/packing-agent.service` (systemd) or `deploy/WINDOWS.md` (NSSM).
Optional visual check: `pip install -r requirements-vision.txt`.

Tests: `pip install -r requirements-dev.txt && pytest` (FFmpeg tests skip if FFmpeg is missing;
vision tests skip without the vision extras).

Full documentation: `docs/packing-verification/` (README, HARDWARE, OPERATIONS).
