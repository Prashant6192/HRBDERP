# Hardware and site setup

## Per packing table

| Item                                 | Recommendation                                                                                                                                                                            |
| ------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Overview camera                      | EZVIZ fixed indoor camera with local RTSP (e.g. C6N/C8C/H6c-class, 2 MP or better). Mounted 1.0–1.4 m above the table, pointing straight down, the whole parcel area in view with margin. |
| Label camera (optional, recommended) | Second camera at 45°, 40–70 cm from where the final label is scanned, so the AWB is legible. Without it, the overview camera's frame is used for the label photo.                         |
| Barcode scanner                      | USB HID (keyboard) 1D/2D scanner, set to send Enter after each code. 2D needed for QR labels.                                                                                             |
| Weighing scale (optional)            | Required only if "weight check" is on for the table. The packing screen asks for the weight; a USB/serial scale can be wired to type into the field (keyboard-wedge).                     |
| Light                                | Even, shadow-free 500+ lux over the table (LED panel). Avoid glare on glossy bottles; avoid backlight from windows.                                                                       |
| Screen                               | The packing screen in a browser, full-screen (F11). Speakers on — warnings are audible.                                                                                                   |

## Recording PC (one per site, up to ~8 cameras)

- Mini PC, 4-core x86 (Intel i3/i5 N-series or better), 8 GB RAM, SSD for the
  OS, **separate 1–2 TB disk** for `data_dir`. Linux (Ubuntu 22.04/24.04) or
  Windows 10/11.
- `video_mode: copy` (default) uses ~1–3 % CPU per camera. `h264` re-encoding
  uses ~25–50 % of one core per 1080p camera — budget accordingly, or use it
  only for H.265 cameras.
- Visual check: CPU is enough for barcode reading and picture matching; the
  YOLO detector wants 8+ cores or a small GPU (Jetson/RTX) above ~300
  parcels/day.
- Wired Ethernet. Not on Wi-Fi.
- On a UPS together with the cameras' PoE switch and the router (15+ minutes),
  so a power blip does not cut recordings mid-packing.

### Storage sizing

Per 1080p camera at ~2 Mbit/s (typical EZVIZ main stream):

- Rolling buffer: 2 Mbit/s × 3600 s ÷ 8 ≈ **0.9 GB per hour** → 12 h buffer ≈ 11 GB per camera.
- One packing clip of ~90 s ≈ **22 MB**; three photos ≈ 1 MB.
- Bucket: 1 000 parcels/day × 2 cameras × 23 MB ≈ **46 GB/day** → 90-day retention ≈ **4 TB**.
  With `video_mode: h264`, `max_height: 720`, CRF 28: ≈ 8 MB per clip → ~1.5 TB for 90 days.
- Upload: 46 GB over an 8-hour shift ≈ **13 Mbit/s sustained** upstream. If the
  line is slower, the queue simply catches up after the shift (the buffer must
  cover the backlog — raise `PACKING_BUFFER_HOURS` and the disk to match).

## Network

- Put cameras and the recording PC on their own VLAN / switch. The cameras
  need **no** internet for RTSP recording (block it if possible; EZVIZ cloud
  cameras are the exception).
- DHCP reservation (or static IP) for every camera, so its address in the ERP
  stays right.
- Router: no port forwarding to cameras or the PC, UPnP off.
- Outgoing HTTPS (443) from the PC to the ERP host must be allowed.

## EZVIZ camera setup

1. Add the camera in the EZVIZ app as usual (Wi-Fi models: then switch to
   Ethernet if the model has a port).
2. **Turn on local RTSP**: EZVIZ app › camera › Settings › (More / LAN Live View
   / "RTSP") — the location differs by model and firmware; on some models it is
   only available through EZVIZ Studio / SADP tools. Turn **off** "image
   encryption / video encryption", otherwise the RTSP picture is unreadable.
3. Credentials: user `admin`, password = the **6-letter verification code** on
   the camera's sticker (enter it in the ERP; it is stored encrypted).
