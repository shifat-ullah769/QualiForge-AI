# D/E. Docker and Deployment

There are two supported deployment shapes:

| | All-in-one (`docker/allinone`) | Production stack (`docker-compose.yml`) |
|---|---|---|
| Use | Live demo / pilot on Render or Railway | Real customers on a VPS |
| Containers | 1 (nginx, php-fpm, queue worker, AI service under supervisord) | web (Caddy, auto-HTTPS), app (php-fpm), worker, scheduler (opt-in), ai-service, MySQL 8.4 |
| Database | MySQL via `DATABASE_URL` (required; e.g. free TiDB Cloud Starter) | MySQL 8.4 container, volume `db_data` |
| Persistence | With `DATABASE_URL`: accounts, data **and uploaded files** (mirrored into the DB by `qualiforge:files`) survive restarts. Without it: everything resets when the host restarts | Named volumes |

## 1. Live deployment on Render (all-in-one, free)

### Free persistent MySQL database
QualiForge-AI uses **MySQL only**. Render's free instances lose their disk whenever they sleep (about 15 minutes idle), so the database must live outside the container.

Free option used here: **TiDB Cloud Starter**, a MySQL-compatible, serverless database. It has a free monthly allowance (5 GiB row storage per instance, up to 5 instances) and scales to zero when idle. Aiven's free MySQL tier was retired (no new services from 6 Nov 2026; existing ones powered off on 21 Dec 2026).
1. Sign up at https://tidbcloud.com and create a **Starter** instance in region **AWS Singapore (ap-southeast-1)**, the same region as Render.
2. Click **Connect**, choose **Public** endpoint and **General**, then generate a password. Note the host, port (4000), user (`xxxx.root`) and password.
3. Create the database: open the **SQL Editor** and run `CREATE DATABASE qualiforge;`.
4. In Render, go to the service → **Environment** and set either `DATABASE_URL` = `mysql://USER:PASSWORD@HOST:4000/qualiforge`, or the separate `DB_HOST`, `DB_PORT=4000`, `DB_DATABASE=qualiforge`, `DB_USERNAME` and `DB_PASSWORD` (no URL-encoding needed) → **Save, rebuild, and deploy**.

The app connects with TLS (system CA bundle; `MYSQL_ATTR_SSL_CA=""` disables TLS for a private MySQL). It waits up to 60 s for the database to wake, migrates, restores uploaded files from the `stored_files` table, and recreates the admin only if missing. A watcher (`php artisan qualiforge:files watch`) copies new or changed uploads into MySQL every 5 seconds. Uploads made in the last few seconds before the instance sleeps may be lost.

To move to another MySQL later (paid Aiven, a VPS, your own server): dump with `mysqldump`, import, and change `DATABASE_URL`. Nothing else changes.

### Deploying the service
`render.yaml` is a Render Blueprint.
1. Go to Dashboard → New → Blueprint → repo `Nafis878/quilforge-`. One-click link: `https://dashboard.render.com/blueprint/new?repo=https://github.com/Nafis878/quilforge-`
2. Enter `ADMIN_EMAIL`, `ADMIN_PASSWORD` (≥ 12 characters) and `APP_KEY` (`base64:…`; generate with `php artisan key:generate --show`).
3. Deploy. The build takes about 10–15 minutes. Render injects `RENDER_EXTERNAL_URL` (used as `APP_URL`) and `PORT`.
4. Log in at the service URL with the admin credentials. Then remove `ADMIN_PASSWORD` from the environment (the account persists while the disk does).

Free plan caveats: the instance sleeps after inactivity (the first request takes about 1 minute), it has 512 MB RAM, and there is no persistent disk. For real use, choose a paid instance and attach a disk mounted at `/data`.

Railway: `railway.json` uses the same Dockerfile. Set the same three variables. Railway provides `PORT` and `RAILWAY_PUBLIC_DOMAIN`.

## 2. Production stack (docker compose)
### Server requirements
Ubuntu 24.04 LTS, 2 vCPU, 4 GB RAM, 40 GB SSD (CPU only; no GPU needed). Docker Engine 27+ with the compose plugin. A DNS A record pointing the domain at the server. Ports 80 and 443 open; everything else closed (`ufw allow OpenSSH; ufw allow 80,443/tcp; ufw allow 443/udp; ufw enable`).

