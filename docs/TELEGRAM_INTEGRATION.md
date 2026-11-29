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

`php artisan telegram:setup` registers the 14 commands with `setMyCommands` for the default scope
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