4. Stream path: start with `/ch1/main` (main stream). Alternatives seen on
   EZVIZ / Hikvision-family firmware: `/h264/ch1/main/av_stream`,
   `/Streaming/Channels/101`, `/h264_stream`. Use "Test" in Packing › Setup —
   it connects from the recording PC and shows resolution, codec and fps.
5. Codec: prefer **H.264** in the camera settings if offered. H.265 records
   fine but does not play in every browser; then set `PACKING_VIDEO_MODE=h264`
   so the PC re-encodes.
6. Turn off the camera's own audio recording if possible; the ERP records no
   audio unless switched on per camera.
7. Turn off night-vision IR if the area is lit (IR flips the picture to
   black-and-white and hurts barcode reading).
8. ONVIF: if the model supports it, set protocol "ONVIF" and the ONVIF port
   (often 80 or 8000) — the PC asks the camera for its stream address
   (`pip install onvif-zeep`).
9. EZVIZ cloud: only for models without RTSP. Create an app on the EZVIZ Open
   Platform, enter app key/secret and device serial in the ERP. The picture
   then comes through EZVIZ's servers over the internet with several seconds of
   delay — the weakest option for evidence.

## Time sync

- ERP: server time (Laravel Cloud, NTP-synced).
- Recording PC: must run NTP (`timedatectl status` → "System clock
  synchronized: yes"; Windows: `w32tm /query /status`). The service measures
  and compensates its offset to the ERP, and warns above 2 s.
- Cameras: set the camera's time zone and NTP in the EZVIZ app so the on-image
  timestamp matches; the recording itself is timed by the PC, not the camera.

## Needs on-site testing before production

These depend on the actual cameras, network and people, and cannot be proven
in software alone. Test each with real packings before switching
"Evidence required" on for a table:

1. **RTSP path and login for each EZVIZ model/firmware** — use Test in
   Packing › Setup; some models need RTSP enabled via EZVIZ Studio/SADP, some
   don't offer RTSP at all (then ONVIF or EZVIZ cloud).
2. **Video encryption off** — an encrypted stream records as noise.
3. **Codec and browser playback** — H.265 vs H.264; check a clip plays on the
   supervisors' browsers; decide on `video_mode`.
4. **Segment continuity** — ffmpeg with `-c copy` cuts segments on key frames;
   check the camera's key-frame interval (I-frame interval ≤ 2 s recommended)
   and that clips start before the label scan and end after the seal.
5. **Recovery after drops** — unplug a camera / the switch for 30 s mid-packing:
   the clip must show a gap, evidence must be marked incomplete, the parcel
   held; recording must resume by itself.
6. **Clock drift** — compare the PC clock to the ERP over a week (heartbeat
   offset on the dashboard); photo moments must match the physical action.
7. **Photo timing vs physical action** — the open photo is taken when the
   last product is scanned, the label photo at the final label scan and the
   sealed photo 1.5 s later. Check on real packings that the photos show
   what they should; adjust the station's habits (scan label after taping)
   or the delay in `packing_agent/jobs.py` if needed.
8. **Camera placement and lighting** — label legible in the label photo,
   products identifiable in the open photo, no glare.
9. **Scanner behaviour** — sends Enter, reads all your product barcodes and
   courier labels (Amazon/Flipkart/Myntra/Shiprocket formats) first time.
10. **Weighing scale integration** — if used, how the weight gets into the
    field (manual entry vs keyboard-wedge) and the tolerance per table.
11. **Upload bandwidth** — a full shift's evidence must clear the queue before
    the buffer rolls over; watch "bytes pending" in the heartbeat status.
12. **UPS behaviour** — pull the mains: cameras, switch, PC and router must
    stay up; after a full power cut, the service must start on boot and catch
    up (check the systemd/NSSM auto-start).
13. **Visual check accuracy** — leave it off until a detector has been trained
    on your own products and tested; measure false holds and misses on a few
    hundred real packings. It never auto-approves, but too many false holds
    slow dispatch.
14. **PC load** — CPU/disk with all cameras recording plus clip cutting at peak
    (and re-encoding, if `h264`).
15. **Disk sizing** — buffer + queue at peak; the service halves the buffer if
    free space falls under 5 GB, which shortens how long an outage it can
    survive.
