> **Superseded in part (2026-11-29):** Lovmi has no internal chat. Mutual matches see each other's
> Telegram contact and talk directly on Telegram. Every chat, message-relay and contact-sharing
> requirement below is obsolete; see ARCHITECTURE.md §6 and PRIVACY.md.

# Lovmi — Product Requirements

Status: written before implementation (2026-11-28). Implementation progress is tracked in
[IMPLEMENTATION_STATUS.md](IMPLEMENTATION_STATUS.md), not here.

## 1. Product

Lovmi is a free dating service that runs entirely inside Telegram through the existing bot
`@Lovmi_bot`. First market: Armenia. Languages: Armenian, Russian, English. Adults (18+) only.

Core loop: register → publish profile → browse candidate cards → like / skip → mutual like creates
a match → both people receive each other's Telegram profile (with their consent) and talk directly on
Telegram; Lovmi has no internal chat.

Hard business rule: **20 unique profile likes per user per calendar day** (UTC reset, configurable),
identical for everyone during the free release.

## 2. Research summary

### 2.1 Telegram Bot API — verified against core.telegram.org on 2026-11-28 (Bot API 10.5)

| Fact | Consequence for Lovmi |
|---|---|
| `getUpdates` and webhooks are mutually exclusive; updates kept ≤ 24 h; an update is confirmed when `offset` passes it | `telegram:poll` refuses to start while a webhook is set; offsets advance only after the update is stored |
| `setWebhook.secret_token`: 1–256 chars `A-Za-z0-9_-`, delivered in `X-Telegram-Bot-Api-Secret-Token` | Webhook rejects requests without a constant-time match |
| `User.id` has up to 52 significant bits | `BIGINT` everywhere, never float |
| ~1 msg/s per chat, ~30 msg/s overall; 429 carries `parameters.retry_after` | Notifications are queued and re-released after `retry_after` |
| `callback_data` is 1–64 bytes | Short `action:arg` callbacks that reference opaque public ids |
| Deep-link `start` parameter: `A-Za-z0-9_-`, ≤ 64 chars | Referral links `?start=ref_<code>` |
| `PhotoSize` has `file_id`, `file_unique_id`, `width`, `height`, `file_size`; `file_id`s are persistent; `getFile` URLs contain the bot token | Store `file_id` only; photos are re-sent by id; the admin panel streams bytes through a proxy and never shows a Telegram file URL |
| Caption ≤ 1024 chars, text ≤ 4096, media group 2–10 items | Bio capped at 500 chars; up to 3 photos (one album) |
| `request_location` works in private chats only | Location button offered in the private chat with the bot |
| `my_chat_member` with status `kicked` / `member` signals block / unblock in private chats | Stop notifications when the bot is blocked |
| `setMyCommands` accepts `language_code` | Commands registered for `hy`, `ru`, `en` + default |
| `protect_content` blocks forwarding/saving | Used on other people's profile photos |
| `tg://user?id=` links expose the numeric id and depend on privacy settings | Not used. Contact sharing requires a public @username and explicit consent |
| Digital goods must be sold in Telegram Stars (`XTR`), `/paysupport` required | Documented in MONETIZATION.md only; nothing enabled |

**Not verifiable from the official docs** (handled defensively by matching `error_code` and a
substring): the exact description strings for 403 "bot was blocked by the user", 403 "user is
deactivated", 400 "message is not modified", 400 "query is too old", 409 "Conflict".

### 2.2 Existing Telegram dating bots — third-party sources only

Nobody on this project ran the competitor bots; everything below comes from press and blog
articles and is therefore **reported, not verified first-hand**.

Reported about Daivinchik / Leo Match: a short questionnaire (age, gender, who to show, city, name,
description, photo/video) with a preview before publishing; cards with like / like-with-message /
skip / pause; on mutual like the bot reveals a link to the other person's Telegram account; a
manual like cap (30/day reported in 2022); self-declared age with registration from 13;
selective video verification; opaque "shadow bans"; large-scale fake profiles, scam funnels and
link spam; regulatory action over missing age restrictions (Kazakhstan 2025, Russia 2025–2026).
Reported about TON Dating: mandatory selfie verification with manual review, in-app chat after a
match.

