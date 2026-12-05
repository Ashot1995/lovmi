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
                       lovmi:admin:create, lovmi:payments, lovmi:loadtest
  Monetization/        Telegram Stars: orders, payment inbox/processor, subscriptions, refunds, balances,
                       boosts, undo, ads, reconciliation, feature switches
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
(like nudges, matches, purchases, moderation decisions) goes through the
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

**6. No in-bot chat.** Lovmi is a matchmaking service, not a messenger. When two people like each
other, both receive the other's photo, name and Telegram contact — a public @username (t.me link) or,
without a username, a tg://user link if the person's privacy settings allow it — and talk directly
on Telegram. Contact details are released only for an active mutual match, only with consent given
at registration (or before browsing, for members who joined earlier), never a phone number, and never
across a block, ban or deletion (`App\Services\TelegramContact`, `MatchService::partnerFor`).

**7. Moderation is always explicit.** Every restriction is a `moderation_actions` row, an
`audit_logs` row and a notification to the member with the reason and an appeal button.

**8. Admins are a separate population.** `admin_users` with their own guard; members never
authenticate against the web application at all.

**9. Analytics are counters.** `metric_counters(day, metric, value)` holds aggregates only (written
by `App\Services\Metrics`, read with SQL when needed). The dashboard is computed from the
operational tables.

**10. Monetisation is switched off until the operator opens it.** Feature switches live in the
`feature_flags` table (admin → Monetization → Feature switches, or `lovmi:payments`). See MONETIZATION.md.

## Configuration

`config/lovmi.php` (limits, discovery weights, retention, rate limits, monetisation defaults),
`config/telegram.php`. The integers whitelisted in `App\Services\Settings::EDITABLE` can be
overridden at runtime from the admin panel through `app_settings`; feature switches are in `feature_flags`.

## Scheduler

`routes/console.php`: suspension expiry (5 min), payment retries / subscription expiry / renewal-stop
retries (5 min), re-queue of stuck notifications (10 min), Star transaction reconciliation (daily
04:10), retention pruning (daily), re-engagement messages (daily, `App\Services\Reengagement`), failed-job pruning. None of them is involved in the
like limit; suspension expiry is also applied lazily on the member's next update.


## Monetisation (app/Monetization)

| Class | Responsibility |
|---|---|
| `Features` | runtime switches (feature_flags), access modes, `paymentsOpen()` / `checkoutAllowed()` |
| `Membership` | Premium status computed from subscriptions on every check (12 h grace for renewals) |
| `Catalog`, `OrderService`, `InvoicePayload` | products, versioned prices, orders, HMAC-signed payloads |
| `PaymentProcessor` | pre-checkout validation, inbox-first payment processing, refunds and subscription updates from Telegram, retries |
| `SubscriptionService`, `RefundService`, `Reconciliation` | renewals/expiry/cancellation/complimentary grants; refunds; getStarTransactions reconciliation |
| `Balances`, `BoostService`, `UndoService`, `AdService` | purchased balances (locked, ledgered), boosts, undo, sponsored cards |
| `FinancialAudit` | append-only financial audit trail |

Likes: Premium likes and purchased likes are counted in separate columns, so the free 20-like
counter and its database constraint are untouched. Lock order in `LikeService` is unchanged (pair
advisory lock → members FOR SHARE → usage row FOR UPDATE → balance row FOR UPDATE).

## Registration funnel

`App\Services\RegistrationTracker` records registration progress: `presented()` from
`StartHandler` (the welcome message) and `RegistrationFlow::prompt()` (every question, when it is
sent, not when it is answered), `activity()` on every registration answer or button, `completed()`
from `ProfileService::publish()`, `ended()` on cancel, restart, under-18 lock and account deletion (by the member or an admin; not when
the system prunes an abandoned registration, which stays "abandoned").
Members are never tracked. Tracking errors are reported and swallowed, so they never break
registration. The admin page `Records → Registration funnel` (`App\Filament\Pages\RegistrationFunnel`,
stats in `App\Filament\Support\RegistrationFunnelStats`) needs `dashboard.view` for the aggregates
and `users.view` for the list of registrations. Date, language and country filters are a page form
(available with `dashboard.view`) applied to the figures and the list. The steps come from `RegistrationFlow::STEPS`, with
`welcome` in front.

## Photos

Photos are optional (`ProfileService::missingRequirements` no longer lists them; `profiles_complete_check`
no longer requires `photos_count >= 1`, migration 2026_12_02_000001). `Context::sendCard()` sends a profile card
with its main photo or `DefaultAvatar`; `PhotoBrowser` adds the ⬅️ · n/N · ➡️ row and changes the card's photo in
place. The photo step offers "📷 Add photo" (instructions) and "Skip" (recorded on the funnel visit as
`skipped`). Members add, replace, remove (the last one too), reorder and choose the main photo in
👤 My profile → 📷 Photos.
