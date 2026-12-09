# G. Final Handover Report — QualiForge-AI

## What was implemented
1. **A real AI model.** LightGBM predicts per-record process/machine failure probability, trained on the AI4I 2020 dataset (Hugging Face `TinchoARS/AI4I-2020-Predictive-Maintenance`, checksum-verified). It was evaluated on unseen data against 4 alternatives and a baseline. Held-out test: precision 0.918, recall 0.824, F1 0.868, ROC-AUC 0.978, PR-AUC 0.891. Details are in `AI_MODEL.md`.
2. **AI inference service** (`ai-service/`). A FastAPI service with token auth, a strict input schema, artifact checksum verification, exact SHAP explanations, out-of-range warnings and safe errors. See `AI_API.md`.
3. **Laravel integration.** Queued AI predictions use a service layer (client, feature extractor, prediction service, job). Results are persisted with model metadata. Demo and real AI predictions are clearly separated, and failures are never replaced by fake data. Includes retry, duplicate protection, and AI views for QE and QM, the PDF report and QM analytics. See `LARAVEL_INTEGRATION.md`.
4. **Docker.** A production compose stack (Caddy auto-HTTPS, PHP-FPM, worker, opt-in scheduler, MySQL, AI service on an internal network) and an all-in-one image for Render/Railway. See `DOCKER_AND_DEPLOYMENT.md`.
5. **CI.** A GitHub Actions workflow runs Laravel tests, the Composer audit, AI tests, an artifact load check, Docker builds and an AI container smoke test.
6. **Ops.** `php artisan qualiforge:create-admin` creates the first System Administrator from environment variables, so there are no default passwords. Templates: `.env.example`, `.env.docker.example`.

## What was not changed
Existing modules, roles, permissions, company isolation, the subscription workflow, the UI theme and all existing data structures stay as they were. The one schema change is additive and reversible. The demo engine is kept intact.

## How to run locally
```bash
composer install && npm ci && npm run build
cp .env.example .env && php artisan key:generate && php artisan migrate
ADMIN_EMAIL=you@example.com ADMIN_PASSWORD='long-password-here' php artisan qualiforge:create-admin
# AI service (Python 3.12)
cd ai-service && pip install -r requirements.txt && AI_SERVICE_TOKEN=dev-token uvicorn app.main:app --port 8001
# back in the project root: set AI_SERVICE_TOKEN=dev-token in .env, then
php artisan serve & php artisan queue:work
```
Test data: any CSV with the AI4I columns (`Type, Air temperature [K], Process temperature [K], Rotational speed [rpm], Torque [Nm], Tool wear [min]`).

## How to deploy
- **Live / pilot:** Render Blueprint (`render.yaml`). See section 1 of `DOCKER_AND_DEPLOYMENT.md`.
- **Production:** `docker compose` on a VPS. See section 2.

## How to update the AI model
Retrain with `ai-service/training/train.py` under a new version, compare `reports/evaluation.json`, switch `MODEL_DIR`, and deploy. Roll back by pointing `MODEL_DIR` at the previous version. Every prediction records its model name and version. See `AI_MODEL.md` §9.

## Live deployment status (4 Dec 2026)
- **URL:** https://qualiforge-ai.onrender.com (Render, free plan, region Singapore, service `qualiforge-ai`, commit `4d4e102`)
- The build succeeded, including the in-image model load check (`model ok 1.0.0`). All 26 migrations ran. nginx, php-fpm, the queue worker and the AI service are running under supervisord.
- Two startup bugs were found on the first live boot and fixed: the AI service rejected lower-case `LOG_LEVEL`, and the nginx `fastcgi_params` include path was relative.
- Public smoke checks: `/up` returns 200, the welcome, login and subscription pages work over HTTPS with no mixed content, `/.env` returns 403, the model artifact isn't served (404), and protected routes redirect to login.
- Auto-deploy: the service was created from the public repo URL, so GitHub pushes do **not** trigger deploys. Use Render → Manual Deploy → "Deploy latest commit", or connect the GitHub account to Render.
- Free-plan behaviour: it sleeps after about 15 minutes idle (the first request takes about 1 minute). **Without `DATABASE_URL`, data resets on every restart.** Between Dec 4 and Dec 9 the database was rebuilt 7 times, wiping companies and users.
- **Fix (Dec 9):** an external **MySQL** database via `DATABASE_URL` (free: TiDB Cloud Starter), plus mirroring uploaded files into MySQL, so accounts, data and uploads survive restarts (§1 of `DOCKER_AND_DEPLOYMENT.md`). Verified on MySQL 8.0: 45 tests pass, and every page loads for every role (255 combinations). A full disk-wipe and restart keeps logins, results and dataset files.

## Still needed from the owner
1. **Production hosting decision.** The Render free plan resets data and sleeps when idle. For real customers: a paid Render instance with a disk at `/data`, or a VPS with the compose stack and a domain.
2. **Domain and DNS** for production HTTPS.
3. **SMTP credentials** for password-reset emails (`MAIL_*`).
4. **Business decisions:** whether to enable the `users:delete-deactivated` scheduler, the risk-level thresholds (defaults 2% / 5%), and the decision threshold trade-off (precision vs recall).
5. **Customer data:** labelled historical data from a real customer, to validate or retrain the model before operational use.
6. **Key rotation:** the original project zip contained a local `.env` with an `APP_KEY`. Rotate it if that zip was shared.
