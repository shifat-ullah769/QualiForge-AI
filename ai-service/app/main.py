"""QualiForge-AI inference service.

Private, service-to-service API. Laravel is the only intended client; it is
responsible for authentication of end users, authorization and company
isolation. This service only validates feature payloads and runs the model.
"""

from __future__ import annotations

import hmac
import logging
import os
import time
import uuid
from contextlib import asynccontextmanager
from datetime import datetime, timezone
from pathlib import Path
from typing import Literal

import numpy as np
from fastapi import Depends, FastAPI, Header, HTTPException, Request
from fastapi.responses import JSONResponse
from pydantic import BaseModel, ConfigDict, Field

from qualiforge_ml.bundle import ModelBundle
from qualiforge_ml.schema import MODEL_FEATURES, NUMERIC_FEATURES, validate_record

API_VERSION = "v1"
MAX_RECORDS = int(os.getenv("AI_MAX_RECORDS_PER_REQUEST", "5000"))

_LEVEL = os.getenv("LOG_LEVEL", "INFO").strip().upper()
logging.basicConfig(level=_LEVEL if _LEVEL in logging.getLevelNamesMapping() else "INFO", format="%(asctime)s %(levelname)s %(name)s %(message)s")
log = logging.getLogger("qualiforge.ai")

STATE: dict = {"bundle": None, "load_error": None}


def model_dir() -> Path:
    return Path(os.getenv("MODEL_DIR", Path(__file__).resolve().parents[1] / "models" / "1.0.0"))


def load_model() -> None:
    try:
        STATE["bundle"] = ModelBundle.load(model_dir())
        STATE["load_error"] = None
        md = STATE["bundle"].metadata
        log.info("model loaded name=%s version=%s sha256=%s", md["model_name"], md["model_version"], STATE["bundle"].sha256)
    except Exception as exc:  # pragma: no cover - exercised via tests with bad dir
        STATE["bundle"] = None
        STATE["load_error"] = type(exc).__name__
        log.error("model load failed: %s", exc)


@asynccontextmanager
async def lifespan(_app: FastAPI):
    load_model()
    yield


app = FastAPI(
    title="QualiForge-AI Inference Service",
    version="1.0.0",
    lifespan=lifespan,
    docs_url=None if os.getenv("AI_DISABLE_DOCS", "1") == "1" else "/docs",
    redoc_url=None,
    openapi_url=None if os.getenv("AI_DISABLE_DOCS", "1") == "1" else "/openapi.json",
)


# ------------------------------------------------------------------ schemas
class Record(BaseModel):
    model_config = ConfigDict(extra="forbid")

    record_ref: str | None = Field(default=None, max_length=100)
    product_type: str = Field(max_length=5)
    air_temperature_k: float
    process_temperature_k: float
    rotational_speed_rpm: float
    torque_nm: float
    tool_wear_min: float


class PredictOptions(BaseModel):
    model_config = ConfigDict(extra="forbid")

    explain: bool = True
    top_k_contributions: int = Field(default=3, ge=1, le=len(MODEL_FEATURES))


class PredictRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")

    request_id: str = Field(min_length=8, max_length=64)
    records: list[Record] = Field(min_length=1, max_length=MAX_RECORDS)
    options: PredictOptions = PredictOptions()


class Contribution(BaseModel):
    feature: str
    contribution: float


class RecordPrediction(BaseModel):
    index: int
    record_ref: str | None
    failure_probability: float
    predicted_label: Literal["failure", "no_failure"]
    risk_band: Literal["low", "elevated", "high"]
    top_contributions: list[Contribution] | None = None


class PredictResponse(BaseModel):
    request_id: str
    prediction_id: str
    model_name: str
    model_version: str
    decision_threshold: float
    predicted_at: str
    processing_time_ms: float
    record_count: int
    predictions: list[RecordPrediction]
    contribution_units: str | None
    warnings: list[str]


# ------------------------------------------------------------------ helpers
def require_token(x_service_token: str | None = Header(default=None)) -> None:
    expected = os.getenv("AI_SERVICE_TOKEN", "")
    if not expected:
        raise HTTPException(status_code=503, detail={"code": "service_not_configured", "message": "Service token not configured"})
    if not x_service_token or not hmac.compare_digest(x_service_token, expected):
        raise HTTPException(status_code=401, detail={"code": "unauthorized", "message": "Invalid service token"})


