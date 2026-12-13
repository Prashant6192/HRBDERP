"""Training the product detector on the labelled dataset (needs `ultralytics`, ideally a GPU)."""

from __future__ import annotations


def train(data_yaml: str, base: str = "yolov8n.pt", epochs: int = 80, imgsz: int = 640) -> str:
    from ultralytics import YOLO  # type: ignore

    model = YOLO(base)
    model.train(data=data_yaml, epochs=epochs, imgsz=imgsz, patience=20, project="runs", name="packing")
    metrics = model.val()
    best = str(getattr(model.trainer, "best", ""))
    return (f"best weights: {best}\nmAP50-95: {getattr(metrics.box, 'map', 0):.3f}\n"
            "Set vision.model_path to the best weights on the recording PC, then test on real packings "
            "before switching the visual check on for a table.")
