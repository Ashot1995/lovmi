# Telegram integration

Bot: `@Lovmi_bot` (created beforehand in BotFather; this project never creates a bot).
API facts were checked against https://core.telegram.org/bots/api on 2026-11-28 (Bot API 10.5).

## Credentials

```
TELEGRAM_BOT_USERNAME=Lovmi_bot
TELEGRAM_BOT_TOKEN=          # from BotFather, only in .env
TELEGRAM_WEBHOOK_SECRET=     # 16–256 chars of A-Z a-z 0-9 _ -
```

The token is read only in `App\Telegram\TelegramClient`. It appears in request URLs and nowhere
else; request URLs are never logged, exception messages are redacted, and a logging tap
(`App\Logging\RedactSecrets`) scrubs token-shaped strings from every log record.

## Two modes — never both

| | Local development | Production |
|---|---|---|
| Transport | long polling (`getUpdates`) | HTTPS webhook |
| Start | `php artisan telegram:poll` | `php artisan telegram:webhook set --url=https://your-host` |
| Processing | inline, in the polling process | stored, acknowledged, processed on the queue |

`telegram:poll`:
- calls `getMe` and refuses to run if the token belongs to a different bot than `TELEGRAM_BOT_USERNAME`;
- calls `getWebhookInfo` and **refuses to run while a webhook is set** (it will only remove one with
  `--delete-webhook` *and* an interactive confirmation, and keeps pending updates);
- holds a lock so a second poller cannot start; stops on a 409 conflict;
- handles SIGINT/SIGTERM: finishes the current batch, then exits;
- backs off on network errors, 5xx and 429 (`retry_after`);
- advances the offset only past updates that have been stored.

`telegram:webhook info|set|delete` inspects or changes the webhook, always with a confirmation.
`POST /telegram/webhook` requires `X-Telegram-Bot-Api-Secret-Token` to equal the configured secret
(constant-time comparison, fails closed when no secret is configured), has no session or cookies,
and always answers 200 to an authenticated request so Telegram does not retry bad payloads. If the
queue is unavailable the stored row is removed and the request fails, so Telegram's retry is
processed instead of being treated as a duplicate.

## Deduplication

`telegram_updates.update_id` is the primary key. The first thing done with any update is
`INSERT … ON CONFLICT DO NOTHING`; zero inserted rows means "already seen". A queued update is
claimed with a conditional `UPDATE … WHERE status = 'received'`, so two workers cannot process
the same one, and a failed update is never re-run. A scheduled sweep (`lovmi:maintain notifications`, every 10 minutes)
re-queues webhook updates still `received` after 2 minutes and marks updates stuck in `processing`
for 10 minutes as failed. Failed updates are not replayed — the member gets "something went wrong,
please try again" instead, because a half-applied action must not run twice. Update payloads are stored encrypted only while they wait for the queue and
are cleared when processing finishes.

## What is handled

| Update | Behaviour |
|---|---|
| `message` (text, command, photo, location) in a private chat | routed |
| `callback_query` (≤ 64 bytes, safe charset) | routed, always answered |
| `my_chat_member` | `kicked` → stop notifications; `member` → resume |
| `edited_message` | ignored (edits are not re-applied) |
| groups, channels, other bots, anything else | ignored |
| malformed payload | `invalid`, nothing stored |

## Outbound

All sends use HTML parse mode with escaped user text and link previews disabled. Other members'
profile photos are sent with `protect_content`. Match notifications contain a URL button to the
other person's Telegram profile (t.me/<username> or tg://user?id=…, checked with `getChat`).

| Telegram answer | Reaction |
|---|---|
| 429 + `retry_after` | notification job released for `retry_after + 1` s (`next_attempt_at` set, so no second copy is queued) |
| network error / 5xx | retried with backoff (5 s → 15 min, 6 attempts) |
| 403, or 400 "chat not found" | `users.bot_blocked_at` set, delivery stops |
| 400 stale callback / message not modified | ignored |
| anything else | notification marked `failed`, counted in metrics |

