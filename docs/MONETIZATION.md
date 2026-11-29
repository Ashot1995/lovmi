# Monetisation (future — nothing is enabled)

Lovmi is free. There are no payment flows, no prices, no premium buttons and no balances in this
release. `config/lovmi.php`:

```php
'features' => ['payments' => false, 'premium' => false, 'extra_likes' => false,
               'profile_boost' => false, 'advanced_filters' => false],
```

No code reads these flags yet; they mark where future work plugs in.

## Proposed Telegram Stars integration

Telegram requires digital goods sold inside bots to be paid in Telegram Stars (currency `XTR`).
Verified in the Bot API docs on 2026-11-28: `sendInvoice` with an empty `provider_token` and exactly
one price item; `pre_checkout_query` → `answerPreCheckoutQuery` → `successful_payment`;
`refundStarPayment`; subscriptions through `createInvoiceLink` with `subscription_period = 2592000`.

| Feature | Where it plugs in |
|---|---|
| Extra daily likes | `DailyLikeAllowance::limit()` becomes per-identity; `daily_like_usage.quota` already stores the limit per row, so a higher quota needs no schema change |
| Profile boost | an extra weight in `config('lovmi.discovery.weights')` plus a `boosted_until` column |
| Advanced filters | extra predicates in `DiscoveryService::next()` |
| Premium subscription | new `entitlements` table (identity, feature, expires_at) |

New pieces that would be needed: `payments` table (integer Stars amounts, `telegram_payment_charge_id`
unique, status), handlers for `pre_checkout_query` / `successful_payment` in `UpdateProcessor`
(add both to `allowed_updates`), a `/paysupport` command, refund handling, admin views.

## Before enabling anything

1. Re-read Telegram's current payment terms, Stars rules and refund requirements.
2. Legal review: consumer law, right of withdrawal, tax, age of majority for purchases.
3. Update the Terms and Privacy Policy and collect consent to the new versions.
4. Keep free functionality intact: the 20 likes and "who liked me" stay free.
5. Never add gambling mechanics, cash-out balances or transferable value.
