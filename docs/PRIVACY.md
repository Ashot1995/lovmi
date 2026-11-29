# Privacy

> **DRAFT — NOT LEGAL ADVICE.** The policy and terms below were drafted by engineers.
> They **must be reviewed by a qualified lawyer** (Armenian personal-data law, and GDPR if EU
> residents are served) before any public launch. The operator's legal identity and contact details
> are missing and must be added.

## What is collected and why

| Data | Purpose | Seen by other members |
|---|---|---|
| Telegram id | identify the account, deliver messages | never |
| Telegram @username | shown to a match only after the owner confirms sharing | only by explicit consent |
| Telegram language code | initial language suggestion | never |
| Display name, gender, bio, photos (`file_id` references) | profile | yes |
| Birth date | age check and age display | age only |
| City / country | discovery | city |
| Coordinates rounded to 2 decimals (~1 km) | distance filter | approximate distance, if both allow |
| Preferences, notification settings | operate the service | never |
| Likes, skips, matches, blocks | matching | a like is revealed to its recipient |
| Reports, appeals, moderation history | safety | never |
| Consent records (document, version, time) | proof of consent | never |

Not collected: phone number, email, contacts, exact address, live location (refused), device data,
IP address of members (members only talk to Telegram), payment data. Photos are not downloaded or
stored by Lovmi; only Telegram's file reference is kept. Nothing is sent to analytics, advertising
or AI providers.

## Age

Lovmi is 18+. The gate has three layers: an explicit 18+ confirmation, a server-validated birth
date, and a database CHECK. A member who declares or enters an age under 18 is locked out.
**Limitation:** age is self-reported — Lovmi cannot verify it. A determined minor can lie; the
mitigations are the "Under 18" report category (top priority) and human review.

## Retention

| Data | Kept for |
|---|---|
| Profile, photos, preferences | until the member deletes the account |
| Chat messages | until the delivery attempt ends (delivered or not), then deleted; a message whose job never ran is pruned after 30 days |
| Telegram update payloads | only while queued; ledger rows 7 days (no content) |
| Notifications outbox | 30 days |
| Skips | until account deletion |
| Unfinished registrations | deleted after 30 days without activity |
| Daily like counters (keyed by identity hash) | 90 days |
| Audit log | 365 days |
| After deletion: anonymous account row, identity hash, reports about the account, moderation history, blocks other members placed on it | 90 days (365 days if the person declared they were under 18), then all of it is deleted |
| Ban of an identity (`banned_identities`, keyed hash only) | until the ban is lifted |

All periods are in `config/lovmi.php → retention` and enforced by `php artisan lovmi:maintain prune`
(scheduled daily).

## Account deletion (`/delete`)

Immediate and transactional (`AccountDeletionService`). Removed: profile, photo references,
preferences, notification settings, consents, conversation state, likes and skips in both
directions, blocks, undelivered messages, contact-share records, notifications, referral rows,
pending appeals, Telegram id, username and language code. Matches are ended. Reports the member
filed stay but lose their author.

Kept for 90 days (365 days after an under-18 declaration), for abuse prevention only: an anonymous
account row (no Telegram id) with its warnings, suspension end and under-18 lock, the keyed identity
hash, reports *about* the account, moderation history, and blocks other members placed on it. If the
same Telegram account registers again within that window, these carry over to the new account, so
deleting cannot be used to escape a suspension, a block, the under-18 lock or the daily limit. At the
end of the window the row and everything attached to it are deleted. A ban is kept (as a keyed hash
only) until it is lifted.

Lovmi **cannot** delete messages, photos or usernames that other people already received in their
own Telegram chats, nor data Telegram itself holds.

## Member controls

Hide / show profile, notification switches, quiet hours, hide distance, block list, JSON data
export (`/settings → Privacy → Download my data`; contains only the member's own data), deletion.

## Bot-mediated chat

Messages between matches pass through the bot: Lovmi's server receives the text, stores it
encrypted until the delivery attempt ends, then deletes it — also when it could not be delivered
(for example because the recipient blocked the bot). With message notifications switched off a
message is still delivered, silently. Members are told this when a
chat opens. Links, @handles and phone numbers are not relayed.

## Security of personal data

See SECURITY.md. In short: encrypted message and 2FA columns, opaque public ids, no personal data
in logs, role-restricted and audited admin access, admin photo viewing through a server-side proxy.

---

# Draft Privacy Policy (requires legal review)

**Lovmi Privacy Policy — version 2026-11-28 — DRAFT**

1. **Who we are.** Lovmi is a dating service operated inside Telegram through @Lovmi_bot.
   *[Operator legal name, address and contact — to be completed.]*
2. **Who may use Lovmi.** Adults aged 18 or older.
3. **Data we process.** As listed in the table above.
4. **Purposes and legal basis.** Providing the service you asked for (contract); keeping members
   safe and preventing abuse (legitimate interest); your consent for sharing your username.
5. **Who sees your data.** Other members see your name, age, city, photos and description.
   Moderators see what is needed to review reports. Telegram processes all messages as the
   messaging platform. We do not sell data or share it with advertisers.
6. **Retention.** As listed above.
7. **Your rights.** Access (data export), correction (edit profile), deletion (`/delete`),
   objection and complaint to the data-protection authority. *[Contact for requests — to be completed.]*
8. **International transfers.** *[Hosting location — to be completed before launch.]*
9. **Changes.** We will ask you to accept a new version before it applies.

# Draft Terms of Service (requires legal review)

**Lovmi Terms of Service — version 2026-11-28 — DRAFT**

1. You must be at least 18 years old.
2. One account per person; no fake profiles or impersonation.
3. Only your own photos; no nudity, violence or illegal content.
4. No harassment, threats, hate speech, spam, advertising, scams or requests for money.
5. No links or contact details in profiles.
6. Respect others' privacy; do not share their messages or photos.
7. The service is free. Each member may like up to 20 profiles per day (the same limit for everyone).
8. We may warn, suspend or ban accounts that break these rules; you may appeal.
9. You may delete your account at any time.
10. The service is provided "as is". Take care when meeting people from the internet.
11. *[Governing law, liability, dispute resolution — to be completed by counsel.]*
