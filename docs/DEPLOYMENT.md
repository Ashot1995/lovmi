# Deployment (not performed)

**Nothing has been deployed.** Production deployment needs the owner's explicit approval, a host,
a domain with TLS, and the legal review described in PRIVACY.md. This is the intended procedure.

## Target

One small Linux VM is enough to start: Nginx → PHP-FPM, PostgreSQL, Redis, a queue worker and the
scheduler under systemd or Supervisor. `docker-compose.yml` can serve as a base (remove the
`poller` profile, add TLS in front).

## Checklist

1. `APP_ENV=production`, `APP_DEBUG=false`, a fresh `APP_KEY` stored in a secret manager and backed up.
2. Strong `DB_PASSWORD`, Redis `requirepass`, neither reachable from the internet.
3. `SESSION_SECURE_COOKIE=true`, `APP_URL=https://…`.
4. `composer install --no-dev --optimize-autoloader`, `php artisan migrate --force`,
   `php artisan filament:assets`, `php artisan optimize`.
5. Queue worker: `php artisan queue:work redis --tries=3 --max-time=3600` (supervised, ≥ 2 processes).
6. Scheduler: cron `* * * * * php artisan schedule:run`.
7. Create the first administrator: `php artisan lovmi:admin:create`.
8. Restrict `/admin` (VPN or IP allow-list) in addition to the login (2FA is optional; enable it at least for super administrators).
9. Switch the bot to the webhook — only after stopping every poller:
   `php artisan telegram:webhook info` → `php artisan telegram:webhook set --url=https://your-host`.
10. `php artisan telegram:setup --descriptions`.
11. Monitoring: `GET /health`, `php artisan lovmi:health --telegram`, `failed_jobs`, log shipping.
12. Daily `pg_dump` backups, restore tested.
13. Legal: reviewed Privacy Policy and Terms, operator details, support contact
    (`LOVMI_SUPPORT_CONTACT`).

## Nginx

`docker/nginx/default.conf` is the base server block; add TLS (certbot or a load balancer),
HSTS, and a rate limit for `/admin/login`.

## Scaling notes

Measured locally with 50,000 synthetic members (see TESTING.md): discovery ≈ 50 ms per card and it
grows with the number of eligible candidates because ranking sorts them. First steps when that
matters: a pre-filter on recent activity, a bounding-box/geo index (PostGIS or earthdistance),
caching a short candidate queue per member. Webhook processing is already asynchronous; add queue
workers as volume grows (per-member ordering is protected by a lock).

## Rollback

Deploy previous release, `php artisan migrate:rollback` only for the migration being reverted,
`php artisan telegram:webhook info` to confirm the bot still points at a live URL.