The exact error description strings are not part of Telegram's documentation; the code matches on
`error_code` plus a lowercase substring and treats unknown errors as failures.

## Commands

`php artisan telegram:setup` registers the 16 commands with `setMyCommands` for the default scope
and for `hy`, `ru`, `en` (`--descriptions` also sets the bot description texts).

## Health

`php artisan lovmi:health --telegram` checks database, Redis, queue backlog, failed updates, and
`getMe`. `GET /health` returns pass/fail per subsystem without details.


## Payments (Telegram Stars)

Allowed updates now include `pre_checkout_query` and `subscription`; payment service messages
(`successful_payment`, `refunded_payment`) arrive as messages. These are handled before normal
routing and are never blocked by conversation flows or rate limits. A `pre_checkout_query` is
answered synchronously even in webhook mode (Telegram allows 10 seconds). After deploying this
version, re-run `php artisan telegram:webhook set --url=…` so the webhook subscribes to the new
update types. Details: MONETIZATION.md.

Test environment: `TELEGRAM_TEST_ENVIRONMENT=true` with a bot created on Telegram's test server
sends requests to `https://api.telegram.org/bot<token>/test/<method>` (free test Stars).

## Photos (2026-12-02)

- **No photo picker button.** The Bot API has no button that opens the gallery or requests a photo
  (reply keyboards can request only contact, location, poll, users, chat; a Web App is a separate page).
  "📷 Add photo" therefore explains how to attach photos (📎 → Gallery, several at once, send as photos).
- **Albums.** Telegram delivers an album as one message per photo with the same `media_group_id` and no count
  or "last item" marker. Updates of one member are processed one at a time (per-member lock); each photo is
  validated and saved like a single one, and one confirmation per album is sent and then edited as photos
  arrive (`RegistrationFlow::photoMessage`, cache key per member and album, 5 minutes). An album sent to
  "Replace" uses its first photo; the rest is ignored quietly.
- **Browsing.** Cards with two or more photos carry ⬅️ Previous · n/N · Next ➡️. A tap calls
  `editMessageMedia` on the card (`App\Telegram\PhotoBrowser`), sending back the card's caption with its
  entities and keyboard, so the text and the Like/Skip buttons stay; the photo list is read from the database
  after the handler's own access check (discoverable and not blocked, pending like, active match, own profile).
- **Default avatar.** A card without a photo is a photo message with the bundled avatar. It is uploaded once
  (multipart); the returned `file_id` is cached (`lovmi:tg:default_avatar_file_id`) and reused; a file id
  Telegram rejects is dropped and the image uploaded again.

## Browsing (2026-12-02, second change)

- **Card.** 2–3 photos go out as a native album (`sendMediaGroup`): Telegram shows them together and opens
  them full screen with swipe. The profile text (name, age, city, description) is the album's caption — set
  on the first item, Telegram shows it under all photos in the same bubble — shortened to the 1024-unit
  caption limit when needed (2026-12-03). Albums cannot carry buttons, so one short line follows with the
  likes left and a small inline row (⭐ Super Like, ↩️ Undo, 🚩 Report). With 0–1 photos the card is one
  photo (or the default avatar) with the text and likes left as caption and that row under it.
  At most 3 photos are shown; older profiles keep any extra ones (nothing deleted).
- **Keyboard.** A persistent reply keyboard (`is_persistent`) with one row: ❤️ 💌 👎 💤, set when browsing
  starts; 💤 replaces it with the main menu. A reply-keyboard press is a text message without a profile id,
  so it acts on the card in the member's state. A press whose `message_id` is lower than the card's (sent
  before that card reached the chat — a double tap meant for the previous card) is ignored: in a private
  chat the member's and the bot's messages share one sequence, so this needs no clocks. Presses are
  processed one at a time per member (per-member lock).
