import json

from packing_agent.vision.dataset import add_frame, convert_label_studio, export_label_studio


def test_collect_export_and_convert(tmp_path):
    ds = tmp_path / "dataset"
    for i in range(3):
        add_frame(ds, f"s_{i}.jpg", b"\xff\xd8fake", {"session": "s", "item_id": 1, "code": "CL100", "name": "Cleanse", "at_ms": i})
    summary = export_label_studio(ds, tmp_path / "ls")
    assert summary["tasks"] == 3 and summary["labels"] == ["CL100", "hand"]
    tasks = json.loads((tmp_path / "ls" / "tasks.json").read_text())

    # what Label Studio exports after someone drew boxes
    for t in tasks:
        t["annotations"] = [{"result": [{"type": "rectanglelabels", "value": {
            "x": 10, "y": 20, "width": 30, "height": 40, "rectanglelabels": ["CL100"]}}]}]
    export = tmp_path / "export.json"
    export.write_text(json.dumps(tasks))
    result = convert_label_studio(export, tmp_path / "yolo", images_root=ds)
    assert result["train"] + result["val"] == 3 and result["missing_images"] == 0
    label = next((tmp_path / "yolo" / "labels").rglob("*.txt")).read_text().split()
    assert label == ["0", "0.250000", "0.400000", "0.300000", "0.400000"]
    assert "CL100" in (tmp_path / "yolo" / "data.yaml").read_text()
