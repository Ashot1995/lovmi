# Database

PostgreSQL 17. Migrations: `database/migrations/2026_11_28_00000{1..5}_*.php` (core) and
`2026_11_29_00000{1..8}_*.php` (monetisation, chat removal, review hardening, indexes).
`notification_preferences.messages` is a vestigial column from the removed chat (no longer read).
All identifiers are `BIGINT`; Telegram ids are `BIGINT` (they can use up to 52 bits). No floats are
used for identifiers. Coordinates are `NUMERIC(5,2)` / `NUMERIC(6,2)` — deliberately coarse.

## Entity relationship diagram

```mermaid
erDiagram
    users ||--o| profiles : has
    users ||--o| user_preferences : has
    users ||--o| notification_preferences : has
    users ||--o| conversation_states : has
    users ||--o{ legal_consents : accepted
    profiles ||--o{ profile_photos : has
    cities ||--o{ profiles : located_in
    users ||--o{ likes : "liker / liked"
    users ||--o{ profile_skips : "skipper / skipped"
    users ||--o{ blocks : "blocker / blocked"
    users ||--o{ matches : "low / high"
    users ||--o{ reports : "reporter / reported"
    users ||--o{ moderation_actions : target
    users ||--o{ appeals : files
    users ||--o{ referrals : "referrer / referred"
    users ||--o{ notifications : receives
    users ||--o{ account_deletion_requests : requested
    admin_users }o--o{ roles : admin_user_role
    roles }o--o{ permissions : permission_role
    admin_users ||--o{ moderation_actions : performed
    admin_users ||--o{ audit_logs : wrote
    admin_users ||--o{ reports : "assigned / resolved"
    reports ||--o{ moderation_actions : caused
```

`daily_like_usage`, `banned_identities`, `telegram_updates`, `app_settings`, `metric_counters` and
`cities` are deliberately not linked to `users` by foreign key (see below).

## Tables

| Table | Purpose | Notable constraints |
|---|---|---|
| `users` | Telegram member account | `telegram_id` partial unique index (`WHERE telegram_id IS NOT NULL`, null after deletion — partial so clearing it never takes a key-level lock); `public_id`, `referral_code` unique; status CHECK |
| `profiles` | Public profile, one per user | `user_id` unique; `age_years` + `age_set_on` (entered age, 18–100; current age = age_years + full years since age_set_on) or, for profiles created before 2026-11-29, `birth_date` (CHECK ≥ 18 years before publication); CHECK complete ⇒ name, age or birth date, gender, country (a photo is optional since 2026-12-02); CHECK bio ≤ 500; lat/lng ranges |
| `profile_photos` | Telegram `file_id`s | unique `(profile_id, file_unique_id)`; position 0–5 |
| `user_preferences` | Who to discover | CHECK 18 ≤ min ≤ max ≤ 99; distance 1–20000 or null |
| `notification_preferences` | Switches, quiet hours, time zone | CHECK quiet hours valid |
| `conversation_states` | Durable bot dialogue state | `user_id` unique |
| `legal_consents` | Terms / privacy / 18+ acceptance | unique `(user_id, document, version)` |
| `likes` | A liked B | unique `(liker_id, liked_id)`; CHECK not self |
| `profile_skips` | Skip with timestamp for the cool-down | unique pair |
| `daily_like_usage` | **The like limit** | unique `(identity_hash, usage_date)`; CHECK `0 ≤ used ≤ quota` |
| `matches` | Mutual like | unique `(user_low_id, user_high_id)`; CHECK `low < high` |
| `blocks` | A blocked B | unique pair; CHECK not self |
| `reports` | Safety reports | category/status CHECK; partial unique index: one open report per reporter+target |
| `moderation_actions` | Every decision | action CHECK |
| `appeals` | Member appeals | partial unique index: one pending per user |
| `banned_identities` | Ban by identity hash | unique hash |
| `referrals` | Funnel timestamps | `referred_user_id` unique; CHECK not self |
| `notifications` | Outbox | `dedupe_key` unique |
| `telegram_updates` | Update ledger | primary key = Telegram `update_id` |
| `account_deletion_requests` | Deletion record + purge date | |
| `admin_users`, `roles`, `permissions`, pivots | Admin RBAC | |
| `audit_logs` | Admin actions and sensitive reads | |
| `app_settings` | Runtime overrides | key whitelist in code |
| `metric_counters` | Daily aggregate counters | unique `(day, metric)` |
| `cities` | Reference data (26 Armenian cities, 3 languages) | |
| `sessions`, `cache`, `jobs`, `failed_jobs` | Laravel infrastructure | |

