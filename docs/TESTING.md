# Testing

## Running

```bash
createdb lovmi_test          # once
php artisan test             # everything
php artisan test tests/Feature/ConcurrencyTest.php
```

Tests use their own PostgreSQL database (`lovmi_test`, from `phpunit.xml`; override with
`DB_DATABASE=…`), a fake Bot API host (`https://telegram.test`, `Http::preventStrayRequests()`), the
array cache and a synchronous queue. **No test talks to Telegram or to any real person.** Test data
is synthetic (`TesterA`, `test_user_1`, ids above 5,000,000,000).

## Latest result

Run on 2026-11-29, macOS arm64, PHP 8.5.7, PostgreSQL 17.12:

| | |
|---|---|
| Tests | **265** |
| Passed | 265 |
| Failed | 0 |
| Skipped | 0 |
| Assertions | 5,282 |
| Duration | ~54 s |

## What is covered

| Area | File(s) | Highlights |
|---|---|---|
| Registration | `Bot/RegistrationTest` | full journey, resume after restart, back/cancel/restart, consent records, under-18 declaration and birth date (incl. the day before the 18th birthday), invalid dates/names/bios, photo rules (type, size, duplicates, max 6), location coarsening, live location refused, DB-level 18+ constraint |
| Discovery | `Bot/DiscoveryTest` | card content and buttons, no private data in payloads, 16 exclusion rules, block both ways, liked, matched, skip cool-down, no duplicates, empty state, ranking (admirers, proximity, exposure), distance privacy, hidden members |
| Daily like limit | `Bot/LikeLimitTest` | first like, exactly 20, 21st refused, duplicates, repeated callbacks, duplicate update ids, skips/photo views/received likes/matches free, failed transaction rolls back, reset at 00:00 UTC without any scheduler, configurable timezone, browsing after the limit, removed likes not refunded, delete + re-register keeps the count, referrals do not raise it, DB constraints |
| Concurrency | `ConcurrencyTest` | **real forked processes** with their own DB connections, released at the same instant, committed data: 40 simultaneous likes → exactly 20; 15 simultaneous likes at 18 used → exactly 2; 12 identical likes → 1; 6 rounds of simultaneous mutual likes → exactly one match and one notification each; 25 members liking one profile → all succeed; account deletion racing a block, a report and a chat message (8 rounds) → no deadlock; 2 simultaneous reports at the auto-hold threshold → profile held (5 rounds); re-registration racing a ban of the old account → new account banned (8 rounds; see the note in REVIEW_REPORT 5-01) |
| Matches & Telegram contact | `Bot/MatchTest`, `Bot/TelegramContactTest` | one-sided vs mutual, duplicate prevention, notification dedupe, match notification with photo/@username/one Telegram button, link fallback, no contact before a match, consent required, no contact across block/ban/third party, internal chat removed, rate limit, link/handle/phone filter, text only, encrypted at rest, contact sharing with consent, received likes |
| Safety & privacy | `Bot/SafetyAndPrivacyTest` | reports (categories, priority, dedupe, rate limit, auto-hold), blocking everywhere, ban/suspend/appeal flows, warnings, hiding, deletion (what is removed), retention purge, data export contents, notification preferences, quiet hours, bot blocked by member, settings validation, language switching, photo management |
| Telegram integration | `Bot/TelegramIntegrationTest` | valid/invalid/unsupported updates, duplicates, all 14 commands, webhook secret (missing/wrong/unset), async webhook + exactly-once processing, malformed bodies, handler failures, API errors and network failures without token leakage, log redaction, 429 `retry_after`, 5xx retry, 403 blocked, per-member flood limit, health endpoint, polling refuses a webhook or a wrong bot, offset confirmation, `setMyCommands` in 4 scopes |
| Referrals | `Bot/ReferralTest` | deep link, full funnel, self-referral, repeat/existing accounts, malformed codes, delete + rejoin, DB constraints |
| Review regressions | `Bot/ReviewRegressionTest`, `Admin/ReviewRegressionAdminTest` | one test per accepted review finding (see REVIEW_REPORT.md) |
| Admin | `Admin/*` | login, wrong password, throttling, mandatory 2FA set-up, TOTP challenge, inactive admins, role matrix over every page, analyst sees no personal data, dashboard numbers, member search/filters, every moderation action incl. audit rows, reports, review queue, appeals, read-only history/audit, admin management, settings, photo proxy |
| Localization | `Unit/LocalizationTest` | identical keys in hy/ru/en, identical placeholders and `<b>` markup, correct script, every key used in code exists, enum-driven keys, unique menu labels, fallback, Telegram length limits, Unicode escaping |
| Units | `Unit/ContentFilterTest` | name/bio/contact filters, geo maths, identity hash, callback length guard |

### Proving the concurrency tests can fail

Deletion race: with the old full unique constraint on `users.telegram_id`, the deletion race test
reproduced a real PostgreSQL deadlock (`40P01`) in round 2; with the partial unique index it passes.

With the `FOR UPDATE` row lock removed from `DailyLikeAllowance::lock()`, the 40-likes test produced
**40** likes and the near-limit test **12** instead of 2. With the lock restored both pass. (The
guarded `UPDATE … WHERE used < quota` and the `CHECK` were added afterwards as further layers.)

## Not covered by automated tests

- CSRF and session expiry are configuration-checked, not exercised (Laravel disables CSRF in tests).
- Docker images (Docker is not installed on the development machine).
- Real Telegram behaviour (see the end-to-end section of IMPLEMENTATION_STATUS.md).
- Notification delivery through a real Redis queue worker (tests run the queue synchronously).

## Load test

`php artisan lovmi:loadtest --members=50000` (refuses to run unless the database name ends in
`_load`). It generates synthetic members with SQL (no Telegram ids), then times discovery and likes.

Result on 2026-11-29 (same machine, warm cache, 50,000 members all in Armenia, ~55 km spread):

| Operation | Calls | avg | p50 | p95 | p99 | max |
|---|---|---|---|---|---|---|
| `DiscoveryService::next()` | 300 | 55.4 ms | 51.5 | 108.7 | 122.1 | 123.6 |
| `LikeService::like()` | 300 | 7.9 ms | 8.4 | 10.2 | 11.3 | 22.4 |
| 200 × browse + skip, one member | 1 | 10.1 s total (~50 ms each) | | | | |

**Observed bottleneck:** discovery scores every eligible profile in the country on each card
(a bitmap scan of ~18k profiles plus a hash join on `user_preferences`, then a sort for `LIMIT 1`).
Cost grows roughly linearly with members per country — extrapolated, not measured, ~0.5 s per card
at 500k. The bounding-box predicate added in review pass 1 brought **no measurable gain** on this
data set because the synthetic members span only about the default search radius. Next steps when
needed: a short per-member candidate queue (fetch 20–50 at once), PostGIS/earthdistance index,
pre-filtering by recent activity.

These numbers are from one laptop with synthetic data; they are not a capacity claim.