def require_model() -> ModelBundle:
    bundle = STATE["bundle"]
    if bundle is None:
        raise HTTPException(status_code=503, detail={"code": "model_unavailable", "message": "Model is not loaded"})
    return bundle


def risk_band(p: float, threshold: float) -> str:
    if p >= threshold:
        return "high"
    if p >= threshold / 2:
        return "elevated"
    return "low"


@app.exception_handler(Exception)
async def unhandled(_request: Request, exc: Exception):  # never leak stack traces
    log.exception("unhandled error: %s", type(exc).__name__)
    return JSONResponse(status_code=500, content={"detail": {"code": "internal_error", "message": "Inference failed"}})


# ---------------------------------------------------------------- endpoints
@app.get("/health")
def health():
    bundle = STATE["bundle"]
    if bundle is None:
        return JSONResponse(status_code=503, content={"status": "unavailable", "model_loaded": False})
    return {"status": "ok", "model_loaded": True, "model_version": bundle.metadata["model_version"]}


@app.get(f"/api/{API_VERSION}/model-info", dependencies=[Depends(require_token)])
def model_info():
    md = require_model().metadata
    keys = [
        "model_name", "model_version", "algorithm", "created_at", "task", "target", "features",
        "raw_input_features", "product_types", "decision_threshold", "threshold_rule",
        "risk_level_bands_pct", "training_feature_ranges", "explanations", "test_metrics",
        "global_feature_importance", "limitations", "artifact_sha256",
    ]
    out = {k: md.get(k) for k in keys}
    out["data_source"] = {k: md["data_source"].get(k) for k in ("type", "repo", "file", "revision", "sha256", "origin_dataset")}
    return out


@app.post(f"/api/{API_VERSION}/predict", response_model=PredictResponse, dependencies=[Depends(require_token)])
def predict(body: PredictRequest):
    bundle = require_model()
    started = time.perf_counter()

    records = [r.model_dump() for r in body.records]
    errors = []
    for i, rec in enumerate(records):
        problems = validate_record(rec)
        if problems:
            errors.append({"index": i, "record_ref": rec.get("record_ref"), "errors": problems})
    if errors:
        raise HTTPException(
            status_code=422,
            detail={"code": "invalid_records", "message": f"{len(errors)} record(s) failed validation",
                    "invalid_count": len(errors), "errors": errors[:50]},
        )

    frame = bundle.frame_from_records(records)
    proba = bundle.predict_proba(frame)
    threshold = bundle.threshold

    contribs = bundle.explain(frame) if body.options.explain else None

    warnings: list[str] = []
    ranges = bundle.metadata.get("training_feature_ranges", {})
    for col in NUMERIC_FEATURES:
        if col in ranges:
            low, high = ranges[col]
            n_out = int(((frame[col] < low) | (frame[col] > high)).sum())
            if n_out:
                warnings.append(f"{n_out} record(s) have {col} outside the training range [{low}, {high}]; predictions are extrapolated")

    preds = []
    for i, p in enumerate(proba):
        top = None
        if contribs is not None:
            order = np.argsort(-np.abs(contribs[i]))[: body.options.top_k_contributions]
            top = [Contribution(feature=MODEL_FEATURES[j], contribution=round(float(contribs[i][j]), 5)) for j in order]
        p = float(p)
        preds.append(RecordPrediction(
            index=i,
            record_ref=records[i].get("record_ref"),
            failure_probability=round(p, 6),
            predicted_label="failure" if p >= threshold else "no_failure",
            risk_band=risk_band(p, threshold),
            top_contributions=top,
        ))

    elapsed = (time.perf_counter() - started) * 1000
    log.info("predict request_id=%s records=%d ms=%.1f", body.request_id, len(records), elapsed)
    return PredictResponse(
        request_id=body.request_id,
        prediction_id=str(uuid.uuid4()),
        model_name=bundle.metadata["model_name"],
        model_version=bundle.metadata["model_version"],
        decision_threshold=threshold,
        predicted_at=datetime.now(timezone.utc).isoformat(timespec="seconds"),
        processing_time_ms=round(elapsed, 2),
        record_count=len(records),
        predictions=preds,
        contribution_units="log_odds_shap" if contribs is not None else None,
        warnings=warnings,
    )
