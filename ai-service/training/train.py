"""Reproducible training + evaluation for the QualiForge-AI failure-risk model.

Usage:
    python training/train.py --data path/to/ai4i2020.csv          # local copy
    python training/train.py --hf-repo TinchoARS/AI4I-2020-Predictive-Maintenance

Outputs (default ./models/<version>/ and ./reports/):
    model.joblib, metadata.json, evaluation.json, EVALUATION.md, figures/*.png

Everything is seeded; preprocessing has no fitted state outside the sklearn
pipelines, which are fitted on the training split only.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import platform
import sys
from datetime import datetime, timezone
from pathlib import Path

import matplotlib

matplotlib.use("Agg")
import lightgbm as lgb  # noqa: E402
import matplotlib.pyplot as plt  # noqa: E402
import numpy as np  # noqa: E402
import pandas as pd  # noqa: E402
import sklearn  # noqa: E402
from sklearn.compose import ColumnTransformer  # noqa: E402
from sklearn.dummy import DummyClassifier  # noqa: E402
from sklearn.ensemble import HistGradientBoostingClassifier, RandomForestClassifier  # noqa: E402
from sklearn.linear_model import LogisticRegression  # noqa: E402
from sklearn.metrics import (  # noqa: E402
    accuracy_score,
    average_precision_score,
    brier_score_loss,
    confusion_matrix,
    f1_score,
    precision_recall_curve,
    precision_score,
    recall_score,
    roc_auc_score,
)
from sklearn.model_selection import StratifiedKFold, cross_val_score, train_test_split  # noqa: E402
from sklearn.pipeline import Pipeline  # noqa: E402
from sklearn.preprocessing import OneHotEncoder, StandardScaler  # noqa: E402

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))

from qualiforge_ml.bundle import ModelBundle  # noqa: E402
from qualiforge_ml.schema import (  # noqa: E402
    CATEGORICAL_FEATURES,
    EXCLUDED_COLUMNS,
    MODEL_FEATURES,
    NUMERIC_FEATURES,
    PRODUCT_TYPES,
    TARGET,
    canonicalize_columns,
    to_model_frame,
)

SEED = 42
MODEL_NAME = "qualiforge-failure-risk"
MODEL_VERSION = "1.0.0"
DEFAULT_HF_REPO = "TinchoARS/AI4I-2020-Predictive-Maintenance"
DEFAULT_HF_FILE = "ai4i2020.csv"
NUMERIC_MODEL_COLS = [c for c in MODEL_FEATURES if c not in CATEGORICAL_FEATURES]

# Business-rule defaults for dataset-level risk level (configurable in the
# service via env). Based on the share of records predicted to fail.
RISK_LEVEL_BANDS = {"low_below_pct": 2.0, "high_at_or_above_pct": 5.0}


# --------------------------------------------------------------------------- data
def load_data(args) -> tuple[pd.DataFrame, dict]:
    if args.data:
        path = Path(args.data)
        source = {"type": "local_file", "path": str(path.name)}
        if args.data_origin_hf:
            # Local copy of a Hugging Face file (verified by the operator).
            source = {"type": "huggingface", "repo": args.data_origin_hf, "file": DEFAULT_HF_FILE,
                      "revision": args.hf_revision, "retrieved_as": "verified local copy"}
    else:
        from huggingface_hub import hf_hub_download

        path = Path(
            hf_hub_download(args.hf_repo, DEFAULT_HF_FILE, repo_type="dataset", revision=args.hf_revision)
        )
        source = {"type": "huggingface", "repo": args.hf_repo, "file": DEFAULT_HF_FILE, "revision": args.hf_revision}
    raw_bytes = path.read_bytes()
    source["sha256"] = hashlib.sha256(raw_bytes).hexdigest()
    source["bytes"] = len(raw_bytes)
    source["origin_dataset"] = "AI4I 2020 Predictive Maintenance Dataset (Matzka, 2020; UCI ML Repository, CC BY 4.0)"
    df = pd.read_csv(path)
    return df, source


def audit(df_raw: pd.DataFrame, df: pd.DataFrame) -> dict:
    modes = ["twf", "hdf", "pwf", "osf", "rnf"]
    any_mode = df[modes].max(axis=1)
    numeric = df[NUMERIC_FEATURES]
    q1, q3 = numeric.quantile(0.25), numeric.quantile(0.75)
    iqr = q3 - q1
    outliers = ((numeric < q1 - 1.5 * iqr) | (numeric > q3 + 1.5 * iqr)).sum()
    return {
        "rows": int(len(df)),
        "columns": list(map(str, df_raw.columns)),
        "dtypes": {str(k): str(v) for k, v in df_raw.dtypes.items()},
        "missing_values": {str(k): int(v) for k, v in df_raw.isna().sum().items()},
        "duplicate_rows": int(df_raw.duplicated().sum()),
        "duplicate_feature_rows": int(df[MODEL_FEATURES[:6]].duplicated().sum()),
        "duplicate_udi": int(df["udi"].duplicated().sum()),
        "target_counts": {str(k): int(v) for k, v in df[TARGET].value_counts().items()},
        "target_rate_pct": round(100 * df[TARGET].mean(), 3),
        "product_type_counts": {str(k): int(v) for k, v in df["product_type"].value_counts().items()},
        "failure_mode_counts": {m.upper(): int(df[m].sum()) for m in modes},
        "failures_without_mode_flag": int(((df[TARGET] == 1) & (any_mode == 0)).sum()),
        "mode_flag_without_failure": int(((df[TARGET] == 0) & (any_mode == 1)).sum()),
        "iqr_outlier_counts": {k: int(v) for k, v in outliers.items()},
        "numeric_summary": numeric.describe().round(3).to_dict(),
        "excluded_columns": EXCLUDED_COLUMNS,
        "leakage_note": (
            "TWF/HDF/PWF/OSF/RNF are the failure-mode flags whose logical OR (almost exactly) "
            "defines 'Machine failure'; using them would leak the label. UDI and Product ID are "
            "identifiers. All are excluded from model inputs."
        ),
    }


# ------------------------------------------------------------------------- models
def sk_preprocessor(scale: bool) -> ColumnTransformer:
    num = StandardScaler() if scale else "passthrough"
    return ColumnTransformer(
        [
            ("cat", OneHotEncoder(categories=[PRODUCT_TYPES], handle_unknown="error"), CATEGORICAL_FEATURES),
            ("num", num, NUMERIC_MODEL_COLS),
        ]
    )


def candidates() -> dict:
    return {
        "dummy_prior": Pipeline([("pre", sk_preprocessor(False)), ("clf", DummyClassifier(strategy="prior"))]),
        "logistic_regression": Pipeline(
            [("pre", sk_preprocessor(True)), ("clf", LogisticRegression(max_iter=2000, C=1.0, random_state=SEED))]
        ),
        "random_forest": Pipeline(
            [
                ("pre", sk_preprocessor(False)),
                (
                    "clf",
                    RandomForestClassifier(
                        n_estimators=400, min_samples_leaf=2, n_jobs=-1, random_state=SEED
                    ),
                ),
            ]
        ),
        "hist_gradient_boosting": Pipeline(
            [
                ("pre", sk_preprocessor(False)),
                ("clf", HistGradientBoostingClassifier(learning_rate=0.05, max_iter=400, random_state=SEED)),
            ]
        ),
        "lightgbm": lgb.LGBMClassifier(
            n_estimators=400,
            learning_rate=0.03,
            num_leaves=15,
            min_child_samples=20,
            subsample=0.8,
            subsample_freq=1,
            colsample_bytree=0.8,
            reg_lambda=1.0,
            random_state=SEED,
            n_jobs=2,
            verbose=-1,
        ),
    }


def metrics_at(y_true, proba, threshold) -> dict:
    pred = (proba >= threshold).astype(int)
    tn, fp, fn, tp = confusion_matrix(y_true, pred, labels=[0, 1]).ravel()
    return {
        "threshold": round(float(threshold), 4),
        "accuracy": round(accuracy_score(y_true, pred), 4),
        "precision": round(precision_score(y_true, pred, zero_division=0), 4),
        "recall": round(recall_score(y_true, pred, zero_division=0), 4),
        "f1": round(f1_score(y_true, pred, zero_division=0), 4),
        "roc_auc": round(roc_auc_score(y_true, proba), 4),
        "pr_auc": round(average_precision_score(y_true, proba), 4),
        "brier": round(brier_score_loss(y_true, proba), 5),
        "confusion_matrix": {"tn": int(tn), "fp": int(fp), "fn": int(fn), "tp": int(tp)},
        "per_class": {
            "no_failure": {
                "precision": round(precision_score(y_true, pred, pos_label=0, zero_division=0), 4),
                "recall": round(recall_score(y_true, pred, pos_label=0, zero_division=0), 4),
                "support": int((np.asarray(y_true) == 0).sum()),
            },
            "failure": {
                "precision": round(precision_score(y_true, pred, zero_division=0), 4),
                "recall": round(recall_score(y_true, pred, zero_division=0), 4),
                "support": int((np.asarray(y_true) == 1).sum()),
            },
        },
    }


def best_f1_threshold(y_true, proba) -> float:
    precision, recall, thresholds = precision_recall_curve(y_true, proba)
    f1 = 2 * precision * recall / np.clip(precision + recall, 1e-12, None)
    idx = int(np.nanargmax(f1[:-1]))
    return float(thresholds[idx])


# ------------------------------------------------------------------------ figures
def make_figures(df: pd.DataFrame, fig_dir: Path, test_y, test_proba, threshold, global_importance) -> list[str]:
    fig_dir.mkdir(parents=True, exist_ok=True)
    files = []

    def save(name):
        plt.tight_layout()
        plt.savefig(fig_dir / name, dpi=110)
        plt.close()
        files.append(name)

    counts = df[TARGET].value_counts().sort_index()
    plt.figure(figsize=(4.5, 3.2))
    plt.bar(["No failure", "Failure"], counts.values, color=["#4a7bd0", "#d0574a"])
    for i, v in enumerate(counts.values):
        plt.text(i, v, f"{v} ({100 * v / counts.sum():.1f}%)", ha="center", va="bottom", fontsize=8)
    plt.title("Target distribution (class imbalance)")
    save("target_distribution.png")

    fig, axes = plt.subplots(2, 3, figsize=(11, 6))
    for ax, col in zip(axes.ravel(), NUMERIC_FEATURES + ["temp_diff_k"]):
        for label, colr in ((0, "#4a7bd0"), (1, "#d0574a")):
            ax.hist(df.loc[df[TARGET] == label, col], bins=40, alpha=0.6, density=True, color=colr,
                    label="Failure" if label else "No failure")
        ax.set_title(col, fontsize=9)
    axes[0, 0].legend(fontsize=7)
    fig.suptitle("Feature distributions by outcome (density)")
    save("feature_distributions.png")

    corr = df[NUMERIC_FEATURES + ["temp_diff_k", "power_w", "strain_nm_min", TARGET]].corr()
    plt.figure(figsize=(7, 6))
    plt.imshow(corr, cmap="RdBu_r", vmin=-1, vmax=1)
    plt.xticks(range(len(corr)), corr.columns, rotation=60, ha="right", fontsize=7)
    plt.yticks(range(len(corr)), corr.columns, fontsize=7)
    for i in range(len(corr)):
        for j in range(len(corr)):
            plt.text(j, i, f"{corr.iloc[i, j]:.2f}", ha="center", va="center", fontsize=6)
    plt.colorbar(fraction=0.046)
    plt.title("Pearson correlation (association, not causation)")
    save("correlation_matrix.png")

    missing = df[RAW_COLS_FOR_MISSING].isna().sum()
    plt.figure(figsize=(6, 3))
    plt.bar(missing.index, missing.values, color="#888")
    plt.xticks(rotation=45, ha="right", fontsize=7)
    plt.title("Missing values per column")
    plt.ylim(0, max(1, missing.max()))
    save("missing_values.png")

    precision, recall, _ = precision_recall_curve(test_y, test_proba)
    plt.figure(figsize=(4.5, 3.6))
    plt.plot(recall, precision)
    plt.xlabel("Recall")
    plt.ylabel("Precision")
    plt.title("Precision-recall curve (test set)")
    save("pr_curve_test.png")

    bins = np.linspace(0, 1, 11)
    idx = np.digitize(test_proba, bins) - 1
    xs, ys = [], []
    for b in range(10):
        m = idx == b
        if m.sum() >= 5:
            xs.append(test_proba[m].mean())
            ys.append(np.asarray(test_y)[m].mean())
    plt.figure(figsize=(4.5, 3.6))
    plt.plot([0, 1], [0, 1], "--", color="#999")
    plt.plot(xs, ys, "o-")
    plt.xlabel("Mean predicted probability")
    plt.ylabel("Observed failure rate")
    plt.title("Calibration (test set, bins with ≥5 rows)")
    save("calibration_test.png")

    imp = pd.Series(global_importance).sort_values()
    plt.figure(figsize=(5.5, 3.8))
    plt.barh(imp.index, imp.values, color="#4a7bd0")
    plt.title("Global feature importance (mean |SHAP|, test set)")
    save("feature_importance.png")
    return files


RAW_COLS_FOR_MISSING = ["product_type"] + NUMERIC_FEATURES + [TARGET]


# --------------------------------------------------------------------------- main
def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--data", help="Local CSV path (skips Hugging Face download)")
    parser.add_argument("--data-origin-hf", help="HF dataset repo the --data file was copied from")
    parser.add_argument("--hf-repo", default=DEFAULT_HF_REPO)
    parser.add_argument("--hf-revision", default="main")
    parser.add_argument("--out", default=str(ROOT / "models" / MODEL_VERSION))
    parser.add_argument("--reports", default=str(ROOT / "reports"))
    args = parser.parse_args()

    np.random.seed(SEED)
    df_raw, source = load_data(args)
    df = canonicalize_columns(df_raw)
    missing_cols = [c for c in ["product_type", *NUMERIC_FEATURES, TARGET] if c not in df.columns]
    if missing_cols:
        raise SystemExit(f"Dataset is missing required columns: {missing_cols}")

    df = df.dropna(subset=["product_type", *NUMERIC_FEATURES, TARGET]).reset_index(drop=True)
    df = pd.concat([df, to_model_frame(df)[["temp_diff_k", "power_w", "strain_nm_min"]]], axis=1)
    data_audit = audit(df_raw, df)

    X = to_model_frame(df)
    y = df[TARGET].astype(int).to_numpy()

    # 60/20/20 stratified split. AI4I has no real timestamps; UDI order is used
    # separately as a sequential robustness check below.
    X_tmp, X_test, y_tmp, y_test, idx_tmp, idx_test = train_test_split(
        X, y, np.arange(len(y)), test_size=0.20, stratify=y, random_state=SEED
    )
    X_train, X_val, y_train, y_val = train_test_split(
        X_tmp, y_tmp, test_size=0.25, stratify=y_tmp, random_state=SEED
    )

    cv = StratifiedKFold(n_splits=5, shuffle=True, random_state=SEED)
    results = {}
    fitted = {}
    for name, model in candidates().items():
        cv_pr = cross_val_score(model, X_train, y_train, cv=cv, scoring="average_precision")
        cv_roc = cross_val_score(model, X_train, y_train, cv=cv, scoring="roc_auc")
        model.fit(X_train, y_train)
        val_proba = model.predict_proba(X_val)[:, 1]
        train_proba = model.predict_proba(X_train)[:, 1]
        thr = best_f1_threshold(y_val, val_proba) if name != "dummy_prior" else 0.5
        results[name] = {
            "cv_pr_auc_mean": round(float(cv_pr.mean()), 4),
            "cv_pr_auc_std": round(float(cv_pr.std()), 4),
            "cv_roc_auc_mean": round(float(cv_roc.mean()), 4),
            "train_pr_auc": round(average_precision_score(y_train, train_proba), 4),
            "validation": metrics_at(y_val, val_proba, thr),
        }
        fitted[name] = (model, thr)
        print(f"{name:24s} cv PR-AUC {cv_pr.mean():.4f}±{cv_pr.std():.4f}  "
              f"val PR-AUC {results[name]['validation']['pr_auc']:.4f}  val F1 {results[name]['validation']['f1']:.4f}")

    # Selection uses only training-fold CV (5 folds, more stable than one
    # validation split). If LightGBM's mean CV PR-AUC is within one standard
    # deviation of the best model's, it is preferred: the difference is not
    # statistically meaningful and LightGBM provides exact per-prediction
    # TreeSHAP explanations. The test split is never used for selection.
    selectable = {k: v for k, v in results.items() if k != "dummy_prior"}
    best_name = max(selectable, key=lambda k: selectable[k]["cv_pr_auc_mean"])
    best = selectable[best_name]
    gap = best["cv_pr_auc_mean"] - selectable["lightgbm"]["cv_pr_auc_mean"]
    if best_name != "lightgbm" and gap <= best["cv_pr_auc_std"]:
        selection_note = (
            f"{best_name} had the highest mean CV PR-AUC ({best['cv_pr_auc_mean']}), but LightGBM was within one "
            f"CV standard deviation (gap {gap:.4f} <= {best['cv_pr_auc_std']}); LightGBM chosen for per-prediction explainability."
        )
        best_name = "lightgbm"
    else:
        selection_note = f"{best_name} selected on mean 5-fold CV PR-AUC."
    model, threshold = fitted[best_name]
    print("Selected:", best_name, "| threshold", round(threshold, 4), "|", selection_note)

    # ---- single evaluation on the untouched test split
    test_proba = model.predict_proba(X_test)[:, 1]
    test_metrics = metrics_at(y_test, test_proba, threshold)
    test_metrics_default = metrics_at(y_test, test_proba, 0.5)
    baseline_test = metrics_at(y_test, fitted["dummy_prior"][0].predict_proba(X_test)[:, 1], 0.5)
    print("TEST:", json.dumps({k: test_metrics[k] for k in ("precision", "recall", "f1", "roc_auc", "pr_auc", "brier")}))

    bundle = ModelBundle(estimator=model, metadata={})
    explain_ok = hasattr(model, "booster_")
    global_importance = {}
    if explain_ok:
        contrib = bundle.explain(X_test)
        global_importance = {f: round(float(v), 4) for f, v in zip(MODEL_FEATURES, np.abs(contrib).mean(axis=0))}

    # ---- sequential robustness check (train on first 80% by UDI, test on last 20%)
    order = np.argsort(df["udi"].to_numpy())
    cut = int(0.8 * len(order))
    seq_model = candidates()[best_name]
    seq_model.fit(X.iloc[order[:cut]], y[order[:cut]])
    seq_proba = seq_model.predict_proba(X.iloc[order[cut:]])[:, 1]
    seq_metrics = metrics_at(y[order[cut:]], seq_proba, threshold)

    # ---- metadata + artifact
    train_ranges = {c: [float(X_train[c].min()), float(X_train[c].max())] for c in NUMERIC_FEATURES}
    now = datetime.now(timezone.utc).isoformat(timespec="seconds")
    metadata = {
        "model_name": MODEL_NAME,
        "model_version": MODEL_VERSION,
        "algorithm": best_name,
        "created_at": now,
        "task": "binary_classification",
        "target": {
            "name": TARGET,
            "definition": "1 if the production record ended in a machine/process failure (any failure mode), else 0",
            "positive_class": "failure",
        },
        "features": MODEL_FEATURES,
        "raw_input_features": ["product_type", *NUMERIC_FEATURES],
        "product_types": PRODUCT_TYPES,
        "decision_threshold": round(float(threshold), 6),
        "threshold_rule": "maximises F1 on the validation split",
        "risk_level_bands_pct": RISK_LEVEL_BANDS,
        "training_feature_ranges": train_ranges,
        "explanations": "lightgbm_treeshap_log_odds" if explain_ok else "none",
        "data_source": source,
        "split": {"strategy": "stratified 60/20/20", "seed": SEED,
                  "train": int(len(y_train)), "validation": int(len(y_val)), "test": int(len(y_test))},
        "test_metrics": test_metrics,
        "global_feature_importance": global_importance,
        "environment": {
            "python": platform.python_version(),
            "scikit_learn": sklearn.__version__,
            "lightgbm": lgb.__version__,
            "pandas": pd.__version__,
            "numpy": np.__version__,
        },
        "limitations": [
            "Trained on AI4I 2020, a synthetic dataset modelled on a real milling process; "
            "performance on a specific customer's machines must be re-validated on their own labelled data.",
            "Predicts failure risk from process measurements; it does not identify the failure mode or its cause.",
            "Feature importance and SHAP values describe the model's behaviour, not causal effects.",
            "Inputs outside the training ranges are extrapolation and are flagged with warnings.",
        ],
    }
    bundle.metadata = metadata
    out_dir = Path(args.out)
    bundle.save(out_dir)

    reports = Path(args.reports)
    figures = make_figures(df, reports / "figures", y_test, test_proba, threshold, global_importance or {"n/a": 0})
    evaluation = {
        "model": {"name": MODEL_NAME, "version": MODEL_VERSION, "algorithm": best_name,
                  "selection_note": selection_note},
        "data_source": source,
        "data_audit": data_audit,
        "candidates": results,
        "test": {"selected_threshold": test_metrics, "default_threshold_0_5": test_metrics_default,
                 "baseline_dummy_prior": baseline_test},
        "sequential_check_udi_order": seq_metrics,
        "global_feature_importance": global_importance,
        "figures": figures,
        "created_at": now,
    }
    (reports / "evaluation.json").write_text(json.dumps(evaluation, indent=2))
    print("Saved model to", out_dir, "and reports to", reports)


if __name__ == "__main__":
    main()
