"""Feature contract shared by training and inference.

The model predicts the probability that a production record ends in a
process/machine failure, from process measurements only. The contract is
deliberately explicit: inference refuses inputs that do not match it rather
than guessing.
"""

from __future__ import annotations

import math

import numpy as np
import pandas as pd

TARGET = "machine_failure"

# Canonical feature names used everywhere inside QualiForge-AI.
CATEGORICAL_FEATURES = ["product_type"]
NUMERIC_FEATURES = [
    "air_temperature_k",
    "process_temperature_k",
    "rotational_speed_rpm",
    "torque_nm",
    "tool_wear_min",
]
RAW_FEATURES = CATEGORICAL_FEATURES + NUMERIC_FEATURES

# Physically derived features (no fitted parameters, so no leakage risk).
ENGINEERED_FEATURES = ["temp_diff_k", "power_w", "strain_nm_min"]
MODEL_FEATURES = RAW_FEATURES + ENGINEERED_FEATURES

PRODUCT_TYPES = ["L", "M", "H"]

# Columns that must never reach the model: identifiers and the failure-mode
# flags that define the target (TWF/HDF/PWF/OSF/RNF -> leakage).
EXCLUDED_COLUMNS = [
    "udi", "product_id", "twf", "hdf", "pwf", "osf", "rnf",
]

# Accepted header spellings (lower-cased, stripped) -> canonical name.
HEADER_ALIASES: dict[str, str] = {
    "type": "product_type",
    "product_type": "product_type",
    "product type": "product_type",
    "quality_variant": "product_type",
    "air temperature [k]": "air_temperature_k",
    "air_temperature_k": "air_temperature_k",
    "air_temperature": "air_temperature_k",
    "process temperature [k]": "process_temperature_k",
    "process_temperature_k": "process_temperature_k",
    "process_temperature": "process_temperature_k",
    "rotational speed [rpm]": "rotational_speed_rpm",
    "rotational_speed_rpm": "rotational_speed_rpm",
    "rotational_speed": "rotational_speed_rpm",
    "torque [nm]": "torque_nm",
    "torque_nm": "torque_nm",
    "torque": "torque_nm",
    "tool wear [min]": "tool_wear_min",
    "tool_wear_min": "tool_wear_min",
    "tool_wear": "tool_wear_min",
    "machine failure": TARGET,
    "machine_failure": TARGET,
    "udi": "udi",
    "product id": "product_id",
    "product_id": "product_id",
    "twf": "twf", "hdf": "hdf", "pwf": "pwf", "osf": "osf", "rnf": "rnf",
}

# Plausible physical ranges. Values outside are rejected as invalid input
# (they are almost always unit or data-entry errors). The training data's
# observed ranges are stored separately in the model metadata and produce
# warnings (extrapolation), not errors.
VALID_RANGES: dict[str, tuple[float, float]] = {
    "air_temperature_k": (250.0, 400.0),
    "process_temperature_k": (250.0, 450.0),
    "rotational_speed_rpm": (0.0, 10000.0),
    "torque_nm": (0.0, 200.0),
    "tool_wear_min": (0.0, 1000.0),
}


def canonicalize_columns(df: pd.DataFrame) -> pd.DataFrame:
    mapping = {}
    for col in df.columns:
        key = str(col).strip().lower()
        if key in HEADER_ALIASES:
            mapping[col] = HEADER_ALIASES[key]
    return df.rename(columns=mapping)


def add_engineered_features(df: pd.DataFrame) -> pd.DataFrame:
    out = df.copy()
    out["temp_diff_k"] = out["process_temperature_k"] - out["air_temperature_k"]
    out["power_w"] = out["torque_nm"] * out["rotational_speed_rpm"] * 2.0 * math.pi / 60.0
    out["strain_nm_min"] = out["torque_nm"] * out["tool_wear_min"]
    return out


def to_model_frame(df: pd.DataFrame) -> pd.DataFrame:
    """Raw canonical columns -> exact model input frame (column order fixed)."""
    out = df[RAW_FEATURES].copy()
    out["product_type"] = pd.Categorical(
        out["product_type"].astype(str).str.strip().str.upper(), categories=PRODUCT_TYPES
    )
    for col in NUMERIC_FEATURES:
        out[col] = pd.to_numeric(out[col], errors="raise").astype(float)
    out = add_engineered_features(out)
    return out[MODEL_FEATURES]


def validate_record(record: dict) -> list[str]:
    """Return a list of validation error messages for one canonical record."""
    errors: list[str] = []
    ptype = str(record.get("product_type", "")).strip().upper()
    if ptype not in PRODUCT_TYPES:
        errors.append(f"product_type must be one of {PRODUCT_TYPES}")
    for col in NUMERIC_FEATURES:
        value = record.get(col)
        try:
            number = float(value)
        except (TypeError, ValueError):
            errors.append(f"{col} must be numeric")
            continue
        if not np.isfinite(number):
            errors.append(f"{col} must be finite")
            continue
        low, high = VALID_RANGES[col]
        if not low <= number <= high:
            errors.append(f"{col}={number} outside valid range [{low}, {high}]")
    return errors