## Why some tables have no foreign key to `users`

- `daily_like_usage` and `banned_identities` are keyed by `identity_hash` on purpose: they must
  outlive the account row's personal data (limit and ban evasion).
- `telegram_updates` is an idempotency ledger and holds no member reference at all.

## Deletion rules

Member-owned rows cascade from `users` / `profiles`. On account deletion the `users` row itself is
kept but anonymised (see PRIVACY.md), so `reports.reported_user_id` and `moderation_actions` stay
consistent. `reports.reporter_id` is set to null. Admin references use `ON DELETE SET NULL`.

## Indexes worth knowing

- `profiles (country_code, gender, birth_date)`, `(latitude, longitude)`, `(country_code, city_key)` — discovery filters.
- `users (status, last_active_at)` — activity metrics and reminders.
- `likes (liked_id, created_at)` — "who liked me".
- `reports (status, priority, created_at)` — moderation queue order.
- `notifications (status, created_at)` — stuck-notification sweep.

## Seeders and factories

`DatabaseSeeder` creates synthetic members and **throws outside `local`/`testing`**. Synthetic rows
have no `telegram_id`, so they can never be contacted. Roles, permissions and cities are reference
data and are inserted by migration 5.


## Monetisation tables (migrations 2026_11_29_000001/2, additive)

| Table | Purpose | Notable constraints |
|---|---|---|
| `feature_flags` | runtime switches (mode per feature) | key primary |
| `products`, `product_prices` | catalogue; prices are versioned rows | kind CHECK; stars 1–100000 |
| `payment_orders` | an order at a fixed price, referenced by a signed invoice payload | public_id unique; status CHECK |
| `payment_events` | inbox of Telegram payment/refund events, written before processing | event_key unique (per charge) |
| `payments` | one row per Telegram charge | `telegram_payment_charge_id` UNIQUE; currency = 'XTR'; refunded ≤ stars |
| `refunds` | one per refunded payment, with what was taken back | payment_id unique |
| `subscriptions` | Stars and complimentary Premium periods | first charge id unique; status/source CHECK |
| `balances`, `balance_ledger` | purchased/granted units per identity, with an append-only ledger | amount ≥ 0; ledger idempotency key unique |
| `boosts` | boost windows and impressions | |
| `ad_campaigns`, `ad_impressions` | sponsored cards; frequency and impression caps | status/kind CHECK; impression public_id unique |
| `financial_audit_logs` | every financial or monetisation-configuration action | |

New columns: `daily_like_usage.premium_used / extra_used / super_used / undo_used / profiles_viewed`
(the free counter `used` and its `quota BETWEEN 1 AND 20` check are unchanged), `likes.is_super`,
`users.last_skipped_user_id / last_skipped_at`, `profiles.height_cm / intention / languages /
interests` (GIN indexes), `user_preferences.filter_*`; `legal_consents.document` now also allows
`purchase_terms`.


## Telegram contact instead of chat (migration 2026_11_29_000003)

`conversations`, `conversation_messages` and `contact_shares` were dropped (they held only
undelivered message bodies and old consent records, which the privacy policy already treated as
transient). `users.contact_consent_at`, `users.contact_method` ('username' | 'link'),
`users.contact_checked_at` were added; `legal_consents.document` allows `contact_sharing`. Matches
and profiles were not changed. The `down()` method recreates the dropped tables (empty).

## Registration funnel (migration 2026_12_01_000001, additive)

| Table | Purpose | Notes |
|---|---|---|
| `registration_journeys` | one row per registration attempt: `source` (tracked / backfill), `locale`, `country_code`, `started_at`, `last_activity_at`, `current_step`, `current_step_presented_at`, `furthest_step_index`, `completed_at`, `ended_at`, `ended_reason` | `user_id` nullable, `ON DELETE SET NULL`; partial unique index `registration_journeys_one_open` (one open journey per account); CHECKs on `source` and `ended_reason` (cancelled, restarted, underage, deleted) |
| `registration_step_visits` | one row each time a step's question is shown: `step`, `step_index`, `presented_at`, `left_at`, `outcome` (advanced, back, completed, ended) | cascades with its journey; index `(step, presented_at)` |

