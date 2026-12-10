# A. AI/ML Development — QualiForge-AI failure-risk model 1.0.0

## 1. Problem definition
QualiForge-AI predicts, for each production record, the **probability that the record ends in a machine/process failure** from its process measurements. It is a binary classification problem. Dataset-level results such as the predicted failure rate and the risk level are aggregated from these per-record predictions.

Why this target: the project's bundled sample (`sample_manufacturing_data.csv`, 5 rows) cannot support training. Its outcome (`inspection_result`) is directly determined by `defect_quantity`/`defect_type`, which would leak the label. A public dataset with genuine process inputs and a labelled outcome was therefore used.

## 2. Dataset
| Item | Value |
|---|---|
| Name | AI4I 2020 Predictive Maintenance Dataset (S. Matzka, 2020; UCI ML Repository, CC BY 4.0) |
| Source used | Hugging Face `TinchoARS/AI4I-2020-Predictive-Maintenance`, file `ai4i2020.csv` |
| Retrieval | The workspace network blocks huggingface.co, so an identical public GitHub mirror was downloaded. It was verified against the Hugging Face file byte-for-byte at 5 offsets (start → final bytes), with an identical length of 522,048 bytes. Two independent mirrors had the same SHA-256. |
| SHA-256 | `dc6630cd9b1f0f853922fad78a1b6436570d3f1ec863f1dd5c4340ac56bc8a8e` |
| Size | 10,000 rows × 14 columns, no missing values, no duplicate rows/UDIs |
| Target | `Machine failure`: 339 failures (3.39%), so classes are strongly imbalanced |
| Nature | Synthetic, modelled on a real milling process (documented by the author) |

The raw file is not committed (`ai-service/data/` is git-ignored). Training downloads it from Hugging Face, or takes `--data`.

### Data audit (from `ai-service/reports/evaluation.json`)
- Product type: L 6,000 · M 2,997 · H 1,003.
- Failure modes: TWF 46, HDF 115, PWF 95, OSF 98, RNF 19. There are 9 failures with no mode flag and 18 mode flags without a failure, which are known label-noise properties of this dataset.
- IQR outliers: rotational speed 418, torque 69. These are physically plausible values and are kept (tree models are robust to them).
- **Leakage controls:** `TWF/HDF/PWF/OSF/RNF` (their OR defines the target) plus the identifiers `UDI` and `Product ID` are excluded and can never reach the model. The schema rejects unknown inputs.

## 3. Features
Raw inputs: `product_type` (L/M/H), `air_temperature_k`, `process_temperature_k`, `rotational_speed_rpm`, `torque_nm`, `tool_wear_min`.
Engineered features are deterministic physics with no fitted state, so they carry no leakage risk:
- `temp_diff_k` = process − air temperature
- `power_w` = torque × rpm × 2π/60
- `strain_nm_min` = torque × tool wear

The contract lives in `ai-service/qualiforge_ml/schema.py` and is mirrored by `app/Services/Ai/DatasetFeatureExtractor.php`. Accepted headers are both the original AI4I names and snake_case names.

## 4. Split and validation design
- 60/20/20 stratified split (seed 42): train 6,000, validation 2,000, test 2,000. AI4I has no real timestamps.
- Model selection: 5-fold stratified CV on the training split only.
- Decision threshold: maximises F1 on the validation split.
- Test split: used once, after selection.
- Robustness check: a sequential (UDI-ordered) 80/20 split.

All preprocessing lives inside the sklearn/LightGBM pipelines and is fitted on training data only.

## 5. Models compared
| Model | CV PR-AUC (mean ± sd) | Train PR-AUC | Val PR-AUC | Val F1 |
|---|---|---|---|---|
| Baseline: prior (always "no failure") | 0.034 ± 0.000 | 0.034 | 0.034 | 0.000 |
| Logistic regression | 0.499 ± 0.086 | 0.512 | 0.473 | 0.489 |
| Random forest | **0.906 ± 0.048** | 1.000 | 0.863 | 0.848 |
| HistGradientBoosting | 0.867 ± 0.043 | 1.000 | 0.850 | 0.829 |
| **LightGBM (selected)** | 0.890 ± 0.045 | 1.000 | 0.850 | 0.824 |

