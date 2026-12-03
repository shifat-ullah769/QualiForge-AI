# F. Final QA Report

Date: 3 Dec 2026 · Branch `main` · Model `qualiforge-failure-risk` 1.0.0

## 1. Baseline before integration
`php artisan test`: **30 passed, 65 assertions**. This matches the previous handover. It ran on PHP 8.3 with Composer's platform check bypassed in a scratch copy, because the lockfile requires PHP ≥ 8.4.1. CI and Docker use PHP 8.4.

## 2. New automated tests
| Suite | Tests | Covers |
|---|---|---|
| `ai-service/tests/test_api.py` (pytest) | 18 | Health, token required (401), fail-closed without a token (503), success schema, determinism, missing feature, unexpected/leakage feature, invalid values (4 cases), out-of-range warning, empty batch, model unavailable (503), artifact checksum mismatch, header aliases and engineered features, record validation |
| `tests/Feature/AiPredictionTest.php` (Laravel; AI service faked with `Http::fake`) | 11 | Successful prediction persisted with correct aggregates and only the six features sent; service unavailable → retry → failed (no data); timeout; invalid AI response; dataset without model columns refused; unconfigured service; demo mode labelled demo; duplicate pending protection; retry creates a new record and keeps the audit trail; cross-company isolation (QE, QM, PDF); role permissions (QM read-only; PS blocked) |

## 3. Final automated results
- Laravel: **41 passed, 138 assertions** (30 existing + 11 new). No existing test changed.
- AI service: **18 passed**.
- Model evaluation (held-out test, n = 2,000): precision 0.918, recall 0.824, F1 0.868, ROC-AUC 0.978, PR-AUC 0.891. See `AI_MODEL.md`.

## 4. End-to-end (browser/HTTP) verification
This ran natively, with no mocks: Laravel (`artisan serve`, SQLite), the database queue worker, and the real FastAPI service with the real model.
| Journey | Result |
|---|---|
| Login as QE → upload CSV → validate → "Run AI Prediction" | Pass (302 at each step; button text correct) |
| Queue processes the job; prediction completed | Pass (300 rows in 171 ms; 10,000 rows in 4.5 s) |
| Prediction detail: summary, risk bands, histogram, SHAP drivers, top-risk table, warnings, model card | Pass (headless Chromium screenshot reviewed) |
| PDF download | Pass (200, application/pdf) |
| QM: predictions index/show, analytics (AI insights), reports, report PDF | Pass (all 200; read-only, no retry button) |
| PS: AI and QM pages | 403 (correct); PS monitoring and corrective actions: 200 |
| AI service stopped during a prediction | Pass: 3 attempts with backoff, then `failed` with `unavailable`; summary and payload null; "did not complete" and a Retry button shown |
| Initial admin bootstrap (`qualiforge:create-admin`) | Pass; idempotent |

## 5. Security checks
- AI endpoints reject missing or wrong tokens. The service fails closed when no token is configured.
- No stack traces are exposed (a generic 500 handler). OpenAPI docs are disabled by default.
- Laravel authorisation is unchanged. AI routes are role- and company-scoped, and cross-company access returns 404.
- Only validated features are sent. Leakage and label columns are dropped before sending.
- Secrets: `.env` was never committed (git history scanned). Templates hold placeholders only. No default admin password exists. The repo is **public**, so never commit `.env.docker`.
- Proxies: MySQL and the AI service are on an internal Docker network with no published ports.
- Rate limits: predict/retry 10 per minute per user; public subscription form unchanged (5 per 10 minutes).

## 6. Docker validation
- Not possible inside the build sandbox, which has no Docker Hub access. Dockerfiles and compose were reviewed, the shell scripts syntax-checked and the compose YAML parsed.
- The first real build is the Render deployment of `docker/allinone/Dockerfile` (status in section 7). The CI `docker` job builds the compose images and smoke-tests the AI container on every push.

## 7. Production smoke test
See `HANDOVER.md` → "Live deployment status".

## 8. Known issues and limitations
1. The model is trained on AI4I 2020 (synthetic). It must be re-validated on each customer's labelled data before operational reliance.
2. On a sequential (UDI-ordered) split, recall drops to 0.72, so expect degradation under distribution shift.
3. Render free plan: no persistent disk (data resets on redeploy/restart), sleeps when idle, 512 MB RAM. Use it for demo/pilot only.
4. Datasets must follow the AI4I column contract. Other manufacturing schemas need a new model.
5. The existing scheduled job `users:delete-deactivated` is disabled by default in Docker, pending a business decision.
6. The original project's Composer lock requires PHP ≥ 8.4.1, while `composer.json` says `^8.2`. The runtime is pinned to 8.4.
7. XLS/XLSX datasets are loaded fully into memory (PhpSpreadsheet). Very large Excel files should be converted to CSV, which is streamed.