### Deploy
```bash
git clone https://github.com/Nafis878/quilforge-.git qualiforge && cd qualiforge
cp .env.docker.example .env.docker && chmod 600 .env.docker
# Fill every CHANGE_ME. APP_KEY: docker compose --env-file .env.docker run --rm --no-deps app php artisan key:generate --show
#                       AI_SERVICE_TOKEN: openssl rand -hex 32
docker compose --env-file .env.docker build
docker compose --env-file .env.docker up -d
docker compose --env-file .env.docker ps          # all services healthy/running
```
On start, the `app` container waits for MySQL, runs `migrate --force`, creates the admin (idempotent), and caches config, routes and views. Caddy obtains a Let's Encrypt certificate for `APP_DOMAIN` automatically.

MySQL and the AI service sit on the `backend` network (`internal: true`) and publish no ports.

### Smoke test
```bash
curl -fsS https://$APP_DOMAIN/up
docker compose exec ai-service python -c "import urllib.request;print(urllib.request.urlopen('http://127.0.0.1:8000/health').read())"
```
Then, in a browser: log in as admin → create a company and Company Admin → create the QE/QM/PS users → as QE, upload a CSV in the AI4I format → Validate → Run AI Prediction.

### Operations
| Task | Command |
|---|---|
| Logs | `docker compose logs -f app worker ai-service web` |
| Restart a service | `docker compose restart worker` |
| Stop / start | `docker compose down` (volumes kept) / `docker compose up -d` |
| Failed jobs | `docker compose exec app php artisan queue:failed` |
| Enable scheduler* | `docker compose --profile scheduler up -d` |

\*The scheduler runs the existing `users:delete-deactivated` job, which permanently deletes users deactivated for 30+ days. It is off by default; enable it deliberately.

### Update / release
```bash
git pull && docker compose --env-file .env.docker build && docker compose --env-file .env.docker up -d
```
Back up the database before any release that contains migrations.

### Rollback
```bash
git checkout <previous-tag> && docker compose --env-file .env.docker build && docker compose --env-file .env.docker up -d
# if a migration must be undone (only after a backup): docker compose exec app php artisan migrate:rollback --step=1 --force
```

### Backup and restore
```bash
# daily (cron): database + uploaded files
docker compose exec -T db sh -c 'mysqldump -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" --single-transaction "$MYSQL_DATABASE"' | gzip > backup/db-$(date +%F).sql.gz
docker run --rm -v qualiforge_app_storage:/s -v "$PWD/backup":/b alpine tar czf /b/storage-$(date +%F).tgz -C /s .
# restore
gunzip -c backup/db-YYYY-MM-DD.sql.gz | docker compose exec -T db sh -c 'mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"'
docker run --rm -v qualiforge_app_storage:/s -v "$PWD/backup":/b alpine sh -c 'cd /s && tar xzf /b/storage-YYYY-MM-DD.tgz'
```
Copy backups off the server (object storage). Test a restore monthly on a separate machine.

### Monitoring (minimum)
- Uptime: an external monitor on `https://$APP_DOMAIN/up`.
- Containers: `docker compose ps` health; restart policies are `unless-stopped`.
- Prediction failures: `SELECT status, COUNT(*) FROM predictions WHERE source='ai' AND created_at > NOW() - INTERVAL 1 DAY GROUP BY status;` and `php artisan queue:failed`.
- Latency: `processing_time_ms` on each prediction, and the AI service logs (`predict request_id=… records=… ms=…`).
- Host: CPU, memory and disk via the provider's monitoring or node-exporter. Alert at 80% disk.

### Incident response
1. Check `docker compose ps` and the logs of the failing service.
2. If the AI service is down, predictions fail safely and users see "did not complete". Restart `ai-service`, then use **Retry** on the failed predictions.
3. If the database is down, the app returns errors. Check the `db` logs and disk space. Restore from backup if data is corrupted.
4. After a bad release, roll back as above.

## 3. Troubleshooting
| Symptom | Cause / fix |
|---|---|
| `FATAL: APP_KEY is not set` | Set `APP_KEY` in `.env.docker` |
| Predictions stay "queued" | The worker isn't running: `docker compose logs worker` |
| "AI prediction service is not configured" | `AI_SERVICE_URL` / `AI_SERVICE_TOKEN` are missing on app/worker |
| AI health 503 | Model artifact missing, or checksum/schema mismatch. Check the `ai-service` logs |
| Mixed-content / http links | The proxy isn't forwarding `X-Forwarded-Proto`. Check `TRUSTED_PROXIES` |
| 419 on login inside an iframe | Open the site directly, not embedded |
| Upload rejected over 20 MB | App limit is 20 MB; proxy limits are 26 MB |

## Verification status (honest)
- Verified natively, without Docker: full HTTP workflow, queue, real AI service, real model, roles, PDF and outage handling (see `QA_REPORT.md`).
- Not verified in this environment: Docker image builds. The build sandbox has no access to Docker Hub. The first real image build is the Render deploy and the CI `docker` job.