No answers, names or Telegram data are stored. "Abandoned" is not stored: it is computed from
`last_activity_at` and the setting `registration.abandon_after_hours` (default 24 h), so changing the
threshold re-classifies existing journeys. A restart ends the attempt (`ended_reason = 'restarted'`) and
opens a new one at the language step; cancelling and beginning again also starts a new attempt. Each new
attempt records the attempt it continues (`continues_journey_id`) and the first attempt of the chain
(`root_journey_id`), when it is created (migration 2026_12_01_000002; existing rows derived from stored rows
only). The summary counts each person (chain) once, by their latest attempt within the filters; the links do
not depend on `user_id`, so purging the account row does not change past figures. The step table counts
attempts. Rates use tracked registrations only. A registration first seen after the language step began
before tracking and is stored with `source = 'backfill'` (no invented earlier steps). The abandonment
threshold is at most 720 h and never longer than the 30-day prune of unfinished registrations (pruned ones
stay "abandoned").

Backfill (in the migration, `source = 'backfill'`): completed registrations (start = account
creation, completion = `registered_at`) and unfinished registrations that have a registration
conversation state (their current step). Their earlier steps, when each step was shown and the time
spent per step were never stored, so those columns stay NULL, no visits are created, and backfilled
rows are excluded from the per-step table. Abandoned registrations already pruned before
2026-12-01, and accounts that only saw the welcome message, cannot be recovered.

## Optional photos (migration 2026_12_02_000001, additive)

`profiles_complete_check` no longer requires `photos_count >= 1` (every other requirement is unchanged; no
profile or photo is modified). `registration_step_visits.skipped` (boolean, default false) marks "Skip" at the
photo step, so the funnel shows skipped photo steps separately from abandoned registrations. Rollback restores
the old rule and refuses while published profiles without a photo exist (PostgreSQL would reject every later
update of them, and the older code expects a photo); they must be resolved first. It changes no member data.

## 💌 Personal messages (migration 2026_12_02_000002, additive)

`likes.message` (varchar 300, nullable, CHECK 1–300 characters): the text sent with a 💌 like. One like per
pair, so at most one message per pair. It is deleted with the like (account deletion, block). Photos: at
most 3 are shown (`lovmi.profile.max_photos`); the database still allows the 6 that older profiles may have.

`reports.like_message` (migration 2026_12_02_000003, additive): the 💌 message the reported person had sent the
reporter, copied when the report is made, so it survives the like (e.g. after a block) and is never mixed
with or overwritten by the reporter's own description.


## Re-engagement (migration 2026_12_05_000001, additive)

`reengagement_campaigns`: one row per kind (`inactive_5`, `like`, `new_profiles`, `registration`,
`inactive_10`; CHECK on the key) with `enabled`, `threshold` (days, or hours for `registration`; 1–720) and
`texts` (jsonb: admin overrides per language; missing = the built-in translation), `updated_by_id`.
`notifications.clicked_at / returned_at / converted_at`: the button was tapped; the member used the bot within 7
days after the message; a registration was completed within 7 days after the registration nudge. Partial index
`notifications_awaiting_return` (user, sent) for the return check. The admin figures come from daily
`metric_counters` (`reengage_sent:<kind>`, `reengage_clicked:<kind>`, `reengage_returned:<kind>`,
`reengage_registered:registration`), which hold no member identifiers and outlive the 30-day notification prune.
The minimum gap between two automatic messages is the setting `reengagement.min_interval_days` (default 2).

Ongoing reminders (migration 2026_12_20_000001, additive): the key CHECK also allows `ongoing_likes`,
`ongoing_new_profiles` and `ongoing_discover` (rows without a threshold). Their `texts` hold two texts per
language: `en`, `ru`, `hy` and `en_2`, `ru_2`, `hy_2`. The schedule is the settings
`reengagement.ongoing_start_days` (default 14) and `reengagement.ongoing_repeat_days` (default 30) plus
`reengagement_ongoing_gaps_days` in config. New counter `reengage_failed:<kind>` (all kinds): Telegram refused
the message or the member has blocked the bot. `notifications.payload` of an ongoing reminder also carries
`step` and `variant`.
