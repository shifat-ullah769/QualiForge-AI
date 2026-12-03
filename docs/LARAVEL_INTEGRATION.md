# C. Laravel Integration

## Prediction workflow
```
QE uploads dataset ─► validate (existing DatasetFileInspector)
        │
POST /qe/datasets/{id}/predict  (role:quality_engineer, company-scoped, throttle 10/min)
        │  PREDICTION_MODE=ai
        ├─ AI service configured?           no → error flash, nothing stored
        ├─ pending AI prediction for dataset? yes → redirect to it (no duplicate)
        ├─ required model columns present?   no → error flash listing missing columns
        └─ create Prediction{source=ai, status=queued, request_id=uuid} → dispatch RunAiPrediction
                                                             │ (database queue)
RunAiPrediction ─► AiPredictionService::run
        ├─ status=running
        ├─ DatasetFeatureExtractor: stream rows, map headers, validate ranges, skip+report bad rows
        ├─ AiInferenceClient::modelInfo  + predict() in batches of AI_BATCH_SIZE
        ├─ validate every response (correlation id, counts, probability range, labels)
        └─ aggregate → summary + result_payload, status=completed, model_name/version, processing_time_ms
Failures: unavailable/timeout → retried (3 attempts, backoff 15s/60s) → status=failed + error_details
          rejected/invalid_response/not_configured → status=failed immediately
          never any demo or estimated substitute
```

## Demo vs real AI
- `predictions.source` is `demo` or `ai`. All pre-existing records were backfilled to `demo`.
- `PREDICTION_MODE=demo` keeps the original `DemoPredictionEngine`, now stored with `source=demo`.
- Every list, detail page, PDF, report and analytics view labels the source: "AI Model" or "Demo (illustrative)". AI and demo records use separate rendering paths (`predictions/partials/ai-result.blade.php` vs the original markup).
- There is no fallback from AI to demo.

## Changed files
| File | Change |
|---|---|
| `app/Http/Controllers/QualityEngineer/PredictionController.php` | AI path (`storeAi`), `retry`, demo records stamped `source=demo` |
| `app/Http/Controllers/QualityManager/QualityAnalyticsController.php` | Source-aware demo filter, AI prediction insights, `queued` counted as running |
| `app/Http/Controllers/QualityManager/QualityReportController.php` | Source label from the column |
| `app/Models/Prediction.php` | New fillables, status/source constants, `isAi()`, `isDemo()`, `isPending()`, `sourceLabel()` |
| `bootstrap/app.php` | Trust reverse-proxy headers (`TRUSTED_PROXIES`, default `*`) |
| `routes/web.php` | `qe.predictions.retry`; throttles on predict/retry |
| QE/QM prediction `show`/`index`, QE `pdf`, QM `analytics`/`reports`, QE dataset `show` views | Source labels, AI result rendering |
| `.gitignore` | Allows env templates; ignores Python caches and raw data |

## New files
`config/qualiforge.php`, `app/Services/Ai/{AiInferenceClient,AiPredictionService,DatasetFeatureExtractor,AiServiceException}.php`, `app/Jobs/RunAiPrediction.php`, `app/Console/Commands/CreateSystemAdministrator.php`, `resources/views/predictions/partials/ai-result.blade.php`, `database/migrations/2026_12_03_120000_add_ai_tracking_fields_to_predictions_table.php`, `tests/Feature/AiPredictionTest.php`, `.env.example`, `.env.docker.example`.

## Database change (one reversible migration)
`predictions` + `source` (string, default `demo`), `model_name`, `processing_time_ms`, `request_id` (uuid, unique), with indexes `(company_id, source)` and `(dataset_id, source, status)`. Existing columns (`status`, `model_version`, `summary`, `result_payload`, `error_details`, timestamps) are reused. `down()` drops only the added columns and indexes.

## Stored result (all values computed from model outputs)
`summary`: `total_records, dataset_rows, skipped_records, predicted_defect_records, predicted_defect_rate, mean_failure_probability, quality_score (=100×(1−mean p)), risk_level, prediction_type`. These keys stay compatible with the existing dashboards and reports.
`result_payload`: `demo_mode:false`, `definitions`, `model` (name, version, threshold, algorithm, test metrics, limitations), `risk_band_counts`, `probability_histogram` (10 bins), `feature_importance` (mean |SHAP| for this dataset), `top_risk_records` (20), `skipped_examples`, `warnings`.

## Accepted dataset columns
`Type`/`product_type`, `Air temperature [K]`/`air_temperature_k`, `Process temperature [K]`, `Rotational speed [rpm]`, `Torque [Nm]`, `Tool wear [min]` (or their snake_case forms). An optional record reference is taken from `record_id`, `batch_number`, `UDI` or `Product ID`. Label and failure-mode columns are ignored. CSV is streamed; XLS/XLSX is read with PhpSpreadsheet.

## Configuration variables
| Variable | Default | Purpose |
|---|---|---|
| `PREDICTION_MODE` | `ai` | `ai` or `demo` |
| `AI_SERVICE_URL` | — | Private AI service URL |
| `AI_SERVICE_TOKEN` | — | Shared secret (same value as the service) |
| `AI_SERVICE_TIMEOUT` / `AI_SERVICE_CONNECT_TIMEOUT` | 60 / 5 | Seconds |
| `AI_BATCH_SIZE` | 2000 | Records per API call (max 5000) |
| `AI_MAX_RECORDS` | 100000 | Records analysed per dataset |
| `AI_RISK_LOW_BELOW_PCT` / `AI_RISK_HIGH_AT_OR_ABOVE_PCT` | 2 / 5 | Dataset risk-level rule |
| `DB_QUEUE_RETRY_AFTER` | 700 | Must exceed the job timeout (600 s) |
| `ADMIN_EMAIL` / `ADMIN_PASSWORD` | — | Initial System Administrator (`php artisan qualiforge:create-admin`) |
| `TRUSTED_PROXIES` | `*` | Reverse proxies whose forwarded headers are trusted |

## Security notes
- Authorisation stays in Laravel: role middleware plus `company_id` scoping on every query, including retry.
- Only the six validated features and an opaque `record_ref` are sent to the AI service. No user, company or session data is sent.
- Error details shown to users are sanitised (`AiServiceException::toErrorDetails`). Internal URLs and secrets are never stored or displayed.
- The Production Supervisor role has no AI routes.
