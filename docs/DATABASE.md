# Database

PostgreSQL 17. Migrations: `database/migrations/2026_11_28_00000{1..5}_*.php`.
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
    matches ||--o| conversations : has
    conversations ||--o{ conversation_messages : contains
    matches ||--o{ contact_shares : consent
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
| `profiles` | Public profile, one per user | `user_id` unique; CHECK birth date ≥ 18 years before publication (`published_at`); CHECK complete ⇒ name, birth date, gender, country, ≥1 photo; CHECK bio ≤ 500; lat/lng ranges |
| `profile_photos` | Telegram `file_id`s | unique `(profile_id, file_unique_id)`; position 0–5 |
| `user_preferences` | Who to discover | CHECK 18 ≤ min ≤ max ≤ 99; distance 1–20000 or null |
| `notification_preferences` | Switches, quiet hours, time zone | CHECK quiet hours valid |
| `conversation_states` | Durable bot dialogue state | `user_id` unique |
| `legal_consents` | Terms / privacy / 18+ acceptance | unique `(user_id, document, version)` |
| `likes` | A liked B | unique `(liker_id, liked_id)`; CHECK not self |
| `profile_skips` | Skip with timestamp for the cool-down | unique pair |
| `daily_like_usage` | **The like limit** | unique `(identity_hash, usage_date)`; CHECK `0 ≤ used ≤ quota` |
| `matches` | Mutual like | unique `(user_low_id, user_high_id)`; CHECK `low < high` |
| `conversations` / `conversation_messages` | Relay buffer | body encrypted; rows deleted on delivery |
| `contact_shares` | Consent to reveal @username | unique `(match_id, user_id)` |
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
