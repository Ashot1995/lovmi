# Architecture

## Stack (as installed)

| Component | Version | Notes |
|---|---|---|
| PHP | 8.5 | `pcntl` needed for graceful polling shutdown and concurrency tests |
| Laravel | 13.44 | |
| Filament | 5.12 (Livewire 4) | admin panel, built-in TOTP two-factor |
| PostgreSQL | 17 | authoritative store for everything that matters |
| Redis | 8 (via `predis`) | queue, cache, locks, rate limits — never a source of truth |
| PHPUnit | 12 | tests run against a real PostgreSQL database |

## Layout

```
app/
  Telegram/            Bot API client, update pipeline, router, per-update Context, keyboards, card renderer
    Handlers/          One class per screen/flow (thin: validate ownership, call a service, render)
  Services/            Business logic. No Telegram types in here.
  Jobs/                ProcessTelegramUpdate (webhook), SendNotification (all outbound notifications)
  Console/Commands/    telegram:poll, telegram:setup, telegram:webhook, lovmi:health, lovmi:maintain,
                       lovmi:admin:create, lovmi:loadtest
  Http/                Webhook controller + secret middleware, health endpoint, admin photo proxy
  Filament/, Policies/ Admin panel
  Enums/, Models/      Backed enums mirror the CHECK constraints in the schema
lang/{en,ru,hy}/bot.php  Every user-facing string
```

## Request flow

```
Telegram ──getUpdates──▶ telegram:poll ─┐                       (local development)
Telegram ──HTTPS POST──▶ /telegram/webhook ─▶ queue ─┐          (production)
                                                     ▼
                              UpdateProcessor::ingest
   1. shape check                        2. INSERT telegram_updates ON CONFLICT DO NOTHING  ← dedupe
   3. private chat + human sender only   4. per-member lock (Redis) + rate limit
   5. UserResolver (find/create member)  6. Router::dispatch(Context)
                                                     ▼
                         Handler ──▶ Service (transaction) ──▶ NotificationService
                                                                    │ after commit
                                                                    ▼
                                                    queue: SendNotification ──▶ Bot API
```

Replies to the person who sent the update are sent inline. Anything addressed to *another* member
(like nudges, matches, relayed chat messages, moderation decisions) goes through the
`notifications` table and the queue, which gives idempotency, retries and rate-limit handling.

## Key decisions

**1. The daily like limit lives in one PostgreSQL row.** `daily_like_usage(identity_hash,
usage_date)` is created on demand and locked `FOR UPDATE` inside the like transaction, so all likes
by one identity for one day are serialised. The increment is a guarded SQL update
(`used = used + 1 WHERE used < LEAST(quota, limit)`), and a `CHECK (used <= quota)` backs it up.
The "day" is computed from the clock at request time in the configured timezone — there is no reset
job, so nothing can fail to run.

**2. The limit follows the person, not the profile.** `identity_hash` is an HMAC of the Telegram id
keyed with `APP_KEY`. It survives account deletion for the retention period, so deleting and
re-registering does not refill the allowance, and bans cannot be shed the same way.

**3. Matches use a canonical pair.** `matches(user_low_id < user_high_id)` with a unique constraint.
Every like takes a transaction-scoped advisory lock on the pair first, so two simultaneous mutual
likes see each other and exactly one of them creates the match.

**4. Conversation state is a database row.** `conversation_states` holds the current flow and step;
registration answers are written straight into draft `profiles`/`user_preferences` rows. Nothing is
kept in memory between updates, so a restart loses nothing.

**5. No internal ids leave the system.** Callback data references `users.public_id` /
`matches.public_id` (random 12-character strings). Photo actions use an index into the caller's own
photo list. Every handler re-validates that the caller may act on the referenced object.

**6. Chat is relayed and not archived.** A message is stored encrypted only until it has been
delivered, then deleted. A Telegram @username is revealed only by an explicit, confirmed action of
its owner, and only if they have a public username (numeric ids are never shared).

**7. Moderation is always explicit.** Every restriction is a `moderation_actions` row, an
`audit_logs` row and a notification to the member with the reason and an appeal button.

**8. Admins are a separate population.** `admin_users` with their own guard; members never
authenticate against the web application at all.

**9. Analytics are counters.** `metric_counters(day, metric, value)` holds aggregates only. The
dashboard is computed from the operational tables.

**10. Monetisation is absent, not hidden.** `config/lovmi.php → features` are all `false` and no
code path reads a price. See MONETIZATION.md.

## Configuration

`config/lovmi.php` (limits, discovery weights, retention, rate limits, feature flags),
`config/telegram.php`. Four integers can be overridden at runtime from the admin panel through
`app_settings` (whitelisted in `App\Services\Settings::EDITABLE`).

## Scheduler

`routes/console.php`: suspension expiry (5 min), re-queue of stuck notifications (10 min), retention
pruning (daily), optional reminders (daily), failed-job pruning. None of them is involved in the
like limit; suspension expiry is also applied lazily on the member's next update.
