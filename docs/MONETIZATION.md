# Monetisation

Status (2026-11-29): **implemented and tested; all real-money purchases are switched off.**
Nothing can be bought until the `payments` switch is turned on in the admin panel (see
[Activation](#activation)). No real Stars have been spent in testing.

## Membership model

| Feature | Free | Premium | Switch (admin → Monetization → Feature switches) |
|---|---|---|---|
| Daily likes | 20 unique (unchanged) | Unlimited (fair-use ceiling, default 500/day) | `premium` |
| Browsing, skipping, matches, match notification (photo, name, age, city, description, Telegram profile button) | ✅ | ✅ | — (always free) |
| "My matches" list (open any match again) | offer with price (count only) | ✅ | `my_matches`: premium (default since 2026-11-29) / everyone |
| See who liked you | offer with price (count only) | ✅ | `who_liked_me`: premium (default since 2026-11-29) / everyone / disabled |
| Undo last skip | — | ✅ (default 20/day, within 60 min) | `undo_skip` |
| Priority visibility | — | ✅ (bounded ranking bonus) | `priority_visibility` |
| Basic filters (gender, age, distance) | ✅ | ✅ | — |
| Advanced filters | city, has-bio free by default | all | `filter_*` each: everyone / premium / disabled |
| Profile Boost | purchase (30 min, 24 h) | 1 credit / month + purchase | `boost` |
| Super Like | purchase (1, 5) | 3 / day + purchase | `super_like` |
| Extra likes | purchase (10, 20, 50) | not needed | `extra_likes` |
| Sponsored cards | after every 20 profiles, if campaigns exist | never | `ads` |

All numbers (allowances, ceilings, ranking bonuses, ad interval, order lifetime) are editable in
the admin panel. The free 20-like limit can be lowered but never raised above 20 (also enforced by
a database constraint). Premium never deletes matches or likes (when it ends, the Premium-only lists are hidden again, data kept), and expiry takes
effect immediately (Premium status is computed from the subscriptions table on every check).

## Price of Premium

**Initial price: 100 Telegram Stars per 30 days** (editable in the admin panel; the price change
applies to new subscriptions only).

Research on 2026-11-29 (sources: Telegram Bot API 10.5 docs, Bot Developer Terms §6.2,
US App Store listing for Telegram Stars):

| | Value | Status |
|---|---|---|
| Customer price of a 100-Star pack, US App Store (most expensive channel) | $1.99 | secondary source, fetched 2026-11-29 |
| Customer price per Star, App Store | ≈ $0.020 | secondary |
| Customer price per Star, Fragment (paid in TON) | ≈ $0.013–0.015 | secondary, varies with TON |
| **Developer value per Star** (Bot Developer Terms §6.2.4) | **$0.013**, paid in TON via Fragment, after a holding period of up to 21 days | verified |

| Per Premium month (100 Stars) | Amount | Nature |
|---|---|---|
| **Customer cost** | ≈ $1.99 (one 100-Star pack, US App Store, before tax); ≈ $1.30–1.50 via Fragment | estimate |
| **Developer revenue** | ≈ **$1.30** (100 × $0.013) before refunds, chargebacks and TON price movements | estimate, not guaranteed |

Why 100 and not ~150: Stars are bought in packs. At 150 Stars a member with no Stars must buy a
250-Star pack ($5.09) or two 100-packs ($3.98), exceeding the $3 target. At 100 Stars one pack
covers it.

**A universal $3 maximum cannot be guaranteed**, because: Stars are sold in packs (out-of-pocket
spend ≠ price); app stores set prices per country and add local tax/VAT; Telegram may change Star
prices at any time; a member may already hold Stars bought earlier at another price; currency
conversion and provider fees differ.

Other initial prices (all editable): Boost 30 min 25 ⭐, Boost 24 h 75 ⭐, 1 Super Like 10 ⭐,
5 Super Likes 40 ⭐, 10 / 20 / 50 extra likes 15 / 25 / 50 ⭐.

## How payments work

Verified against the Bot API on 2026-11-29: digital goods must be sold in Stars (`XTR`); a
subscription can only be sold through `createInvoiceLink` with `subscription_period = 2592000`
(30 days, ≤ 10 000 Stars); one-time items use `sendInvoice`; `pre_checkout_query` must be answered
within 10 seconds; `/paysupport` is mandatory; refunds use `refundStarPayment` and arrive as
`refunded_payment`; members cancel renewal in Telegram (reported as `Update.subscription`, state
`canceled`) or the bot can use `editUserStarSubscription`; **there is no "renewal failed" event**.

```
member taps Buy ─▶ terms shown (price, period, renewal, cancellation) ─▶ Continue
   ─▶ OrderService: order at the current price (versioned), signed payload lv1:<order>:<HMAC>
   ─▶ createInvoiceLink (subscription) / sendInvoice (one-time)
Telegram ─▶ pre_checkout_query ─▶ validate payload signature, member, amount, XTR, order state,
                                   emergency stop ─▶ answerPreCheckoutQuery (synchronously, also via webhook)
Telegram ─▶ successful_payment ─▶ payment_events inbox (unique per charge) ─▶ one transaction:
             re-validate ─▶ payments row (charge id UNIQUE) ─▶ grant ─▶ order paid ─▶ audit ─▶ notify
```

- **Nothing is granted** from a button, an invoice, or a pre-checkout. Only a `successful_payment`
  (or the same charge found by reconciliation) that matches a signed order, its member, its exact
  amount and `XTR`.
- **Duplicates**: the inbox key and the unique charge id make repeated updates no-ops (tested with 8
  parallel workers).
- **Mismatches** (wrong amount/currency/member, forged or unknown payload) are stored as
  `unmatched`, never granted, and shown in the admin panel for a refund decision.
- **Interrupted processing**: the whole grant is one transaction; failed events are retried every
  5 minutes (`lovmi:maintain payments`).
- **Lost updates**: daily reconciliation (`lovmi:maintain reconcile`) reads `getStarTransactions`,
  feeds unknown charges through the same validation, and applies refunds it finds.
- **Renewals**: extend the period to max(current end, Telegram's `subscription_expiration_date`);
  out-of-order or repeated events never shorten it; a renewal arriving before the first payment is
  merged. Because Telegram sends no failure event, an auto-renewing subscription keeps access for a
  **12-hour grace period** after its end, then lapses.
- **Cancellation**: from `/premium` (calls `editUserStarSubscription`) or Telegram settings (the
  `subscription` update). Premium stays until the end of the paid period.
- **Refunds** (admin, permission `payments.refund`): Stars are returned through Telegram first; only
  then are benefits taken back (subscription ended, monthly boost credits removed, unused purchased
  units removed — used ones are recorded as such, boosts cancelled). Idempotent with Telegram's own
  `refunded_payment`.
- **Switches**: turning off `payments` stops new orders but lets an order already started complete;
  `emergency_stop` additionally refuses checkouts. Neither removes anything already bought.
- **Account deletion** turns off renewal at Telegram; paid time is not refunded automatically
  (purchase terms §5). Payment records are kept for accounting (see PRIVACY.md).
- **Ban** also turns off renewal at Telegram (paid time is not refunded automatically, purchase terms §8);
  failed attempts for deleted or banned identities are retried every 5 minutes. After a restore the member
  can turn renewal back on in /premium.

## Data model

`feature_flags`, `products`, `product_prices` (versioned), `payment_orders`, `payment_events`
(inbox), `payments`, `refunds`, `subscriptions`, `balances` + `balance_ledger` (per identity,
`CHECK amount >= 0`, idempotency keys), `boosts`, `ad_campaigns`, `ad_impressions`,
`financial_audit_logs`; extra columns on `daily_like_usage` (`premium_used`, `extra_used`,
`super_used`, `undo_used`, `profiles_viewed`), `likes.is_super`, profile attributes and filter
preferences. Migrations `2026_11_29_000001/2` are additive only.

## Admin panel (Monetization section)

Dashboard (Stars received / refunded / net, a clearly labelled USD **estimate**, subscriptions,
conversion, renewal rate, sales by product, ads), Products & pricing, Feature switches & allowances,
Subscriptions (grant / extend / revoke complimentary Premium), Payments (details, refunds, CSV
export, unmatched events, reconciliation), Advertising (campaigns with review workflow), Financial
audit log. Permissions: `monetization.view`, `monetization.manage`, `subscriptions.manage`,
`payments.view`, `payments.refund`, `ads.manage`, `ads.review`.

## Needs your personal review (legal, tax, business)

0. The Telegram settings path quoted in the purchase texts ("Settings → My Stars → Subscriptions",
   and its Russian and Armenian renderings) is not verified against the current Telegram apps.

1. **Operator identity and contact** in the purchase terms, privacy policy and `/paysupport`
   (`LOVMI_PAYMENT_SUPPORT_CONTACT`). Telegram requires working payment support.
2. **Consumer law** for Armenia and every country you sell to: right of withdrawal for digital
   content/subscriptions, auto-renewal disclosure rules, refund obligations.
3. **Tax**: whether Stars revenue (received as TON via Fragment) is taxable income/VAT in your
   jurisdiction, and how to account for it.
4. **Record retention**: how long payment records must be kept (currently: kept, detached from the
   identity after the deletion retention window).
5. **Advertising**: rules for dating-app ads (no adult, gambling, financial-scam or contact-funnel
   ads), and whether sponsored content needs additional disclosure where you operate.
6. **Final prices** (Premium 100 ⭐ and the add-ons).
7. **Telegram's terms**: re-read the Bot Developer Terms §6 before activation.

## Activation

Preconditions (none is done yet): your approval of prices and terms; legal items above; the
production server running with webhook, queue worker and scheduler; a test purchase in Telegram's
test environment.

1. **Test environment rehearsal (free test Stars).** In a Telegram *test* account, create a bot
   with the test server's @BotFather. In a separate copy of Lovmi (its own `.env` and database), set
   `TELEGRAM_BOT_TOKEN` to that test bot's token and `TELEGRAM_TEST_ENVIRONMENT=true` (requests then
   go to `https://api.telegram.org/bot<token>/test/<method>`). Turn payments on there, then buy
   Premium, a boost, Super Likes and extra likes; cancel renewal; refund one payment from the admin
   panel; run `php artisan lovmi:maintain reconcile`. Telegram documents Stars as free in the test
   environment; whether subscriptions renew faster there is not documented.
2. **Production configuration**: set `LOVMI_PAYMENT_SUPPORT_CONTACT`; check `php artisan
   telegram:webhook info` shows `pre_checkout_query` and `subscription` in allowed updates (re-run
   `php artisan telegram:webhook set --url=…` after deploying this version).
3. **Admin panel → Monetization → Products**: check prices; activate the products you want to sell.
4. **Feature switches**: `premium` → enabled (`my_matches` and `who_liked_me` are already `premium`;
   while Premium is not on sale they stay open to everyone automatically); leave
   `emergency_stop` disabled; finally `payments` → enabled.
5. Make one real low-value purchase (e.g. 1 Super Like) with your own account, verify it in
   Monetization → Payments, then refund it from the admin panel and verify the refund arrives.
6. Watch Monetization → Payment events for `unmatched`/`failed` and the daily reconciliation result.

To stop immediately: Feature switches → `emergency_stop` → enabled (refuses all checkouts; existing
purchases keep working).

### Opening Premium from the server (`lovmi:payments`)

Why the bot says "Purchases are not available right now": three gates are closed by default:
the `payments` master switch, the `premium` feature, and the `premium_monthly` product (inactive).

```bash
sudo -u www-data php artisan lovmi:payments check          # read-only readiness report
sudo -u www-data php artisan lovmi:payments open-premium   # runs every check; opens Premium only if all pass
sudo -u www-data php artisan lovmi:payments close          # stops new purchases (existing Premium keeps working)
```

`check` verifies: APP_KEY, APP_DEBUG off, migrations current, Redis, no failed jobs in 24 h, the
`/paysupport` contact, production (not test) Telegram, `getMe`, that the bot receives
`pre_checkout_query` and `subscription` updates (webhook or polling), no webhook errors, Premium
price present and ≤ `LOVMI_PREMIUM_MAX_STARS` (default 100), emergency stop released.
`open-premium` activates only the Premium product and turns on `premium` and `payments` (audited);
Boost, Super Likes and extra likes stay off until switched on in the admin panel.

Verified on 2026-11-29 against the real Bot API (no Stars spent): `createInvoiceLink` with
`currency=XTR`, one price of 100 Stars and `subscription_period=2592000` is accepted by Telegram
for @Lovmi_bot.
