"""Training pictures: collected automatically, labelled by people, turned into a YOLO dataset.

1. With `vision.collect_dataset: true`, every product scan saves a frame from
   the overview camera, tagged with the product scanned (frames.jsonl).
2. `python -m packing_agent dataset-export <dir>` writes Label Studio tasks
   (with the scanned product as a hint) and a labelling setup.
3. People draw boxes in Label Studio (one label per product code, plus
   `hand`), then export "JSON".
4. `python -m packing_agent dataset-convert export.json <dir>` makes the YOLO
   dataset (images/labels train/val + data.yaml), and `train` trains it.
"""

from __future__ import annotations

import hashlib
import json
import shutil
from pathlib import Path
from typing import Any
from urllib.parse import parse_qs, unquote, urlsplit


def add_frame(dataset_dir: Path, name: str, jpeg: bytes, meta: dict[str, Any]) -> Path:
    images = dataset_dir / "images"
    images.mkdir(parents=True, exist_ok=True)
    path = images / name
    path.write_bytes(jpeg)
    with open(dataset_dir / "frames.jsonl", "a", encoding="utf-8") as f:
        f.write(json.dumps({"image": f"images/{name}", **meta}) + "\n")
    return path


def _frames(dataset_dir: Path) -> list[dict[str, Any]]:
    index = dataset_dir / "frames.jsonl"
    if not index.is_file():
        return []
    return [json.loads(line) for line in index.read_text(encoding="utf-8").splitlines() if line.strip()]


def export_label_studio(dataset_dir: Path, out: Path) -> dict[str, Any]:
    rows = _frames(dataset_dir)
    out.mkdir(parents=True, exist_ok=True)
    labels = sorted({str(r["code"]) for r in rows if r.get("code")}) + ["hand"]
    tasks = [{
        "data": {"image": f"/data/local-files/?d={r['image']}", "hint": f"{r.get('code')} — {r.get('name')}"},
        "meta": {k: r.get(k) for k in ("session", "item_id", "code", "at_ms")},
    } for r in rows]
    (out / "tasks.json").write_text(json.dumps(tasks, indent=1), encoding="utf-8")
    config = "<View>\n  <Header value=\"Scanned: $hint\"/>\n  <Image name=\"image\" value=\"$image\" zoom=\"true\"/>\n" \
             "  <RectangleLabels name=\"label\" toName=\"image\">\n" + \
             "".join(f"    <Label value=\"{lbl}\"/>\n" for lbl in labels) + "  </RectangleLabels>\n</View>\n"
    (out / "labeling-config.xml").write_text(config, encoding="utf-8")
    return {"tasks": len(tasks), "labels": labels, "images_root": str(dataset_dir),
            "note": "Serve images_root to Label Studio as local files (LOCAL_FILES_DOCUMENT_ROOT)."}


def _image_path(task: dict[str, Any], root: Path) -> Path:
    ref = str(task.get("data", {}).get("image", ""))
    if "?d=" in ref:
        ref = parse_qs(urlsplit(ref).query).get("d", [""])[0]
    return root / unquote(ref).lstrip("/")


def convert_label_studio(export_json: Path, out: Path, images_root: Path | None = None, val_share: float = 0.1) -> dict[str, Any]:
    tasks = json.loads(export_json.read_text(encoding="utf-8"))
    root = images_root or export_json.parent
    boxes: list[tuple[Path, list[tuple[str, float, float, float, float]]]] = []
    names: set[str] = set()
    for task in tasks:
        anns = [a for a in task.get("annotations", []) if not a.get("was_cancelled")]
        if not anns:
            continue
        rows = []
        for r in anns[-1].get("result", []):
            v = r.get("value", {})
            if r.get("type") != "rectanglelabels" or not v.get("rectanglelabels"):
                continue
            label = str(v["rectanglelabels"][0])
            names.add(label)
            w, h = float(v["width"]) / 100, float(v["height"]) / 100
            rows.append((label, float(v["x"]) / 100 + w / 2, float(v["y"]) / 100 + h / 2, w, h))
        boxes.append((_image_path(task, root), rows))

    classes = sorted(names)
    index = {n: i for i, n in enumerate(classes)}
    counts = {"train": 0, "val": 0, "missing_images": 0}
    for img, rows in boxes:
        if not img.is_file():
            counts["missing_images"] += 1
            continue
        bucket = int(hashlib.sha1(img.name.encode()).hexdigest(), 16) % 1000
        split = "val" if bucket < val_share * 1000 else "train"
        (out / "images" / split).mkdir(parents=True, exist_ok=True)
        (out / "labels" / split).mkdir(parents=True, exist_ok=True)
        shutil.copy2(img, out / "images" / split / img.name)
        lines = [f"{index[lbl]} {cx:.6f} {cy:.6f} {w:.6f} {h:.6f}" for lbl, cx, cy, w, h in rows]
        (out / "labels" / split / (img.stem + ".txt")).write_text("\n".join(lines) + ("\n" if lines else ""), encoding="utf-8")
        counts[split] += 1
    yaml = f"path: {out.resolve().as_posix()}\ntrain: images/train\nval: images/val\nnames:\n" + \
           "".join(f"  {i}: {json.dumps(n)}\n" for i, n in enumerate(classes))
    (out / "data.yaml").write_text(yaml, encoding="utf-8")
    return {**counts, "classes": classes, "data_yaml": str(out / "data.yaml")}
