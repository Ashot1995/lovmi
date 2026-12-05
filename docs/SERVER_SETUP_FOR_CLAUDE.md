# Server setup runbook (for Claude Code running on the production server)

This file tells a Claude Code session on a fresh Linux server, step by step, how to install and
start Lovmi in production. Read it completely before starting. Read docs/DEPLOYMENT.md, docs/SECURITY.md
and docs/MONETIZATION.md too.

## 0. Rules (do not skip)

- **Ask the owner before every outward-facing step.** That covers switching the webhook, setting the bot
  descriptions, opening firewall ports, and anything that touches payments.
- **Secrets never go into git, chat or logs.** The bot token, `APP_KEY`, database and Redis
  passwords live only in `/var/www/lovmi/shared/.env` (mode 600). Ask the owner to type the bot token
  into the file themselves (for example `sudo nano`), or to paste it through a secure prompt. Never echo it back.
- **Only one receiver per bot.** Before setting the webhook, confirm with the owner that no
  `telegram:poll` process is running anywhere (their laptop included).
  `php artisan telegram:webhook info` must show no other URL, or the owner must approve the replacement.
- **Payments stay OFF.** Do not enable the `payments` feature switch or activate products. The
  owner does that later in the admin panel, after the legal review and a test-environment rehearsal
  (docs/MONETIZATION.md → Activation).
- Do not delete existing databases, volumes or users' data. Do not run `migrate:fresh`, `db:wipe` or
  `migrate:rollback` on production.
- Do not create the administrator password yourself. `lovmi:admin:create` asks for it interactively,
  so the owner types it.

## 1. What the owner must provide first

| Item | Example | Notes |
|---|---|---|
| Server | Ubuntu 24.04 LTS, 2 vCPU, 2–4 GB RAM, 40 GB disk | root or sudo access |
| Domain with DNS A/AAAA record to the server | `lovmi.example.com` | needed for HTTPS (Telegram webhooks require HTTPS) |
| Bot token from @BotFather for @Lovmi_bot | — | typed by the owner into `.env` |
| Support contact | `@lovmi_support` | `LOVMI_SUPPORT_CONTACT`, `LOVMI_PAYMENT_SUPPORT_CONTACT` |
| Admin e-mail | — | for `lovmi:admin:create` and certbot |
| IP addresses allowed to open `/admin` (optional, recommended) | — | Nginx allow-list |

## 2. System packages

```bash
sudo apt update && sudo apt -y upgrade
sudo apt -y install software-properties-common ca-certificates curl git unzip ufw nginx redis-server certbot python3-certbot-nginx
sudo add-apt-repository -y ppa:ondrej/php
sudo apt update
sudo apt -y install php8.5-fpm php8.5-cli php8.5-pgsql php8.5-intl php8.5-mbstring php8.5-bcmath php8.5-zip php8.5-xml php8.5-curl php8.5-gd php8.5-opcache
# PostgreSQL 17 from the official repository
sudo install -d /usr/share/postgresql-common/pgdg
sudo curl -fsSo /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc https://www.postgresql.org/media/keys/ACCC4CF8.asc
echo "deb [signed-by=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc] https://apt.postgresql.org/pub/repos/apt $(lsb_release -cs)-pgdg main" | sudo tee /etc/apt/sources.list.d/pgdg.list
sudo apt update && sudo apt -y install postgresql-17
# Composer
curl -sS https://getcomposer.org/installer | php && sudo mv composer.phar /usr/local/bin/composer
```

PHP ≥ 8.3 is required (developed and tested on 8.5). If 8.5 is not available, use 8.4 and replace
`8.5` in the package names and the PHP-FPM socket path below.

Check:

```bash
php -v && composer -V && psql --version && redis-cli ping
```

## 3. Firewall

Open only SSH and HTTP(S). PostgreSQL and Redis must listen on localhost only (the Ubuntu default).

```bash
sudo ufw allow OpenSSH && sudo ufw allow 'Nginx Full' && sudo ufw --force enable
```

## 4. Database and Redis

```bash
DBPASS=$(openssl rand -hex 24)
sudo -u postgres psql -c "CREATE USER lovmi WITH PASSWORD '$DBPASS';"
sudo -u postgres psql -c "CREATE DATABASE lovmi OWNER lovmi;"
echo "Put this into DB_PASSWORD in .env: $DBPASS"   # write it to .env directly; do not print it in chat
```

Redis: set a password. In `/etc/redis/redis.conf`, set `requirepass <random>` and keep `bind 127.0.0.1 -::1`.
Then run `sudo systemctl restart redis-server`.

## 5. Code

```bash
sudo mkdir -p /var/www/lovmi && sudo chown $USER:www-data /var/www/lovmi
git clone git@github.com:Ashot1995/lovmi.git /var/www/lovmi/app   # or https:// with a deploy key / token from the owner
cd /var/www/lovmi/app
composer install --no-dev --optimize-autoloader
```

The production code is the `main` branch. Check the commit with `git log -1`.

## 6. Environment file

