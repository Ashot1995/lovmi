# Lovmi — full project audit (2026-11-29)

Detailed per-finding log: REVIEW_REPORT.md → "Round 3". This file is the summary report.

## 1. Initial condition (baseline)

| Check | Result |
|---|---|
| Git | clean, `870b128` (main = origin/main) |
| Tests (`DB_DATABASE=lovmi_test3 php artisan test`) | 418 passed, 0 failed, 8,471 assertions |
| `composer audit` | no advisories |
| Code style (`vendor/bin/pint --test`) | **failed**: 61 files |
| Static analysis | none installed |
| Production server | SSH key login refused for every user tried; not audited from inside (see §12) |

## 2. Findings by severity (57 confirmed across 6 passes + 1 accepted)

- **Critical: 0. High: 0.**
- **Medium (pass 5):** a ban did not stop Premium auto-renewal, so a banned member kept being charged.
- **Medium / low-medium (functional, privacy):**
  - a reported profile came back to the reporter;
  - re-registration escaped an automatic hold;
  - a reported liker was still offered in "who liked me";
  - purchased Super Likes became unusable when the switch changed;
  - the payments CSV export buffered entirely in memory;
  - the photo proxy made one Telegram call and wrote one audit row per image view;
  - the Premium-only list was sold to members who could not open it.
- **Low: all others.** These are timing windows (lock order, conditional updates), log hygiene, misleading texts, N+1 queries, missing indexes and operational configuration.

## 3. Issues and fixes

See REVIEW_REPORT.md, sections "Round 3, pass 1–4". Every confirmed issue was fixed, except one that was
accepted:
- **Member search** uses `ILIKE '%…%'`: 59–221 ms at 50,000 members.
- Trigram indexes need the `pg_trgm` extension, and the production database role may not be allowed to install it.

## 4. Removed code (evidence in REVIEW_REPORT "Dead code removed")

Classes and methods:
- `MetricCounter` model
- `Metrics::total()`
- `NotificationService::pendingCount()`
- `TelegramApiException::isMessageNotModified()`
- `TelegramContact::ready()`
- `Subscription::isCurrent()`

Unused relations and dependencies:
- 7 unused model relations
- the unused `OrderService` dependency
- `HasFactory` on `Profile`

Unreachable code and translations:
- unreachable chat cases in the notification renderer
- translation key `registration.contact` (all 3 languages)

Files:
- the welcome view and the whole unused Vite/npm scaffolding: `package.json`, `vite.config.js`, `.npmrc`, `resources/css`, `resources/js`, plus the npm steps in `composer setup`
- unused imports

Kept for compatibility:
- the chat notification enum cases, because stored rows still load
- the `notification_preferences.messages` column
- all historical migrations
- the `/up` route

## 5. Security improvements

- Log redaction now:
  - covers every channel;
  - strips SQL bindings and trace arguments from logged exceptions;
  - no longer writes a Telegram user id to the log.
- Failed admin logins:
  - audit rows are capped at 30 per minute;
  - unknown typed values are stored only as a keyed hash.
- Admin CSV export uses a signed, per-administrator, single-use download URL (behind authentication and MFA).
- Contact re-checks never write onto deleted accounts.
- Complimentary Premium is revoked inside the deletion transaction, and the revocation is audited.
- Grant and extend lock the member before the subscription.
- Payment and refund paths share a per-charge advisory lock.
- Subscription state changes are conditional, so they can't revive refunded or expired subscriptions.
- Admin "Delete member" runs under the member's bot lock.

## 6. Performance improvements

- The CSV export now uses constant memory.
- The photo proxy:
  - caches Telegram file paths for 50 minutes;
  - audits once per administrator and profile every 10 minutes.
- Discovery cards no longer run a locking transaction for the ad counter.
- Nine new indexes: foreign keys to `users`, plus the audit `action` column.
- N+1 queries removed in the review queue, the payment view and the member view.
- Redis `retry_after` (150 s) is now longer than the job timeout (120 s).

## 7. Changed files