- **💌 Like with a personal message.** 💌 asks for a short text (≤ 300 characters; no links, @usernames or
  phone numbers — also when disguised with full-width or lookalike letters, invisible characters or spacing;
  no blocked terms or spam; 10 refused attempts per hour at most; the prompt expires after 30 minutes) and sends it with the like (`likes.message`), counted against the
  daily allowance; one like per pair, so one message per pair. The recipient gets the sender's card with the
  message and ❤️ Like back / ➡️ Skip / 🚫 Block / 🚩 Report (usable without Premium: the sender chose to be
  seen); no contact details before a match. The match notification repeats the message. A report against
  the sender stores the message for moderators (`reports.like_message`, separate from the reporter's words). There are no replies: after a match people talk on Telegram.

## Re-engagement notifications (2026-12-05)

`lovmi:maintain reminders` (daily 15:00 UTC) runs `App\Services\Reengagement::run()`:

| Kind | When | Condition | Button |
|---|---|---|---|
| `inactive_10` | 10 days inactive (configurable) | someone to discover | 🔍 Discover people → browsing |
| `inactive_5` | 5 days inactive | someone to discover | 🔍 Discover people → browsing |
| `new_profiles` | 3 days inactive | a matching profile published since the last visit | ✨ See new people → browsing |
| `registration` | 24 h after the member stopped (configurable), then every 24 h (2026-12-20) | status `registering`, no under-18 lock; until the registration is completed or the status changes | 📝 Complete registration → resume |
| `like` | when someone likes the member (≤ 1 per 30 min, existing) | a real pending like; never says who | ❤️ See who liked me → likes (Premium rules unchanged) |

Day-based kinds are tried longest silence first; one message per member and run; at least
`reengagement.min_interval_days` between two; each kind once per period of inactivity (dedupe key contains the
last activity); only within 3 days after the threshold (`reengagement_catch_up_days`; not for registrations:
every member with status `registering` is reminded daily, never twice within 24 hours, key `re:registration:<user>:<day>`),
so long-silent members are not messaged when the feature starts or a threshold changes. Delivery re-checks
everything: the member came back meanwhile, the kind was switched off, quiet hours, the "Reminders" switch,
blocked bot. Buttons carry `re:<notification id>`: the tap is recorded once (only for the member's own
notification), then the target opens through the normal routing (restricted accounts keep their limits).
Admin texts are sent as plain text (HTML-escaped).

### Ongoing reminders (2026-12-20)

After the messages above the reminders do not stop. For as long as a member stays away, the same daily run
sends one reminder per step of the ongoing schedule: day 14 of inactivity (`reengagement.ongoing_start_days`),
then 6, 10, 15 and 15 days later (`reengagement_ongoing_gaps_days` in config: days 20, 30, 45, 60), then one
every `reengagement.ongoing_repeat_days` (30: days 90, 120, …). There is no last step: they end when the
member is active again (the whole schedule starts over from the new last activity), switches "Reminders" off,
blocks the bot, or the account is no longer active.

| Kind (reason) | Condition, checked when queued and again at delivery | Button |
|---|---|---|
| `ongoing_likes` | a like is waiting for the member and "who liked me" is not disabled; never says who | ❤️ See who liked me → likes |
| `ongoing_new_profiles` | a matching profile published since the member's last activity | ✨ See new people → browsing |
| `ongoing_discover` | someone to discover | 🔍 Discover people → browsing |

Rotation: step *n* tries the reasons starting with number *n* mod 3 in the order above and uses the first
that is enabled and true; each reason has two texts per language and step *n* uses text *n* mod 2, so two
reminders in a row never have the same text. No true reason: nothing is sent and the turn is not used (the
next runs within the step's 3-day window try again). One message per step (dedupe key
`re:ongoing:<user>:<last activity>:<step>`); the minimum gap, quiet hours, the "Reminders" switch and the
one-message-per-run rule apply as above. A step missed for longer than its window is skipped, so members
already away for months get their first reminder at their next step, not all on the first day.
Members silent for a long time are read by the daily run every day (only those on a step are processed further).