```bash
mkdir -p /var/www/lovmi/shared
cp .env.example /var/www/lovmi/shared/.env
ln -s /var/www/lovmi/shared/.env .env
chmod 600 /var/www/lovmi/shared/.env   # step 7 gives www-data read access (640)
php artisan key:generate --force
```

Edit `/var/www/lovmi/shared/.env`:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://lovmi.example.com
LOG_LEVEL=warning
DB_HOST=127.0.0.1
DB_DATABASE=lovmi
DB_USERNAME=lovmi
DB_PASSWORD=<from step 4>
REDIS_PASSWORD=<from step 4>
REDIS_DB=0
REDIS_CACHE_DB=1
SESSION_SECURE_COOKIE=true
TRUSTED_PROXIES=127.0.0.1
TELEGRAM_BOT_USERNAME=Lovmi_bot
TELEGRAM_BOT_TOKEN=<owner types it>
TELEGRAM_WEBHOOK_SECRET=<php -r "echo bin2hex(random_bytes(24));">
TELEGRAM_TEST_ENVIRONMENT=false
LOVMI_SUPPORT_CONTACT=@...
LOVMI_PAYMENT_SUPPORT_CONTACT=@...
LOVMI_DAILY_LIKE_LIMIT=20
LOVMI_LIKE_RESET_TIMEZONE=UTC
```

`LOVMI_DAILY_LIKE_LIMIT` must stay ≤ 20; a database constraint enforces this anyway. Back up
`APP_KEY` in the owner's password manager. Losing it makes encrypted sessions and data unreadable.

## 7. Build and migrate

```bash
cd /var/www/lovmi/app
sudo chown -R www-data:www-data storage bootstrap/cache && sudo chmod -R ug+rwX storage bootstrap/cache
sudo chgrp www-data /var/www/lovmi/shared/.env && sudo chmod 640 /var/www/lovmi/shared/.env
sudo -u www-data php artisan migrate --force
sudo -u www-data php artisan filament:assets
sudo -u www-data php artisan optimize
sudo -u www-data php artisan lovmi:health
```

**Run every artisan command as `www-data` from now on** (`sudo -u www-data php artisan …`).
Otherwise the first command that logs on a given day creates `storage/logs/laravel-YYYY-MM-DD.log`
owned by your user. PHP-FPM, the queue workers and the scheduler (all `www-data`) then cannot write
to it and requests fail.
`filament:assets` writes into `public/`; if it complains, run `sudo chown -R www-data:www-data public`.

`lovmi:health` must report the database, Redis and queue as OK.

## 8. PHP-FPM and Nginx

`/etc/nginx/sites-available/lovmi` (based on `docker/nginx/default.conf`):

```nginx
limit_req_zone $binary_remote_addr zone=lovmi_login:10m rate=10r/m;

server {
    listen 80;
    server_name lovmi.example.com;
    root /var/www/lovmi/app/public;
    index index.php;
    server_tokens off;
    client_max_body_size 2m;

    add_header X-Frame-Options "DENY" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Referrer-Policy "same-origin" always;

    location = /admin/login { limit_req zone=lovmi_login burst=5 nodelay; try_files $uri /index.php?$query_string; }
    # Optional allow-list for the admin panel:
    # location ^~ /admin { allow 203.0.113.10; deny all; try_files $uri /index.php?$query_string; }

    location / { try_files $uri $uri/ /index.php?$query_string; }

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.5-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
    }

    location ~ /\.(?!well-known) { deny all; }
}
```

```bash
sudo ln -s /etc/nginx/sites-available/lovmi /etc/nginx/sites-enabled/lovmi
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t && sudo systemctl reload nginx
sudo certbot --nginx -d lovmi.example.com --redirect -m <owner e-mail> --agree-tos -n   # ask the owner before accepting the terms
curl -fsS https://lovmi.example.com/health
```

After certbot, add `add_header Strict-Transport-Security "max-age=31536000" always;` to the HTTPS
server block and reload Nginx.

## 9. Queue workers and scheduler (systemd)

`/etc/systemd/system/lovmi-queue@.service`:

```ini
[Unit]
Description=Lovmi queue worker %i
After=network.target postgresql.service redis-server.service

[Service]
User=www-data
WorkingDirectory=/var/www/lovmi/app
ExecStart=/usr/bin/php artisan queue:work redis --tries=3 --max-time=3600 --sleep=1
Restart=always
RestartSec=3
KillSignal=SIGTERM
TimeoutStopSec=40

[Install]
WantedBy=multi-user.target
```

`/etc/systemd/system/lovmi-scheduler.service`:

```ini
[Unit]
Description=Lovmi scheduler
After=network.target postgresql.service redis-server.service