See `git diff --stat 870b128` for the exact list (the owner committed intermediate states; the last
pass's changes are uncommitted). Additional in passes 5–6: `app/Logging/RedactingLogManager.php`, model
`@property` docblocks for all models, `tests/Feature/Bot/AuditPass4Test.php`, `AuditPass5Test.php`,
`tests/Unit/EmergencyLogRedactionTest.php`. The owner committed intermediate states during the audit
(commits "add payment system").

- Added: `ExportController.php`, migration `2026_11_29_000008_add_missing_indexes.php`, `phpstan.neon`, and six `AuditPass*` test files.
- Deleted: the files listed in §4.
- Modified: 102 files. Most are formatting-only Pint changes; the rest are the fixes listed in REVIEW_REPORT.

## 8. Tests added or updated

New:
- `tests/Feature/Bot/AuditPass1Test.php` … `AuditPass4Test.php`
- `tests/Feature/Admin/AuditPass1AdminTest.php`, `AuditPass2AdminTest.php`

Updated:
- `MonetizationPaymentsTest`: export via the signed route, signature and other-admin checks.
- `PremiumFeaturesTest`: purchased Super Likes stay spendable when the switch is off.

No assertion was weakened. The one changed expectation, about Super Likes, follows purchase terms §4.

## 9. Commands and results (final run)

| Command | Result |
|---|---|
| `DB_DATABASE=lovmi_test3 php artisan test` | **458 passed**, 0 failed, 8,558 assertions (~88 s) |
| `vendor/bin/pint --test` | passed |
| `composer audit` | no advisories |
| `DB_DATABASE=lovmi_test3 php artisan migrate:fresh` → `migrate:rollback --step=2` → `migrate` | all up/down succeeded |
| `php vendor/phpstan/phpstan/phpstan analyse` (Larastan 3, level 5) | 45 reports (from 444 before model `@property` docblocks, relation and Builder generics were added). Each of the 45 was reviewed: Filament `$form`/`Model $record` typing, `selectRaw` aggregate attributes, `match` over already-validated values, defensive `?->`, two no-op `array_values`. **No defect; not zero** (no baseline or ignore comments were used to hide them). |

The concurrency tests (real forked processes), payment tests, admin tests, Telegram integration tests and
localisation tests are all part of the 452.

## 10. Recursive review history

| Pass | Issues | Counter |
|---|---|---|
| start | — | 5 |
| 1 | 23 | 28 |
| 2 | 13 | 41 |
| 3 | 7 | 48 |
| 4 | 5 | 53 |
| 5 | 5 | 58 |
| 6 | 4 (backend reviewer: no defects) | 62 |

## 11. Final remaining review counter

**62.** The counter did not reach 0: under the 5 + 1 rule it would take 62 more consecutive clean passes.
Findings are falling, both in number and in severity.

## 12. Remaining risks and blockers

1. **Production server audit is blocked.**
   - SSH to `160.153.183.70` refuses key authentication. Passwords were not used.
   - Verified from outside only:
     - only ports 22, 80 and 443 are reachable; PostgreSQL, Redis, PHP-FPM and 8010 are filtered;
     - HSTS is set on HTTPS;
     - nginx reveals its version (`server_tokens` is on). This is shared configuration and was not changed.
   - Not verified:
     - Lovmi's `.env` and file permissions, and service isolation from vus-bemanning.se;
     - Redis database separation, backups and monitoring;
     - OS security updates.
2. **Review counter not at 0** (see §11).
3. **Static analysis not at zero**: 45 reviewed reports, none a defect (see §9).
4. **Member search at scale** (accepted, see §3).
5. Earlier open items still stand:
   - legal review of the terms and privacy texts;
   - a native-speaker review of the Russian and Armenian texts;
   - a Telegram test-environment payment rehearsal;
   - the Telegram settings path quoted in the purchase texts is unverified.

## 13. Deployment and rollback recommendations

- Deploy with SERVER_SETUP_FOR_CLAUDE.md §14:
  - `migrate --force` adds migration 000008, indexes only, additive;
  - restart the queue workers and the scheduler;
  - `REDIS_QUEUE_RETRY_AFTER` must not be overridden below 130.
- No data migration and no destructive change.
- Rollback: check out the previous commit and run `composer install` and `optimize`. Migration 000008 can stay; its `down()` was tested.
- With Docker, the new `lovmi-storage` volume must be created before the containers start, so `storage/app` is shared.

## 14. Readiness status

**Not declared fully ready.**
- The code side is substantially hardened. Every confirmed issue is fixed except one accepted performance item, and all checks pass except static analysis (false positives).
- Production readiness is **unverified**, because the server could not be inspected.
- The review counter is not at 0.
