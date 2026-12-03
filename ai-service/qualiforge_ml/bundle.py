"""Model bundle: a fitted estimator plus everything needed to use it safely."""

from __future__ import annotations

import hashlib
import json
from dataclasses import dataclass, field
from pathlib import Path

import joblib
import numpy as np
import pandas as pd

from .schema import MODEL_FEATURES, to_model_frame

MODEL_FILE = "model.joblib"
METADATA_FILE = "metadata.json"


@dataclass
class ModelBundle:
    estimator: object
    metadata: dict
    path: Path | None = None
    sha256: str | None = field(default=None)

    # ---------------------------------------------------------------- io
    def save(self, directory: Path) -> None:
        directory.mkdir(parents=True, exist_ok=True)
        joblib.dump(self.estimator, directory / MODEL_FILE)
        self.metadata["artifact_sha256"] = _sha256(directory / MODEL_FILE)
        (directory / METADATA_FILE).write_text(json.dumps(self.metadata, indent=2))

    @classmethod
    def load(cls, directory: Path) -> "ModelBundle":
        directory = Path(directory)
        metadata = json.loads((directory / METADATA_FILE).read_text())
        model_path = directory / MODEL_FILE
        digest = _sha256(model_path)
        expected = metadata.get("artifact_sha256")
        if expected and expected != digest:
            raise RuntimeError(
                f"Model artifact checksum mismatch (expected {expected}, got {digest})"
            )
        if metadata.get("features") != MODEL_FEATURES:
            raise RuntimeError("Model feature schema does not match this service version")
        estimator = joblib.load(model_path)
        return cls(estimator=estimator, metadata=metadata, path=directory, sha256=digest)

    # ----------------------------------------------------------- predict
    @property
    def threshold(self) -> float:
        return float(self.metadata["decision_threshold"])

    def predict_proba(self, frame: pd.DataFrame) -> np.ndarray:
        return self.estimator.predict_proba(frame)[:, 1]

    def explain(self, frame: pd.DataFrame) -> np.ndarray | None:
        """Per-row feature contributions (log-odds space) if the model supports it.

        LightGBM provides exact TreeSHAP contributions via pred_contrib.
        Returns array shape (n_rows, n_features) or None.
        """
        booster = getattr(self.estimator, "booster_", None)
        if booster is None:
            return None
        contrib = self.estimator.predict(frame, pred_contrib=True)
        return np.asarray(contrib)[:, : len(MODEL_FEATURES)]

    def frame_from_records(self, records: list[dict]) -> pd.DataFrame:
        return to_model_frame(pd.DataFrame.from_records(records))


def _sha256(path: Path) -> str:
    h = hashlib.sha256()
    with open(path, "rb") as fh:
        for chunk in iter(lambda: fh.read(1 << 16), b""):
            h.update(chunk)
    return h.hexdigest()
