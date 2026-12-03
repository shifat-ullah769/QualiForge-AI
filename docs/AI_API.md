# B. AI Inference API (service version 1.0.0)

A private service-to-service API (FastAPI, `ai-service/app/main.py`). Laravel is the only client. In Docker it listens on `ai-service:8000` (compose) or `127.0.0.1:8000` (all-in-one), and it is **never** published publicly.

## Authentication
Every `/api/v1/*` call must send `X-Service-Token: <AI_SERVICE_TOKEN>`. The token is compared in constant time.
- Missing or wrong token → `401 {"detail":{"code":"unauthorized"}}`
- Token not configured on the service → `503 {"detail":{"code":"service_not_configured"}}` (fails closed)

The service never receives user identities, company IDs, roles, passwords or session data. Laravel does all authorisation.

## `GET /health` (no auth)
`200 {"status":"ok","model_loaded":true,"model_version":"1.0.0"}`, or `503 {"status":"unavailable","model_loaded":false}`.

## `GET /api/v1/model-info`
Returns the model card: `model_name, model_version, algorithm, created_at, target, features, raw_input_features, product_types, decision_threshold, threshold_rule, risk_level_bands_pct, training_feature_ranges, explanations, test_metrics, global_feature_importance, limitations, artifact_sha256, data_source`.

## `POST /api/v1/predict`
Request (unknown fields are rejected at every level; 1–5,000 records):
```json
{
  "request_id": "2b9f3c1e-…-0",
  "records": [
    {"record_ref": "4730", "product_type": "L", "air_temperature_k": 301.1,
     "process_temperature_k": 310.2, "rotational_speed_rpm": 1350,
     "torque_nm": 62.4, "tool_wear_min": 212}
  ],
  "options": {"explain": true, "top_k_contributions": 3}
}
```
Field rules: `product_type` ∈ {L, M, H}. Valid physical ranges: air 250–400 K, process 250–450 K, speed 0–10,000 rpm, torque 0–200 Nm, tool wear 0–1,000 min.

Response `200`:
```json
{
  "request_id": "2b9f3c1e-…-0",
  "prediction_id": "6c0d…",
  "model_name": "qualiforge-failure-risk",
  "model_version": "1.0.0",
  "decision_threshold": 0.510028,
  "predicted_at": "2026-12-03T17:42:20+00:00",
  "processing_time_ms": 41.7,
  "record_count": 1,
  "predictions": [{
    "index": 0, "record_ref": "4730",
    "failure_probability": 0.9968,
    "predicted_label": "failure",
    "risk_band": "high",
    "top_contributions": [
      {"feature": "strain_nm_min", "contribution": 3.1},
      {"feature": "rotational_speed_rpm", "contribution": 1.9},
      {"feature": "temp_diff_k", "contribution": 1.2}
    ]
  }],
  "contribution_units": "log_odds_shap",
  "warnings": []
}
```
- `risk_band`: `high` if p ≥ threshold, `elevated` if p ≥ threshold/2, otherwise `low`.
- `top_contributions` are exact TreeSHAP values in log-odds units. A positive value raises the risk.
- `warnings` lists records whose inputs fall outside the training ranges (extrapolation).

## Errors
| HTTP | `detail.code` | Meaning |
|---|---|---|
| 401 | `unauthorized` | Bad or missing token |
| 422 | `invalid_records` | One or more records failed validation. `errors[]` (first 50) gives `index`, `record_ref` and messages. The whole batch is rejected. |
| 422 | (FastAPI) | Schema violation: a missing field, an unknown field, or the wrong type |
| 503 | `model_unavailable` | The model failed to load (bad checksum, schema mismatch or missing file) |
| 500 | `internal_error` | Unexpected error. No stack trace is returned; details go to the service log only. |

Interactive docs (`/docs`) are disabled by default. Set `AI_DISABLE_DOCS=0` to enable them locally.

## Environment
| Variable | Default | Purpose |
|---|---|---|
| `AI_SERVICE_TOKEN` | — (required) | Shared secret |
| `MODEL_DIR` | `models/1.0.0` | Model artifact folder |
| `AI_MAX_RECORDS_PER_REQUEST` | 5000 | Batch limit |
| `AI_DISABLE_DOCS` | 1 | Hide the OpenAPI UI |
| `LOG_LEVEL` | INFO | Logging. Feature values are never logged; only request id, count and timing are. |
