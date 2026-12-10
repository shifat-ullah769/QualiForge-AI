"""Test fixtures.

The service tests must not depend on the real training data, so they build a
small LightGBM bundle on *synthetic* rows with the production feature schema.
This fixture model is only for exercising the API mechanics; its predictions
mean nothing and it is never shipped.
"""

from __future__ import annotations

import os
import sys
from pathlib import Path

import lightgbm as lgb
import numpy as np
import pandas as pd
import pytest

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))

from qualiforge_ml.bundle import ModelBundle  # noqa: E402
from qualiforge_ml.schema import MODEL_FEATURES, NUMERIC_FEATURES, PRODUCT_TYPES, to_model_frame  # noqa: E402

TOKEN = "test-token-123456"


def synthetic_frame(n=600, seed=0):
    rng = np.random.default_rng(seed)
    df = pd.DataFrame({
        "product_type": rng.choice(PRODUCT_TYPES, n),
        "air_temperature_k": rng.normal(300, 2, n),
        "process_temperature_k": rng.normal(310, 1.5, n),
        "rotational_speed_rpm": rng.normal(1540, 180, n),
        "torque_nm": rng.normal(40, 10, n),
        "tool_wear_min": rng.uniform(0, 250, n),
    })
    y = ((df.torque_nm > 55) | (df.tool_wear_min > 220)).astype(int).to_numpy()
    return df, y


@pytest.fixture(scope="session")
def model_dir(tmp_path_factory):
    df, y = synthetic_frame()
    X = to_model_frame(df)
    est = lgb.LGBMClassifier(n_estimators=30, num_leaves=7, random_state=0, verbose=-1).fit(X, y)
    meta = {
        "model_name": "test-fixture", "model_version": "0.0.0-test", "algorithm": "lightgbm",
        "created_at": "2026-01-01T00:00:00+00:00", "task": "binary_classification",
        "target": {"name": "machine_failure"}, "features": MODEL_FEATURES,
        "raw_input_features": ["product_type", *NUMERIC_FEATURES], "product_types": PRODUCT_TYPES,
        "decision_threshold": 0.5, "threshold_rule": "fixture", "risk_level_bands_pct": {},
        "training_feature_ranges": {c: [float(df[c].min()), float(df[c].max())] for c in NUMERIC_FEATURES},
        "explanations": "lightgbm_treeshap_log_odds", "test_metrics": {}, "global_feature_importance": {},
        "limitations": [], "data_source": {"type": "synthetic_fixture"},
    }
    d = tmp_path_factory.mktemp("model")
    ModelBundle(estimator=est, metadata=meta).save(d)
    return d


@pytest.fixture()
def client(model_dir, monkeypatch):
    monkeypatch.setenv("MODEL_DIR", str(model_dir))
    monkeypatch.setenv("AI_SERVICE_TOKEN", TOKEN)
    from fastapi.testclient import TestClient

    from app.main import app

    with TestClient(app) as c:
        yield c


def good_record(**over):
    rec = {"record_ref": "r1", "product_type": "M", "air_temperature_k": 300.1, "process_temperature_k": 310.2,
           "rotational_speed_rpm": 1500, "torque_nm": 42.0, "tool_wear_min": 100}
    rec.update(over)
    return rec


os.environ.setdefault("AI_DISABLE_DOCS", "1")
