import json

import pandas as pd
import pytest

from conftest import TOKEN, good_record
from qualiforge_ml.bundle import METADATA_FILE, ModelBundle
from qualiforge_ml.schema import canonicalize_columns, to_model_frame, validate_record

H = {"X-Service-Token": TOKEN}


def body(records, **kw):
    return {"request_id": "req-12345678", "records": records, **kw}


def test_health_ok(client):
    r = client.get("/health")
    assert r.status_code == 200 and r.json()["model_loaded"] is True


def test_model_info_requires_token(client):
    assert client.get("/api/v1/model-info").status_code == 401
    assert client.get("/api/v1/model-info", headers={"X-Service-Token": "wrong"}).status_code == 401
    r = client.get("/api/v1/model-info", headers=H)
    assert r.status_code == 200
    assert r.json()["model_version"] == "0.0.0-test"


def test_predict_success_schema(client):
    r = client.post("/api/v1/predict", headers=H, json=body([good_record(), good_record(record_ref="r2", torque_nm=70)]))
    assert r.status_code == 200, r.text
    data = r.json()
    assert data["record_count"] == 2
    assert data["model_name"] == "test-fixture"
    for p in data["predictions"]:
        assert 0.0 <= p["failure_probability"] <= 1.0
        assert p["predicted_label"] in ("failure", "no_failure")
        assert len(p["top_contributions"]) == 3
    assert data["contribution_units"] == "log_odds_shap"


def test_predict_is_deterministic(client):
    payload = body([good_record(torque_nm=t) for t in (20, 40, 60)])
    a = client.post("/api/v1/predict", headers=H, json=payload).json()
    b = client.post("/api/v1/predict", headers=H, json=payload).json()
    assert [p["failure_probability"] for p in a["predictions"]] == [p["failure_probability"] for p in b["predictions"]]


def test_predict_requires_token(client):
    assert client.post("/api/v1/predict", json=body([good_record()])).status_code == 401


def test_missing_feature_rejected(client):
    rec = good_record()
    del rec["torque_nm"]
    assert client.post("/api/v1/predict", headers=H, json=body([rec])).status_code == 422


def test_unexpected_feature_rejected(client):
    rec = good_record(machine_failure=1)
    assert client.post("/api/v1/predict", headers=H, json=body([rec])).status_code == 422


@pytest.mark.parametrize("over", [{"product_type": "X"}, {"torque_nm": -5}, {"air_temperature_k": 9999}, {"torque_nm": "abc"}])
def test_invalid_values_rejected(client, over):
    r = client.post("/api/v1/predict", headers=H, json=body([good_record(**over)]))
    assert r.status_code == 422


def test_out_of_training_range_warns(client):
    r = client.post("/api/v1/predict", headers=H, json=body([good_record(tool_wear_min=900)]))
    assert r.status_code == 200
    assert any("tool_wear_min" in w for w in r.json()["warnings"])


def test_empty_records_rejected(client):
    assert client.post("/api/v1/predict", headers=H, json=body([])).status_code == 422


def test_no_token_configured_fails_closed(client, monkeypatch):
    monkeypatch.setenv("AI_SERVICE_TOKEN", "")
    assert client.post("/api/v1/predict", headers=H, json=body([good_record()])).status_code == 503


def test_model_unavailable(client):
    from app import main

    saved = main.STATE["bundle"]
    main.STATE["bundle"] = None
    try:
        assert client.get("/health").status_code == 503
        r = client.post("/api/v1/predict", headers=H, json=body([good_record()]))
        assert r.status_code == 503 and r.json()["detail"]["code"] == "model_unavailable"
    finally:
        main.STATE["bundle"] = saved


def test_checksum_mismatch_refuses_to_load(model_dir, tmp_path):
    meta = json.loads((model_dir / METADATA_FILE).read_text())
    meta["artifact_sha256"] = "0" * 64
    (tmp_path / METADATA_FILE).write_text(json.dumps(meta))
    (tmp_path / "model.joblib").write_bytes((model_dir / "model.joblib").read_bytes())
    with pytest.raises(RuntimeError, match="checksum"):
        ModelBundle.load(tmp_path)


def test_header_aliases_and_engineered_features():
    df = pd.DataFrame([{"Type": "l", "Air temperature [K]": 300, "Process temperature [K]": 310,
                        "Rotational speed [rpm]": 1500, "Torque [Nm]": 40, "Tool wear [min]": 10, "TWF": 1}])
    frame = to_model_frame(canonicalize_columns(df))
    assert list(frame["product_type"].astype(str)) == ["L"]
    assert frame["temp_diff_k"].iloc[0] == pytest.approx(10)
    assert "twf" not in frame.columns  # leakage column never reaches the model
    assert frame["power_w"].iloc[0] == pytest.approx(40 * 1500 * 2 * 3.141592653589793 / 60)


def test_validate_record_messages():
    assert validate_record(good_record()) == []
    assert validate_record(good_record(product_type="Q"))
