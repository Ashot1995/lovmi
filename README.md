# Lovmi

A free Telegram dating service for adults (18+), running entirely inside Telegram through the
existing bot **[@Lovmi_bot](https://t.me/Lovmi_bot)**. First market: Armenia. Languages: Armenian,
Russian, English.

- Guided registration with durable state, 18+ gate, optional photos (0–3, shown as an album; albums accepted)
- Discovery with reciprocal preferences, distance, activity and exposure balancing
- **20 unique profile likes per day**, enforced in PostgreSQL and proven under real concurrency
- Mutual matches put both people in touch directly on Telegram (username or profile link, with consent; no in-bot chat)
- Optional Premium and purchases in Telegram Stars — implemented, switched off until activation (docs/MONETIZATION.md)
- Reporting, blocking, appeals, human moderation in a Filament admin panel (optional TOTP two-factor)
- Referral tracking without rewards, data export, immediate account deletion

Status and what has and has not been verified: [docs/IMPLEMENTATION_STATUS.md](docs/IMPLEMENTATION_STATUS.md).

## Quick start (native macOS — the verified path)

```bash
composer install
cp .env.example .env               # fill DB_USERNAME and the TELEGRAM_* values yourself
php artisan key:generate
createdb lovmi && php artisan migrate
php artisan filament:assets
php artisan lovmi:admin:create
php artisan telegram:setup --descriptions
```

Run (separate terminals):

```bash
php artisan serve --port=8010           # admin: http://localhost:8010/admin
php artisan queue:work redis --tries=3
php artisan schedule:work
php artisan telegram:poll
```

Tests: `createdb lovmi_test && php artisan test`.
Docker Compose files are included but were not run on this machine (no Docker): see
[docs/LOCAL_SETUP.md](docs/LOCAL_SETUP.md).

## Documentation

| | |
|---|---|
| [PRODUCT_REQUIREMENTS](docs/PRODUCT_REQUIREMENTS.md) | research summary and requirements |
| [ARCHITECTURE](docs/ARCHITECTURE.md) | structure and key decisions |
| [DATABASE](docs/DATABASE.md) | schema and ER diagram |
| [TELEGRAM_INTEGRATION](docs/TELEGRAM_INTEGRATION.md) | polling, webhook, dedupe, errors |
| [LOCAL_SETUP](docs/LOCAL_SETUP.md) | setup, backups, load test |
| [DEPLOYMENT](docs/DEPLOYMENT.md) | production checklist (not deployed) |
| [SECURITY](docs/SECURITY.md) · [PRIVACY](docs/PRIVACY.md) · [MODERATION](docs/MODERATION.md) | |
| [MONETIZATION](docs/MONETIZATION.md) | future Telegram Stars plan (nothing enabled) |
| [TESTING](docs/TESTING.md) · [REVIEW_REPORT](docs/REVIEW_REPORT.md) | evidence |
