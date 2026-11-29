# Security

Scope: what is implemented and how it was checked. Findings from the review passes are in
REVIEW_REPORT.md.

## Secrets

- `.env` is git-ignored; `.env.example` holds no credentials.
- The bot token is read in one class, never logged, redacted from all exception messages, and a
  logging tap scrubs token-shaped strings and sensitive context keys (`text`, `body`, `password`,
  `token`, …) from every record.
- The admin panel never displays the token or webhook secret.
- Security tokens (`public_id`, referral codes, match ids) come from `random_bytes`.

## Threats and controls

| Threat | Control |
|---|---|
| SQL injection | Eloquent / bound parameters. The one hand-written query (discovery) binds all values; the only interpolated fragments are enum values passed through `PDO::quote` |
| XSS | Bot: all member text escaped for Telegram HTML. Admin: Blade/Filament escaping |
| CSRF | Admin panel uses the `web` stack with CSRF. The webhook is the only exempt route and is authenticated by a secret header |
| Broken access control / IDOR | Every callback re-resolves its target through an ownership-scoped query (`MatchService::findFor`, `DiscoveryService::receivedLikes`, photo index into own profile). Admin: policies with strict authorization, permission checks on every action |
| Callback manipulation | Callback data is validated against a strict charset and length; values are looked up in whitelists (distances, time zones, quiet-hour presets, enum `tryFrom`) |
| Webhook spoofing | `X-Telegram-Bot-Api-Secret-Token`, `hash_equals`, fails closed |
| Replay / duplicate updates | `telegram_updates` primary key; idempotent likes; notification `dedupe_key` |
| Race conditions | Row lock on the daily counter, advisory lock per pair, guarded increments, unique constraints (see ARCHITECTURE.md); proven by multi-process tests |
| Mass assignment | No model is filled from request input; the bot builds attribute arrays explicitly. `AdminUser` has an explicit `$fillable` |
| Malicious uploads | Lovmi never receives files. Only Telegram `photo` messages are accepted (documents, videos, animations are refused); dimensions and size are checked; only the `file_id` is stored |
| Path traversal | Admin photo proxy rejects file paths containing `..`; ids are integers |
| Credential leakage | see Secrets |
| Excessive requests / spam | Per-member update rate limit, report, appeal, order and export limits (Redis), health throttle, content filter for links/handles/phones. The webhook has no IP throttle (Telegram uses few addresses); unauthenticated calls are rejected before any database work |
| Unauthorised admin access | Separate guard, strong passwords (≥ 12 chars, mixed case, number, symbol), optional TOTP two-factor (enabled per administrator under Profile; mandatory until 2026-11-29, made optional by the owner), login throttling, 30-minute session lifetime, encrypted session, no "remember me", inactive admins blocked, role-based permissions, audit log |
| Under-18 access | See PRIVACY.md (self-reported; three layers) |

## Admin panel

- `/admin`, guard `admin`, Filament 5 with `multiFactorAuthentication([...], isRequired: true)`.
- Reading a member's detail page and every moderation or admin-management action is audit-logged.
- Member photos are streamed through `/admin/photos/{id}` (authenticated, 2FA, permission-checked,
  audit-logged, `Cache-Control: no-store`); Telegram file URLs, which contain the bot token, never
  reach the browser.
- Viewing members, reports, appeals and photos, failed sign-ins and sign-outs are audit-logged.
- Resetting another administrator's 2FA, changing their password or deactivating them deletes their
  sessions. Your own password can only be changed on the profile page, which asks for the current one.
- Two-factor is optional: administrators sign in with email and password. Authenticators enrolled while it
  was mandatory were removed by migration `2026_11_29_000010` (one `admin.reset_2fa` audit row each); an
  administrator who enables it again under Profile opts in and is then challenged for the code at sign-in.
  **Risk accepted by the owner:** without it, a leaked or guessed password alone opens the panel (member
  personal data, moderation, refunds). Mitigations kept: strong-password rule, login throttling, short
  encrypted sessions, inactive admins blocked, audit log. Recommended: enable 2FA at least for super
  administrators, and restrict `/admin` by IP or VPN.
- Nothing can be deleted from the panel: members, reports, moderation actions and audit logs are
  protected by policy.

## Data at rest

Encrypted with `APP_KEY`: queued update payloads, admin
2FA secrets and recovery codes, the admin session. **Rotating or losing `APP_KEY` also changes
every identity hash**, which resets daily-limit and ban continuity — treat it as critical and back
it up securely.

## Dependency checks

`composer audit` — no advisories at the time of writing (2026-11-28). Re-run before every release.
The front end uses Filament's prebuilt assets; there is no project Node build.

## Before production (not done — see DEPLOYMENT.md)

HTTPS termination, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, `TRUSTED_PROXIES` set to the
proxy in front of the app (otherwise login throttling and audit IPs see the proxy address),
restricted network access to `/admin`, database and Redis passwords, backups, log shipping, a
penetration test.
