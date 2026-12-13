# Operating camera-verified packing

## 1. Permissions

| Permission          | Who (default roles)                                | Allows                                                               |
| ------------------- | -------------------------------------------------- | -------------------------------------------------------------------- |
| `packing.view`      | Warehouse, Dispatch, E-commerce managers, Director | Search and open packing evidence                                     |
| `packing.dashboard` | same                                               | Dashboard and live station status                                    |
| `packing.export`    | same                                               | Download the evidence package (ZIP)                                  |
| `packing.dispute`   | Warehouse, Dispatch, E-commerce managers           | Mark a packing disputed (customer complaint) and resolve it          |
| `packing.review`    | Warehouse, Dispatch managers                       | Review a packing held for a person (visual-check flag, by-eye items) |
| `packing.override`  | Warehouse, Dispatch managers                       | Let a held parcel go, with a written reason (kept forever)           |
| `packing.configure` | Warehouse, Dispatch managers                       | Recording services, tables, cameras, retention, product weights      |

Packers need only their usual packing permission.

## 2. One-time setup (Packing › Setup)

1. **Recording service** › Add. Copy the key shown (it is shown once) to the
   recording PC (`agent_key_file`). Replace key: same page; the old key stops at once.
2. Install the service on the PC (`packing-agent/README.md`, `deploy/`), run
   `python -m packing_agent --check --probe`.
3. **Packing table** › Add: code (e.g. `PM-T1`), store, recording service,
   pre-roll (5 s) and post-roll (3 s). Leave **Evidence required off** while testing.
4. **Camera** › Add for the table: role (overview / label), protocol, IP,
   port, stream path, user, verification code; audio off. Press **Test**; open
   the live view. Optionally draw the parcel area (used by the visual check).
5. Optional: product weights (grams per unit) if the table checks weight.
6. Do the on-site tests in [HARDWARE.md](HARDWARE.md#needs-on-site-testing-before-production).
7. Switch **Evidence required** on. From then on, parcels from that store
   cannot be handed over or dispatched until their packing is verified (or
   overridden). Optionally switch on "Block packing when a camera is down".

## 3. Packing (packer)

1. Floor › Pack, choose the table once (remembered on that computer).
2. Scan the order's label/AWB → the order opens with product pictures and
   quantities, the camera light shows recording.
3. Scan each product. Wrong product or one too many: red screen + alarm, not
   counted. Products without a barcode: "checked by eye" button (flagged for review).
4. When everything is in, tape the parcel and **scan the shipping label** to
   seal. Weight is asked for if the table checks it.
5. Escape puts a packing aside (recorded as abandoned).

The packer never touches the camera.

## 4. Supervisor

- **Dashboard**: parcels packed, verified, accuracy, average packing time,
  wrong scans, visual-check flags, missing evidence, complaints, overrides,
  per-packer table, live tables/cameras/recording PCs.
- **Evidence** search: by order, AWB, packer, date, store, marketplace,
  verdict, disputed.
- A packing page shows the verdict and why, expected vs scanned, video(s),
  photos, every step with time and who, file checksums. Actions:
    - **Verify files** — recomputes every file's SHA-256 and the event-chain hashes.
    - **Download evidence package** — ZIP with the videos, photos,
      `manifest.json`, `summary.html` and `SHA256SUMS.txt`. Hand this to a
      marketplace for a claim.
    - **Review** (held by the visual check or by-eye items) — note required.
    - **Let it go (override)** — only when blocked; reason ≥ 10 characters;
      recorded permanently with your name.
    - **Dispute** / **Resolve** — a complaint keeps the evidence beyond
      retention until resolved.

## 5. Verdicts

| Verdict      | Meaning                                                                              | Dispatch            |
| ------------ | ------------------------------------------------------------------------------------ | ------------------- |
| Verified     | Every product scanned, label matched, evidence complete, nothing flagged             | Allowed             |
| Pending      | Evidence or visual check still coming                                                | Held                |
| Needs review | Wrong/excess scan attempts, by-eye items, weight off, visual check unsure or flagged | Held until reviewed |
| Failed       | Evidence missing/incomplete on an evidence-required table                            | Held                |
| Overridden   | A supervisor let it go with a reason                                                 | Allowed             |

## 6. When something goes wrong

| Symptom                  | What happens / what to do                                                                                                                                                                                                    |
| ------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Internet down            | Packing continues only if the ERP is reachable (it is a web app). The PC keeps recording and sends the backlog when the line returns.                                                                                        |
| Recording PC off         | Cameras show offline on the dashboard; if "Block packing when a camera is down" is on, packing at that table stops. Evidence for packings during the outage is missing → parcels held → override with reason if appropriate. |
| Camera drops mid-packing | Clip has a gap → evidence incomplete → held.                                                                                                                                                                                 |
| Evidence never arrives   | After 24 h (`PACKING_EVIDENCE_DEADLINE_HOURS`) it is marked missing; held.                                                                                                                                                   |
| Clock warning            | Fix NTP on the recording PC.                                                                                                                                                                                                 |

## 7. Retention

Packing › Setup › Retention (30/60/90/180 days). Files are deleted after that
by the scheduler; the record of the packing, its step log and checksums stay.
Disputed packings are kept until the dispute is resolved.