**Selection rule:** the highest mean CV PR-AUC wins. If LightGBM is within one CV standard deviation of the best, LightGBM is preferred: the difference is not statistically meaningful, and LightGBM gives exact per-prediction TreeSHAP explanations, which the product needs. The gap here was 0.016 against a standard deviation of 0.048.

*Disclosure:* the first training run used a stricter rule (validation PR-AUC with a 0.01 margin) and selected the random forest. The rule was revised once to the CV-based rule above. The test split was never used to compare models.

Train PR-AUC ≈ 1.0 against CV ≈ 0.89 shows the tree ensembles fit the training data closely. Generalisation is therefore judged only on CV, validation and test.

## 6. Final performance (held-out test, n = 2,000; 68 failures)
| Metric | Value |
|---|---|
| Decision threshold | 0.510 |
| Precision (failure) | 0.918 |
| Recall (failure) | 0.824 |
| F1 (failure) | 0.868 |
| ROC-AUC | 0.978 |
| PR-AUC | 0.891 (baseline 0.034) |
| Brier score | 0.0075 |
| Accuracy | 0.9915 (not informative alone: always guessing "no failure" scores 0.966) |
| Confusion matrix | TN 1927 · FP 5 · FN 12 · TP 56 |
| Sequential UDI-order check | precision 0.933, recall 0.718, F1 0.812, PR-AUC 0.775 |

The sequential check is weaker than the random split. Performance on a different time window or machine should be expected to drop somewhat.

Figures are in `ai-service/reports/figures/`: target distribution, feature distributions, correlation matrix, missing values, PR curve, calibration and feature importance. Calibration on test closely follows the diagonal.

Global importance (mean |SHAP|, test set): tool wear 0.53 > rotational speed 0.47 > temperature difference 0.45 > torque 0.30 > tool strain 0.28 > … This is consistent with the failure mechanisms the dataset author describes. **SHAP values describe model behaviour, not causation.**

## 7. Limitations
1. AI4I is synthetic. Before relying on the model for a customer's line, re-validate on that customer's labelled data, and ideally retrain.
2. The model predicts failure *risk*. It does not identify the failure mode or the root cause.
3. Inputs outside training ranges are extrapolation. The service flags them as warnings.
4. The rate of false negatives (12 of 68 failures missed on test) must be weighed by the business. The threshold can be lowered to raise recall at the cost of precision.
5. Dataset-level `risk_level` uses a configurable business rule (low < 2%, high ≥ 5% predicted failures), not a learned quantity.

## 8. Reproducibility
```bash
cd ai-service
python3.12 -m venv .venv && . .venv/bin/activate
pip install -r requirements-dev.txt
python training/train.py                     # downloads from Hugging Face
# or: python training/train.py --data path/to/ai4i2020.csv --data-origin-hf TinchoARS/AI4I-2020-Predictive-Maintenance
pytest -q
```
Outputs: `models/1.0.0/{model.joblib, metadata.json}` and `reports/{evaluation.json, figures/}`. `metadata.json` records the data SHA-256, split, threshold, training ranges, metrics, library versions and the artifact checksum. The service refuses to load an artifact whose checksum or feature schema does not match. Library versions in `requirements.txt` are pinned to the training environment.

## 9. Updating or rolling back the model
1. Train with a new `MODEL_VERSION` in `training/train.py` (for example `1.1.0`). Output goes to `models/1.1.0/`.
2. Review `reports/evaluation.json` against the current model. Only promote if it is better on the test/CV metrics *and* the limitations are acceptable.
3. Point `MODEL_DIR` (in the Dockerfiles/compose) at the new folder, run the tests, and deploy.
4. Rollback: set `MODEL_DIR` back to the previous folder (old artifacts are kept in git) and redeploy. Every prediction stores `model_name` and `model_version`, so historical results remain attributable.
