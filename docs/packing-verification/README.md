# Camera-verified packing — how it works

Goal: no parcel leaves the warehouse without verified contents, the name of the
person who packed it, and retrievable video and photographs of the packing.

## Parts

| Part                                        | Where                                                                          | What it does                                                                                                                                                                                            |
| ------------------------------------------- | ------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Packing screen (Floor › Pack, station mode) | ERP, browser at the packing table                                              | Barcode-driven: label scan opens the packing, every product is scanned and checked against the order, final label scan seals. Blocks wrong products and wrong quantities with a sound and a red screen. |
| Packing sessions, event log, verdicts       | ERP (`app/Domain/Packing`)                                                     | One session per packing, an append-only hash-chained log of every scan, the verdict (verified / needs review / failed / overridden) and the dispatch gate.                                              |
| Recording service                           | Warehouse PC (`packing-agent/`)                                                | Records the cameras all the time into a rolling buffer, cuts each packing's evidence, sends it, runs the optional visual check.                                                                         |
| Evidence store                              | Object storage bucket (Laravel Cloud `files` disk, or `PACKING_EVIDENCE_DISK`) | Write-once videos and photographs, each with its SHA-256.                                                                                                                                               |
| Supervisor pages                            | ERP: Packing › Evidence, Dashboard, Setup                                      | Search evidence, download the evidence package, review / override / dispute, live camera status, camera setup.                                                                                          |

## Data flow for one parcel

```
 packer scans AWB ──► ERP opens session (time T0, ms)          cameras ──RTSP (LAN)──► recording PC
 scans products   ──► ERP checks each, logs it                                        rolling 2-s segments
 last product in  ──► ERP logs all_in (T1)                                             on local disk (12 h)
 scans label      ──► ERP checks label, seals (T2), stock out
                                │
                                ▼
 recording PC polls GET /jobs ◄─┘  every 5 s (outgoing HTTPS only)
   cuts video  [T0 − pre-roll, T2 + post-roll] per camera   (pre-roll comes from the buffer)
   photos: open (T1, overview), label (T2, label camera), sealed (T2+1.5 s, overview)
   SHA-256 each file → chunked, resumable upload → ERP checks checksum → bucket (write-once)
   POST /close with anything missing or interrupted → ERP marks evidence complete/incomplete
   optional visual check → POST /ai (can only hold a parcel, never pass one on its own)
                                │
                                ▼
 ERP verdict: verified ─► may be handed over / dispatched
              needs review / failed / evidence missing ─► held until a supervisor reviews or overrides
```

The employee never operates the camera: recording is continuous and the
clips are cut from the moments the scans happened.

### Why a rolling buffer instead of start/stop recording

- The 5-second pre-roll is simply footage that was already on disk.
- An internet outage loses nothing: the ERP's moments are absolute times, the
  buffer keeps 12 hours (configurable), and clips are cut when the connection
  returns. The local queue (SQLite) survives restarts.
- A camera dropping mid-packing shows up as a gap in that clip; the gap is
  reported, the evidence is marked incomplete and the parcel needs a person.

### Time

All moments are in the ERP's clock (ms). The recording PC measures its offset
on every call (round-trip midpoint, best of the last 20 samples), converts the
ERP's times to its own clock to cut, and reports the offset in its heartbeat.
An offset above 2 s is shown as a warning. Cameras' own clocks are not used.

## Agent API (`routes/packing-agent.php`)

All calls: `Authorization: Bearer pka_…`, HTTPS, throttled to 600/min.

| Call                                                                                        | Purpose                                                                                                                                               |
| ------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------- |
| `GET config`                                                                                | Tables and cameras this PC records (camera passwords included — only to this PC, only over HTTPS), recording settings.                                |
| `POST heartbeat`                                                                            | Camera health, clock offset, disk/queue status. Answer: `server_time_ms`, cameras someone is watching live, commands (camera test), `config_version`. |
| `GET jobs`                                                                                  | Open packings and packings whose evidence is awaited, with all moments in ms.                                                                         |
| `POST sessions/{uuid}/uploads` → `PUT uploads/{id}/chunks/{n}` → `POST uploads/{id}/finish` | Resumable chunked upload, SHA-256 checked on finish; a different file for the same slot is refused (write-once).                                      |
| `POST sessions/{uuid}/close`                                                                | "I have sent all I have"; problems listed.                                                                                                            |
| `POST sessions/{uuid}/ai`                                                                   | Visual-check result: `passed` / `discrepancy` / `needs_review`, confidence, findings.                                                                 |
| `POST cameras/{id}/preview`                                                                 | A JPEG for the live view (only while someone watches).                                                                                                |
| `POST commands/{id}`                                                                        | Result of a camera test.                                                                                                                              |
| `GET references`, `GET references/{item}/image`                                             | Product master pictures for the visual check.                                                                                                         |

## Security

- **No camera port is exposed.** Cameras stay on the warehouse LAN (ideally a
  camera VLAN). The recording PC reaches them; nothing reaches the PC from
  outside. Do not port-forward RTSP/ONVIF/HTTP of cameras on the router, and
  turn off UPnP on the router.
- The PC talks only outgoing HTTPS to the ERP with its own key. Keys are stored
  in the ERP as SHA-256 hashes only, shown once at creation, can be rotated
  (Packing › Setup › Replace key) and a service can be switched off at once.
- Camera passwords and EZVIZ cloud secrets are encrypted in the database
  (Laravel `encrypted` cast with `APP_KEY`), hidden from pages and the audit
  trail, sent only to the PC that records that camera.
- Evidence is write-once: the bucket path is never overwritten, a second,
  different file for the same packing/kind/camera is refused, and every file
  has a SHA-256 checked on arrival and recorded in the evidence package.
- The packing event log is append-only (database triggers refuse UPDATE and
  DELETE) and hash-chained: each event's hash covers the previous hash, so any
  change shows up in the "verify" check on the evidence page.
- Overrides need the `packing.override` permission, a reason of at least 10
  characters, and are kept permanently (append-only table + audit log).
  Employees cannot delete or edit evidence; there is no delete action at all
  except the retention purge.
- Audio is off by default per camera (`-an`), and only recorded where it is
  switched on for that camera.
- Live preview is pull-based: a JPEG a second only while someone with
  permission has the camera open in the ERP.

## Retention

Packing › Setup › Retention: 30, 60, 90 (default) or 180 days. The scheduled
`packing:tidy` (every 15 minutes) closes abandoned packings, marks overdue
evidence as missing, deletes expired evidence files (the session, its log and
the checksums are kept, marked "purged"), and skips anything under an open
dispute — disputed evidence is kept until the dispute is resolved, then the
retention clock restarts.

## What is hardware-dependent

See [HARDWARE.md › Needs on-site testing before production](HARDWARE.md#needs-on-site-testing-before-production).