**Assumptions (unverified):** exact button labels and menus, the "N people liked you" reveal
flow, referral rewards, complaint categories, current like cap, premium features and prices.

### 2.3 Design decisions drawn from the research

1. **18+ only, hard gate.** Explicit age confirmation plus an age (whole number, 18–100) validated server-side (birth date until 2026-11-29). A
   user who declares or enters an age under 18 is locked out and cannot simply retry. The age can be
   edited after publishing (18–100); entering an age under 18 then closes the account (see MODERATION.md). Limitation: age is self-reported (see PRIVACY.md).
2. **(Superseded 2026-11-29: Lovmi no longer has an in-bot chat; mutual matches receive each other's Telegram contact, with consent — see ARCHITECTURE.md §6.)** Originally: matches talk through a bot-relayed chat. A Telegram @username is
   shared only when its owner explicitly confirms.
3. **No verification badge without a real process.** There is none in this release, so no badge
   can appear.
4. **Coarse location.** Coordinates are rounded to 2 decimals (~1 km) before storage; other users
   see a city and a rounded distance at most.
5. **Anti-spam from day one.** Links, @handles and phone numbers are rejected in names and bios and
   in relayed chat messages; per-user rate limits on messages, reports and updates.
6. **Transparent moderation.** Every restriction is announced to the user with a reason and an
   appeal button. No shadow bans.
7. **Referrals earn nothing.** They are tracked for analytics only and never affect the like limit.
8. **Likes received** ("Who liked me") are Premium since 2026-11-29 (open to everyone while Premium is not on sale).

## 3. Users and roles

| Role | Description |
|---|---|
| Member | Telegram user, 18+, one account per Telegram identity |
| Moderator | Reviews reports, profiles and appeals; warns, suspends, bans, restores |
| Support administrator | Looks up users and reports, adds notes |
| Analytics viewer | Dashboard only, no personal data |
| Super administrator | Everything, including admin accounts and settings |

## 4. Functional requirements

### 4.1 Commands
`/start /profile /search /matches /likes /settings /language /invite /help /privacy /terms /report
/delete /cancel` — registered through `setMyCommands` in three languages.

### 4.2 Onboarding
Welcome → language → Terms + Privacy + 18+ confirmation (versions and timestamps stored) → display
name → age → gender → who to discover → location (shared or country/city) → 0–3 photos (optional, "Skip" available) →
optional bio (≤ 500 chars) → preview → publish. Every step can go back; state is stored in
PostgreSQL so a restart loses nothing; `/cancel` leaves the flow; `/start` resumes it.

### 4.3 Discovery
One card at a time: main photo, name, age, city, approximate distance (if both sides allow),
bio, like allowance. Up to 3 photos as a Telegram album with the profile text as its caption (under the photos, same bubble); persistent keyboard ❤️ Like · 💌 Like with a message · 👎 Skip · 💤 Stop; ⭐ Super Like, ↩️ Undo, 🚩 Report in a short line after the card (with the likes left). (Likes and matches cards keep ⬅️ · n/N · ➡️ photo browsing.)

Never shown: self, non-active accounts (registering, hidden, suspended, banned, deleted), incomplete
or rejected profiles, anyone blocked in either direction, already liked, already matched, skipped
within the cool-down (default 14 days), people outside mutual preferences (gender interest and age
range are checked in both directions).

Ranking (all weights configurable): proximity, recent activity, profile completeness, a boost for
new profiles, exposure balancing (fewer impressions rank higher), people who already liked the
viewer, and random jitter. No ranking on sensitive characteristics. No fake profiles — an empty
result shows options (widen distance, change ages, change location, invite, come back later).

### 4.4 Likes and the daily limit
See section 10 of the brief; implemented as specified. Source of truth is PostgreSQL
(`daily_like_usage` row locked per identity per day; the day is derived from the clock at request
time, so no scheduler is needed for the reset). The allowance is keyed by a keyed hash of the
Telegram id so deleting and recreating a profile does not reset it.

### 4.5 Matching
Mutual like → exactly one match per pair (canonical `low,high` pair, unique constraint, pair-level
lock). Both users are notified once (notification dedupe key). Options: view profile, chat, share
contact, unmatch, block, report.

### 4.6 Received likes
List of people who liked the user (Premium since 2026-11-29; open to everyone while Premium is not on sale), one card at a time: like back (consumes one like), skip,
block, report. Unavailable or blocked profiles are filtered out.

### 4.7 Communication
Text only, only between matched users, relayed by the bot. Messages are stored encrypted only
until the delivery attempt ends, then deleted. Rate limited. Links/handles/phone numbers are blocked until a
contact is deliberately shared. Contact sharing sends the sharer's @username to the match after an
explicit confirmation.

### 4.8 Profile and settings
Edit name, bio, location, photos (add, remove, reorder, set main, replace), preferences (who, age
range, distance), hide / show profile, language, notification switches (matches, likes, messages,
reminders), quiet hours + time zone, blocked list, show-distance privacy switch, data export,
account deletion.

### 4.9 Safety
Report categories: underage, fake, harassment, scam, spam, inappropriate content, impersonation,
threats, other; optional description. Block is immediate and symmetric in effect. Reports are
prioritised (underage and threats first). Moderation actions: warning, temporary suspension,
permanent ban, restore, profile approve / reject, photo removal, notes; users can appeal.
A ban follows the Telegram identity, so deleting the account does not lift it.

### 4.10 Referrals
`https://t.me/Lovmi_bot?start=ref_<code>`. Funnel: link used → consent given → profile published →
activated (first like). One attribution per new account; no self-referral; returning identities are
not attributed. No rewards.

### 4.11 Notifications
New like, match, 💌 message, moderation decision, account restriction, and automatic re-engagement
(2026-12-05, replaces the weekly reminder): 5 and 10 days of inactivity, new matching profiles since the last
visit, an unfinished registration (every 24 hours while the status stays `registering`, since 2026-12-20) and "someone liked you" — each with a button, only when
it is true (someone to discover, a profile really published since, a real pending like, a real unfinished
registration). At most one automatic message per member per daily run, at least 2 days apart (configurable),
each kind once per inactivity period. Since 2026-12-20 the reminders continue after day 10 for as long as the
member stays away: days 14, 20, 30, 45, 60, then every 30 days, each for a reason that is true (a waiting
like, new matching profiles, someone to discover), reasons and texts taking turns; they end when the member
returns, switches reminders off, blocks the bot or the account is no longer active. Texts (en,
ru, hy), thresholds, the ongoing schedule and switches per kind are edited in the admin panel (Administration →
Re-engagement), which also shows sent, failed, clicked, returned and completed registrations. Queued, idempotent, respect
preferences ("Reminders" switch); during quiet hours messages arrive silently and re-engagement messages are
not sent.

### 4.12 Admin panel
Filament panel at `/admin`, separate `admin_users` with TOTP two-factor (optional since 2026-11-29), roles and
permissions, audit log, dashboard with database-backed metrics, user search, report queue, profile
review queue, appeals, moderation history, settings.

### 4.13 Privacy
Explicit consent, hide profile, JSON data export, immediate deletion with documented retention of
the minimum needed for abuse prevention (see PRIVACY.md).

## 5. Non-functional requirements

- PostgreSQL is authoritative; Redis is cache, locks, rate limits and queues only.
- Webhook acknowledges quickly and processes on the queue; polling for local development.
- Update ids are deduplicated by a primary key.
- All user-facing text comes from translation files in `hy`, `ru`, `en` with fallback to `en`.
- No secrets in the repository, logs or admin panel.
- Payments: none. Feature flags for future Telegram Stars features exist and are off.

## 6. Out of scope for this release

Mini App, photo/video/voice in chat, likes with a message, identity verification, automated image
moderation, payments and premium, push re-engagement campaigns, production deployment.
