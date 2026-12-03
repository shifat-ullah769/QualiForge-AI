# QualiForge AI

**Manufacturing Quality Intelligence Platform**

QualiForge AI is a web-based platform designed to help manufacturing organizations
transform production data into meaningful quality insights using machine learning.

## Status (December 2026)

| Area | State |
|---|---|
| Laravel application (roles, companies, datasets, defects, inspections, reports, corrective actions, subscriptions) | Complete |
| AI failure-risk model (LightGBM, AI4I 2020) | Trained and evaluated: test PR-AUC 0.891, F1 0.868 |
| AI inference service (`ai-service/`, FastAPI) | Complete, 18 tests |
| Laravel ↔ AI integration (queued, demo/AI separated) | Complete, 11 integration tests |
| Docker (compose stack + all-in-one image) | `docker-compose.yml`, `docker/allinone`, `render.yaml` |

Documentation (`docs/`):
[AI model](docs/AI_MODEL.md) · [AI API](docs/AI_API.md) · [Laravel integration](docs/LARAVEL_INTEGRATION.md) ·
[Docker & deployment](docs/DOCKER_AND_DEPLOYMENT.md) · [QA report](docs/QA_REPORT.md) · [Handover](docs/HANDOVER.md)

Quick start (Docker, production): `cp .env.docker.example .env.docker` → fill secrets → `docker compose --env-file .env.docker up -d --build`.

## Project Overview

The platform aims to connect manufacturing production data with machine learning
based quality analysis, risk identification, and actionable insights.

### Core Workflow

Production Data → Data Preparation → Machine Learning → Quality Risk → Insights

## Planned Features

- User authentication and role management
- Factory and production management
- Production dataset upload and validation
- Machine learning model training
- Quality risk prediction
- Prediction history
- Quality intelligence dashboard
- Explainable machine learning insights
- Reports and alerts
- AI-assisted quality analysis

## Technology Stack

### Backend
- Laravel
- PHP
- MySQL

### Frontend
- Blade
- HTML
- CSS
- JavaScript
- Bootstrap

### Machine Learning
- Python
- Pandas
- NumPy
- Scikit-learn
- XGBoost

### Planned ML Integration
- Python ML API
- FastAPI

## Project Status

🚧 **Under Development**

The project is currently in the initial development stage.
The landing page and basic Laravel project structure have been established.

## Purpose

QualiForge AI is being developed as a focused manufacturing quality
intelligence platform, rather than a complete ERP or QMS system.

---

**Developed by Shifat**