[Service]
User=www-data
WorkingDirectory=/var/www/lovmi/app
ExecStart=/usr/bin/php artisan schedule:work
Restart=always

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now lovmi-queue@1 lovmi-queue@2 lovmi-scheduler
systemctl status lovmi-queue@1 lovmi-scheduler --no-pager
```

The scheduled tasks are in `routes/console.php`:

- suspensions: every 5 minutes;
- notifications: every 10 minutes;
- payments sweeper: every 5 minutes;
- reconcile: 04:10;
- prune: 03:30;
- reminders (re-engagement messages): 15:00;
- failed-job prune: daily.

**Never** run `telegram:poll` on the server. The webhook replaces it.

## 10. First administrator

The owner runs this and types the password; Claude must not choose it:

```bash
cd /var/www/lovmi/app && sudo -u www-data php artisan lovmi:admin:create
```

The owner then signs in at `https://lovmi.example.com/admin` with email and password. Two-factor
authentication is optional (Profile → Authenticator app); recommended for super administrators.

## 11. Connect the bot (ask the owner first)

```bash
sudo -u www-data php artisan lovmi:health --telegram          # getMe must return @Lovmi_bot
sudo -u www-data php artisan telegram:webhook info             # shows the current webhook (should be empty)
sudo -u www-data php artisan telegram:webhook set --url=https://lovmi.example.com   # asks for confirmation
sudo -u www-data php artisan telegram:webhook info             # check: URL set, 0 pending errors, allowed_updates include pre_checkout_query and subscription
sudo -u www-data php artisan telegram:setup --descriptions     # commands and descriptions in en/ru/hy
```

The webhook endpoint is `POST /telegram/webhook`, protected by `TELEGRAM_WEBHOOK_SECRET`.

## 12. Smoke test (with the owner's Telegram account)

1. `/start` → choose a language → consent → full registration. The new `contact` step must
   recognise the owner's @username.
2. `/search` shows profiles (production starts empty, so this may say there are no profiles yet).
3. `/premium` shows that purchases are not available, because payments are off. That is expected.
4. Open the admin panel: the Dashboard and Members load. Monetization → Feature switches shows
   `payments` disabled.
5. `tail -f storage/logs/laravel-*.log` shows no errors; `sudo -u www-data php artisan queue:failed` is empty.

## 12a. Opening Premium (only with the owner's explicit approval)

Payments start closed. When the owner approves:

1. Set `LOVMI_PAYMENT_SUPPORT_CONTACT` in `.env` and run `sudo -u www-data php artisan optimize`.
2. If the bot was started before this version, restart the receiver so Telegram sends
   `pre_checkout_query` and `subscription`: `sudo -u www-data php artisan telegram:webhook set --url=…`
   (webhook), or restart the `telegram:poll` service (polling).
3. Run `sudo -u www-data php artisan lovmi:payments check`. Every row must say OK.
4. Run `sudo -u www-data php artisan lovmi:payments open-premium`. It asks for confirmation.
5. The owner makes the first real purchase from their own Telegram account; Claude never pays.
6. Watch Admin → Monetization → Payments and Payment events. To stop immediately, run
   `sudo -u www-data php artisan lovmi:payments close`, or switch on the emergency stop in the panel.

## 13. Backups and monitoring

```bash
sudo mkdir -p /var/backups/lovmi && sudo chown postgres /var/backups/lovmi
echo '15 2 * * * postgres pg_dump -Fc lovmi > /var/backups/lovmi/lovmi-$(date +\%F).dump && find /var/backups/lovmi -mtime +14 -delete' | sudo tee /etc/cron.d/lovmi-backup
```

Test one restore into a scratch database (`createdb lovmi_restore_test && pg_restore -d lovmi_restore_test …`)
and drop it afterwards. Ask the owner where to copy the backups off the server.

Monitor:

- `GET /health`
- `sudo -u www-data php artisan lovmi:health --telegram`
- `sudo -u www-data php artisan queue:failed`
- Admin → Monetization → Payment events (`unmatched`/`failed`), once payments are on.
- Admin → Audit log: `admin.login_failed` spikes and unexpected `admin.login` entries. Two-factor is
  optional, so a password alone signs in; also confirm the nginx `limit_req` on `/admin/login` is active.

## 14. Updating later

```bash
cd /var/www/lovmi/app
sudo -u www-data php artisan down --retry=30
git pull --ff-only origin main
composer install --no-dev --optimize-autoloader
sudo -u www-data php artisan migrate --force
sudo -u www-data php artisan filament:assets
sudo -u www-data php artisan optimize
sudo -u www-data php artisan up
sudo systemctl restart lovmi-queue@1 lovmi-queue@2 lovmi-scheduler
sudo -u www-data php artisan telegram:webhook info
```

Re-run `telegram:webhook set` only when `allowed_updates` changed (the info output shows them).
Rollback: check out the previous commit and run `composer install` and `sudo -u www-data php artisan optimize`. Roll a
migration back only if the owner explicitly approves.

## 15. What is still the owner's decision

- The legal review: Privacy Policy, Terms, purchase terms, operator identity
  (docs/PRIVACY.md, docs/MONETIZATION.md).
- Native-speaker review of the Russian and Armenian texts.
- Payments activation: a test-environment rehearsal first, then the prices, then the `payments` switch.
- Whether to restrict `/admin` to an IP allow-list or VPN.
