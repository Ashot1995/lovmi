# Local setup (macOS, Apple Silicon or Intel)

Two ways to run Lovmi locally. **Option A was used and verified on this machine**
(macOS 26, arm64, no Docker installed). **Option B's files are provided but were not executed here**
because Docker is not installed — treat it as untested.

## Requirements

PHP 8.3+ with `pdo_pgsql`, `intl`, `pcntl`, `bcmath`; Composer 2; PostgreSQL 15+; Redis 6+.
Check your architecture with `uname -m` (`arm64` = Apple Silicon, `x86_64` = Intel). All images and
Homebrew packages used are available for both.

## Option A — native (Homebrew services)

```bash
brew install php composer postgresql@17 redis
brew services start postgresql@17 && brew services start redis

cd lovmi
composer install
cp .env.example .env            # then edit: DB_USERNAME, TELEGRAM_BOT_TOKEN, TELEGRAM_WEBHOOK_SECRET
php artisan key:generate
createdb lovmi                  # a database of its own; nothing else is touched
php artisan migrate
php artisan filament:assets
php artisan lovmi:admin:create  # asks for name, email and password
```

Lovmi uses Redis databases 7 and 8 with the key prefix `lovmi_` (`REDIS_DB`, `REDIS_CACHE_DB`), so
it does not share keys with other local projects.

Run it (four terminals, or use the commands in README.md):

```bash
php artisan serve --port=8010          # admin panel → http://localhost:8010/admin
php artisan queue:work redis --tries=3 # notifications (required)
php artisan schedule:work              # housekeeping
php artisan telegram:poll              # receives Telegram updates
```

First run only: `php artisan telegram:setup --descriptions` registers the commands in three
languages. Check everything with `php artisan lovmi:health --telegram`.

## Option B — Docker Compose (untested here)

```bash
cp .env.example .env    # set APP_KEY (php artisan key:generate --show), TELEGRAM_* values
docker compose up -d --build
docker compose exec app php artisan migrate --force
docker compose exec app php artisan lovmi:admin:create
docker compose --profile polling up -d poller     # local polling
```

Services: `app` (PHP-FPM), `nginx` (http://localhost:8010), `queue`, `scheduler`, `postgres`,
`redis`, and `poller` (only with the `polling` profile). The project is named `lovmi` and uses its
own volumes `lovmi-postgres` and `lovmi-redis`; PostgreSQL and Redis are not published to the host,
so they cannot collide with local services. No image pins a platform, so they run natively on both
architectures.

## Tests

```bash
createdb lovmi_test
php artisan test
```

Tests use the `lovmi_test` database (set in `phpunit.xml`), a fake Bot API host and synchronous
queues. They never contact Telegram.

## Synthetic data and load test

```bash
php artisan db:seed                          # 50 synthetic members; refuses outside local/testing
createdb lovmi_load
DB_DATABASE=lovmi_load QUEUE_CONNECTION=sync CACHE_STORE=array php artisan lovmi:loadtest --members=50000
```

## Backup and restore

```bash
pg_dump -Fc -d lovmi -f lovmi-$(date +%F).dump     # backup
createdb lovmi_restore && pg_restore -d lovmi_restore lovmi-2026-11-28.dump   # restore into a new database
```

Docker: `docker compose exec -T postgres pg_dump -U lovmi -Fc lovmi > lovmi.dump` and
`docker compose exec -T postgres pg_restore -U lovmi -d lovmi --clean < lovmi.dump`.

Back up `APP_KEY` separately and securely: without it encrypted columns are unreadable and identity
hashes change. Redis holds only queues, cache and rate limits and does not need a backup.

## Stopping

Ctrl+C in each terminal (the poller finishes its batch first), or `docker compose down`
(add `-v` only if you really want to delete the Lovmi volumes).
