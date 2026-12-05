# Review report

Process (from the brief): `remaining_review_passes` starts at 5; every distinct issue found adds 1;
a pass that finds nothing subtracts 1; stop at 0.

Each pass was done by independent reviewer agents that had not written the code, reading the
whole application (and, for performance, querying a 50,000-profile synthetic database). Every
finding was checked against the code before being accepted; fixes got a regression test, and the
full suite was re-run after each pass.

| Pass | Reviewers | Distinct issues | Fixed | Accepted (not fixed) | Counter after pass |
|---|---|---|---|---|---|
| 1 | 3 (security/Telegram · logic/DB/concurrency/performance · admin/moderation/texts/tests) | 50 | 44 | 6 | 5 + 50 = **55** |
| 2 | 2 (backend/concurrency · bot UX/admin/texts) | 22 | 21 | 1 | 55 + 22 = **77** |
| 3 | 1 (whole application) | 4 | 4 | 0 | 77 + 4 = **81** |
| 4 | 1 (whole application) | 7 | 7 | 0 | 81 + 7 = **88** |
| 5 | 1 (whole application) | 3 | 3 | 0 | 88 + 3 = **91** |

**The counter is not at zero, and the review was stopped after pass 5.** Under the brief's
arithmetic, 91 consecutive clean passes would still be needed, which is not practical. Findings per
pass fell from 50 → 22 → 4 → 7 → 3, and severity fell with them: passes 4 and 5 found only narrow
race windows between two simultaneous actions on the same person (plus stale doc lines). No pass
after pass 1 found a high-severity issue; no open critical or high finding remains. The application
should not be called "fully reviewed" or "bug-free" — further passes would very likely find more
low-severity timing issues.
See IMPLEMENTATION_STATUS.md for what that means for readiness.

---

## Pass 1

Severity: H = high, M = medium, L = low. "Test" names the regression test
(`tests/Feature/Bot/ReviewRegressionTest.php` unless another file is given).

### High

| # | Issue | Root cause | Fix | Test |
|---|---|---|---|---|
| 1-01 | `/delete` then `/start` escaped a suspension, the under-18 lock, warnings, blocks and open reports (only bans and the like counter followed the person) | Restrictions lived only on the anonymised row; the new row was created fresh | `UserResolver::carryOver` copies suspension, under-18 lock and warnings from earlier rows with the same identity hash and re-points blocks and open reports; deletion keeps blocks *on* the leaver; under-18 identities are retained 365 days | `test_suspension_cannot_be_escaped…`, `test_underage_lock_cannot_be_escaped…`, `test_blocks_and_warnings_follow…` |
| 1-02 | A rejected profile went straight back into discovery after any trivial edit | Re-review set `rejected → pending`, and pending is visible (post-moderation) | New status `resubmitted`, never visible until approved; queue ordered by `review_requested_at` | `SafetyAndPrivacyTest::test_rejected_profile…`, `test_reordering_photos_of_a_rejected_profile…` |
| 1-03 | Removing a profile's last photo left a "complete" profile with no photos: match views crashed (`TypeError`), the owner could not reach the photo editor, and it could be re-approved | `removePhoto` faked `photos_count = 1` to satisfy a constraint | The last photo cannot be removed (reject the profile instead); approval requires a photo; `sendPhoto` falls back to text; photo-less owners are sent to "add photo". *Superseded 2026-12-02 (Round 6): photos are optional; `photos_count` stays truthful, photo-less cards show the default avatar.* | `test_last_photo_cannot_be_removed…`, `test_cards_without_a_photo…`, `ReviewRegressionAdminTest::test_approve_is_not_offered…` |

### Medium

| # | Issue | Fix | Test |
|---|---|---|---|
| 1-04 | Chat mode persisted indefinitely, so a reply could go to a different match; "✓ Sent" did not say to whom | Confirmation names the recipient; chat mode ends after 30 idle minutes | `test_chat_names_the_recipient…` |
| 1-05 | Lifting a suspension/ban made a member who had hidden their profile visible | `restore_status` remembered and restored | `test_lifting_a_restriction_restores…` |
| 1-06 | Auto-hold after reports was silent, not appealable, not audited, and the threshold could be set to 1 | Member notified with an appeal button; audited; minimum 2 | `test_auto_hold_is_announced…` |
| 1-07 | Terms hard-coded "20 likes" and "you can appeal any decision"; privacy text understated retention; undelivered messages were kept | Texts corrected in all three languages; terms use the configured limit | `test_terms_follow_the_configured_limit` |
| 1-08 | Review queue order and "waiting since" were reset by every discovery impression | Impressions no longer touch `updated_at`; queue uses `review_requested_at` | `test_impressions_do_not_touch_updated_at`, admin queue test |
| 1-09 | Audit gaps: photo views, report/appeal views, failed logins, logouts, system actions | All logged | `ReviewRegressionAdminTest`, `PhotoProxyTest` |
| 1-10 | An admin could change their own password without the current one; a 2FA reset or password change left the target's sessions alive; the 2FA check did not run on Livewire updates | Own password only via the profile page; sessions deleted on reset/password change/deactivation; persistent MFA middleware | `ReviewRegressionAdminTest` |
| 1-11 | Retention after deletion was not what the privacy text said; abandoned registrations were kept forever | Purge deletes the anonymous row and everything attached; abandoned registrations deleted after 30 days | `SafetyAndPrivacyTest::test_reports_about_a_deleted_account…`, `test_abandoned_registrations_are_pruned` |
| 1-12 | Webhook IP throttle would cap the whole bot at ~10 updates/s; no trusted-proxy support | Throttle removed (per-member limits remain); `TRUSTED_PROXIES` | — (configuration) |
| 1-13 | Updates could be lost: dispatch failure turned Telegram's retry into a "duplicate"; killed workers left rows in `processing`; failed updates got no reply | Row removed on dispatch failure; sweeper; apology message | `test_queue_failure_on_webhook…`, `test_stale_updates…`, `test_a_failing_update_gets_an_apology…` |
| 1-14 | Notification "claim" was not exclusive and the sweeper re-queued notifications waiting in backoff → possible duplicates | Atomic claim (`sending`, `claimed_at`), `next_attempt_at`, sweeper respects both | `test_a_claimed_notification…`, `test_sweeper_skips…` |
| 1-15 | Chat messages were silently dropped (and kept) when the recipient had message notifications off | Delivered silently; bodies deleted in every terminal state | `test_chat_is_delivered_silently…`, `test_undeliverable_chat_message…` |
| 1-16 | A published member sharing a location far from any known city hit a CHECK constraint (no reply) | Nothing stored without a nearby city; member picks a city | `test_unknown_shared_location…` |
| 1-17 | Database session ran in Asia/Yerevan while the app is UTC: skip cool-down and activity ranking off by 4 h | Connection timezone pinned to UTC | `test_database_session_timezone_is_utc` |
| 1-18 | A held/rejected member could still like back and create matches | Liker must pass the same eligibility as a candidate; discovery blocked while under review | `test_auto_hold_is_announced…` |
| 1-19 | Block → unblock turned an old like into an instant match | Block deletes likes both ways (allowance not refunded) | `test_unblock_does_not_resurrect…` |
| 1-20 | `remaining()` ignored today's row quota after a limit increase ("10 left" but likes refused) | Same rule as enforcement | `test_remaining_respects_the_quota…` |
| 1-21 | Discovery cost grows linearly with members per country | Bounding box on own distance limit, split block anti-join, float weights. **Measured: no gain on the synthetic set (see TESTING.md); remains the main scaling limit** | load test |
| 1-22 | Selecting a city after sharing a far location kept foreign coordinates (member isolated) | City selection always uses the city centre | `test_choosing_a_city_after_sharing…` |
| 1-23 | Like racing an account deletion could leave a like on a deleted account | Both members re-read `FOR SHARE` after the pair lock | `test_like_after_deletion_of_target…` |

### Low

| # | Issue | Fix |
|---|---|---|
| 1-24 | Support role could lift permanent bans | `users.restore` removed from support |
| 1-25 | Appeal acceptance lifted only one restriction and dropped the note | Lifts account and profile restrictions; note sent |
| 1-26 | Suspension expiry, ban and appeal decisions not locked; double ban duplicated actions | Row locks; ban idempotent (`test_double_ban_is_idempotent`) |
| 1-27 | Lazy suspension expiry sent no notice | Notifies like the scheduled path |
| 1-28 | Dashboard: "registered users" counted unfinished accounts; DAU included banned; like usage used UTC instead of the reset timezone | Corrected (`DashboardTest`, admin regression test) |
| 1-29 | Photo proxy allowed browser caching | `no-store` |
| 1-30 | Database errors could write member text into logs | Only SQLSTATE logged (`test_query_exception_message_is_not_logged`) |
| 1-31 | `/profile` caption could exceed 1024 characters | Status sent separately (`test_profile_caption_stays_within…`) |
| 1-32 | Unauthenticated webhook calls caused DB writes; health probes created sessions | Redis counter; session-less health route |
| 1-33 | An old "Yes, delete" button deleted the account months later | Confirmation valid 10 minutes (`test_old_delete_confirmation…`) |
| 1-34 | Per-member update lock TTL shorter than worst-case handling | 90 s |
| 1-35 | Appeal draft survived the end of a suspension and swallowed the next message | Cleared on lift (`test_restoring_clears_a_stale_appeal_draft`) |
| 1-36 | Redaction tap missing on syslog/errorlog/papertrail/slack channels | Added |
| 1-37 | Exact kilometre distances allowed trilateration | Coarse buckets (`test_distance_is_shown_in_coarse_steps`) |
| 1-38 | Chat send / contact share raced unmatch/block | Match re-checked `FOR SHARE` |
| 1-39 | Adult CHECK relative to draft creation broke a user turning 18 mid-registration | Relative to `published_at` |
| 1-40 | Reminder said "profiles you have not seen"; "friends who joined" counted link openers; owner's clicks counted | Text and statistics corrected (`ReferralTest`) |
| 1-41 | Unindexed predicates in account deletion | Indexes on `profile_skips.skipped_id`, `conversation_messages.sender_id`, `reports.reporter_id` |
| 1-42 | Fractional discovery weights would fail as integer parameters | `::float` casts |
| 1-43 | Double tap on "publish" published twice | Re-checked under lock (`test_publish_is_idempotent`) |
| 1-44 | Queue outage at dispatch time broke an already-committed like | Dispatch failure logged; sweeper recovers |

Found while fixing (counted in pass 1): the new `resubmitted` status was 11 characters but
`moderation_status` was `VARCHAR(10)` — caught by the test suite, column widened to 16.

### Accepted for now (documented, not fixed)

| # | Issue | Why accepted |
|---|---|---|
| 1-45 | Poller lock can lapse between batches / during a very slow batch | Local development only; a second poller still gets a Telegram 409 and stops |
| 1-46 | Leap-day: preference age bounds can be one day generous on 29 Feb | Affects only preference filtering; the 18+ gate is computed separately |
| 1-47 | Login throttled per IP only (no per-account lockout) | Mandatory TOTP limits the damage; set `TRUSTED_PROXIES` in production |
| 1-48 | Audit-log action filter scans the table | Admin-only, small table at launch |
| 1-49 | Settings read through a 30 s Redis cache; Redis outage fails likes closed | Fails safe (no likes beyond the limit) |
| 1-50 | Members with a typed (unknown) city and no coordinates only match the same city or "whole country" | Matching by distance needs coordinates; documented in LOCAL_SETUP/ARCHITECTURE |

Verification after pass 1: full suite **239 passed, 0 failed, 0 skipped** (see TESTING.md).

---

## Pass 2

Reviewers verified the pass-1 fixes (all confirmed correct except the two noted in 2-02/2-03) and
reviewed the whole application again. Tests: `ReviewRegressionTest` (section "pass 2") and
`ReviewRegressionAdminTest`.

| # | Sev. | Issue | Fix | Test |
|---|---|---|---|---|
| 2-01 | M | A restricted member's appeal could be "filed" by tapping a leftover main-menu button; `/cancel` did not work for restricted members | Menu labels ignored in the appeal flow, `/cancel` allowed, menu keyboard removed for restricted members | `test_menu_label_is_not_filed_as_an_appeal` |
| 2-02 | M | Re-opening the same chat did not restart the 30-minute idle timer (unchanged row not saved) | `touch()` on open | `test_reopening_a_chat_restarts…` |
| 2-03 | M | A member under review could keep browsing from an old card; "who liked me" looped on "like back" | Eligibility checked in callbacks and in "who liked me" | `test_member_under_review_cannot_browse…` |
| 2-04 | M | "Less than 1 km away" shown for anything under 2 km, and for two people who simply picked the same city (city-centre coordinates) | Distance only between two shared locations; label "about 2 km or closer" | `test_distance_is_shown_only_between_shared…`, `DiscoveryTest` |
| 2-05 | L | Contact share skipped when the recipient had message notifications off, though the sharer was told it was shared | Delivered silently like chat | `test_contact_share_is_delivered…` |
| 2-06 | L | Any edit turned a report-held profile into "resubmitted" (lower queue priority, appeal refused) | Held stays held; resubmitted appealable | `test_held_profile_stays_held_after_edit` |
| 2-07 | L | The only way to appeal a hidden profile was the original notification | Appeal button on the profile status message | `test_rejected_profile_status_offers_an_appeal` |
| 2-08 | L | `/delete` during registration wiped the registration step | Previous flow restored on "keep my account" | `test_delete_then_keep_during_registration…` |
| 2-09 | L | With pre-moderation on, status and "your profile is live" texts were false | Dedicated texts | — (config-dependent text) |
| 2-10 | L | The under-18 lock could not be lifted without editing the database | Admin action "Lift under-18 lock" (`users.restore`, reason, audited, member notified) | `test_underage_lock_can_be_lifted` |
| 2-11 | L | Failed-login audit named the targeted admin as the actor | Actor null, admin is the subject | admin test |
| 2-12 | M | Deadlock: partner deletes account while a chat message or contact share is being written (users `FOR UPDATE` vs foreign-key `KEY SHARE`) | Member rows locked `FOR NO KEY UPDATE` (incomplete — see 3-01) | superseded by the multi-process test in 3-01 |
| 2-13 | L | Further deadlock cycles: profile moderation or appeal decision vs account deletion | Same lock mode; member row locked before profile/appeal (same order as deletion) | suite |
| 2-14 | M | Re-registration could be permanently blocked by a unique-index collision when one person had blocked/reported two earlier incarnations; any unique violation was mistaken for a race | Blocks copied with `ON CONFLICT DO NOTHING`, duplicate open reports merged; only the `telegram_id` race is caught; no report/block of deleted accounts from stale cards | `test_reregistration_with_duplicate_blocks…` |
| 2-15 | M | Banning an already-deleted account left the person's new account active; a suspension ending could silently delete an identity ban | Ban propagates to live accounts with the same identity; only lifting a ban removes it | `test_ban_of_a_deleted_row_reaches…`, `test_suspension_ending_never_removes…` |
| 2-16 | L | Unexpected errors left notifications in `sending` for 10 minutes and wasted retries; `failed()` kept chat bodies | Row returned to the queue with backoff, capped at 8 attempts, body deleted on failure | `test_unexpected_send_error…` |
| 2-17 | L | A moderation decision taken while a member edited name/bio could be overwritten | Edits re-read the profile under lock | suite |
| 2-18 | L | A moderator could "remove" a photo the member had already deleted, corrupting the photo count | Photo re-selected under the lock | suite |
| 2-19 | L | The likes-remaining footer still used `limit − used`; the admin could raise the limit to 1000 | Footer uses `remaining()`; limit capped at 20 in settings **and** by a database CHECK (`quota BETWEEN 1 AND 20`) — the free release promises the same 20 for everyone | `test_daily_limit_cannot_be_raised_above_twenty` |
| 2-20 | L | A late job for a failed update rewrote its status to "ignored" | Only `received` rows are claimed | suite |
| 2-21 | M | Text claims no longer true: deletion confirmation ("everything removed"), privacy ("non-identifying", omitted the distance), export unavailable to restricted members, PRD/PRIVACY/MODERATION details | Texts corrected in hy/ru/en; export allowed for restricted members; docs updated | `LocalizationTest` |

Accepted (not fixed):

| # | Issue | Why |
|---|---|---|
| 2-22 | When the per-member processing lock times out (another update from the same member running > 15 s), the update is dropped without a reply | Requires a slow Telegram API; the member's next tap works; would need a delayed retry queue |

Verification after pass 2: full suite **254 passed, 0 failed, 0 skipped**, including the five
multi-process concurrency tests.

---

## Pass 3

| # | Sev. | Issue | Root cause | Fix | Test |
|---|---|---|---|---|---|
| 3-01 | M | Account deletion could still deadlock with another member's block or report (and with chat), so one side got an error | `users.telegram_id` had a full unique *constraint*, which PostgreSQL treats as a foreign-key key column: clearing it on deletion upgraded the row lock to `FOR UPDATE`, conflicting with `KEY SHARE` held by others' FK inserts. The pass-2 regression test only inspected source code | Replaced by a **partial** unique index (`WHERE telegram_id IS NOT NULL`, same name), which is not a key for lock purposes | `ConcurrencyTest::test_account_deletion_racing_block_report_and_chat_never_deadlocks` — 4 forked processes (delete · block · report · chat) × 8 rounds. **With the old constraint it reproduced `SQLSTATE 40P01 deadlock detected` in round 2; with the fix it passes (run 4 times)** |
| 3-02 | L | A lifted under-18 lock or suspension came back after another delete + re-register | Lifting cleared only the live row; earlier deleted rows still carried the restriction | Lifts also clear the person's earlier deleted rows | `test_lifted_underage_lock_is_not_inherited_again`, `test_restored_suspension_is_not_inherited_again` |
| 3-03 | L | Banning an already-deleted account twice recorded two bans | The "already banned" check looked at the row status, which stays `deleted` | Checks `banned_identities`; button hidden | `test_ban_of_a_deleted_account_is_idempotent` |
| 3-04 | L | MODERATION.md still said held profiles become "resubmitted" | Doc not updated after 2-06 | Corrected | — |

Verification after pass 3: full suite **257 passed, 0 failed, 0 skipped**; concurrency suite
repeated 3 more times, all passing.

---

## Pass 4

| # | Sev. | Issue | Fix | Test |
|---|---|---|---|---|
| 4-01 | M | "Hide/show profile" wrote the status from a model read at the start of the update, so a ban or suspension committed in between could be silently undone (same for the under-18 lock) | Conditional updates (`WHERE status = 'active'` / `'hidden'`); the under-18 lock no longer writes the status | `test_hide_with_a_stale_model_does_not_undo_a_ban` |
| 4-02 | L | Lock-order inversion introduced by fix 3-02: banning a deleted account (deleted → live rows) vs lifting a restriction on the new account (live → deleted rows) could deadlock; carry-over and the retention purge also touched blocks/reports in opposite orders | One order everywhere: live rows, then deleted rows, then blocks, then reports | suite (+ concurrency suite) |
| 4-03 | L | A re-registration racing a ban of the old account could stay unbanned | Carry-over locks the earlier rows `FOR SHARE` (waits for an in-flight ban) and re-checks the identity ban | `test_reregistration_sees_a_ban_committed_before_carry_over` |
| 4-04 | L | The automatic report hold could overwrite a moderator's rejection | Profile re-read under lock | `test_auto_hold_does_not_overwrite_a_rejection` |
| 4-05 | L | Deletion did not re-check under its lock: the abandoned-registration prune could delete an account that had just been published; a double delete wrote two deletion records | Status and the caller's criteria re-checked on the locked row | `test_prune_does_not_delete…`, `test_double_deletion…` |
| 4-06 | L | The deletion race test passed when a child process crashed without a result | Every child must report one of its expected outcomes | `ConcurrencyTest` |
| 4-07 | L | DATABASE.md (adult CHECK) and TELEGRAM_INTEGRATION.md (claimed statuses) out of date | Corrected | — |

Found while fixing (caught by the existing prune test): the new prune closure did not capture `$days`.

Verification after pass 4: full suite **262 passed, 0 failed, 0 skipped**, run twice.

---

## Pass 5

| # | Sev. | Issue | Fix | Test |
|---|---|---|---|---|
| 5-01 | L | Fix 4-03 covered only one order: if the re-registration locked the old row before a concurrent ban of it, the new account could stay unbanned | **Per-person advisory lock** (`IdentityLock`) taken first by ban, lifts, re-registration (before the new row is inserted) and the retention purge, so these serialise regardless of order | `ConcurrencyTest::test_reregistration_racing_a_ban…` (8 rounds). **Honest note: this test also passed with the lock removed — the window is too narrow to hit reliably, so the fix rests on reasoning, not on a failing-then-passing test** |
| 5-02 | L | Two reports filed at the same moment could both miss the auto-hold threshold (each counted before the other committed) | Profile locked first, then reporters counted | `ConcurrencyTest::test_simultaneous_reports_at_the_threshold…` — **fails with the old order (verified), passes with the fix** |
| 5-03 | L | The abandoned-registration prune could delete an account while that person's message was being handled; the handler then recreated draft rows on the anonymised account | The resolver's update is conditional on the account still existing (`telegram_id` set, not deleted); otherwise the person is treated as new | `test_resolve_does_not_write_to_an_account_deleted_meanwhile` |

Verification after pass 5: full suite **265 passed, 0 failed, 0 skipped**.

Side effect accepted: a returning member's `last_active_at` row is now written on every update (it
was throttled to once per 5 minutes) because the conditional write doubles as the existence check.

---

# Round 2 — monetisation and direct Telegram contact (2026-11-29)

Same process, new counter: starts at 5, +1 per distinct issue, −1 per clean pass. Reviewers were
independent agents that had not written the code; every finding was checked against the code,
fixed at its root cause, covered by a regression test (`tests/Feature/Bot/ReviewPass1Test.php`,
`ReviewPass2Test.php`, `tests/Feature/Admin/ReviewPass1AdminTest.php`, one test in
`PremiumFeaturesTest`), and the full suite was re-run after each pass.

| Pass | Reviewers | Distinct issues | Fixed | Counter after pass |
|---|---|---|---|---|
| 1 | 3 (payments/concurrency/DB · admin/authorisation · bot UX/contact privacy) + translation sync | 35 | 35 | 5 + 35 = **40** |
| 2 | 2 (payments/contact · admin/texts/runbook) | 18 | 18 | 40 + 18 = **58** |
| 3 | 1 (whole change since e2b4746) | 6 | 6 | 58 + 6 = **64** |

**The counter is not at zero; round 2 was stopped after pass 3**, as in round 1 (the arithmetic would
require 64 consecutive clean passes). Findings fell 35 → 18 → 6, and their severity fell too: pass 3
found no high-severity issue, only timing windows and monitoring noise. Every finding is fixed and has
a regression test. The code should not be called "fully reviewed".

## Round 2, pass 1 (35)

High
- Purging an old deleted account wiped balances/orders of the same person's **re-registered** account (charged, nothing granted). Purge now skips identity-wide financial cleanup when a live account (or, after pass 2, a later account still in its window) exists.
- Contact of matches made in the chat era was revealed **without consent**. `TelegramContact::forMatch()`/`url()` now require `contact_consent_at`.
- Ad buttons kept opening a campaign's **current** URL after it was edited/paused/rejected. `AdService::click()` requires an approved, live campaign.

Medium
- `has_private_forwards` is of type True (omitted when false): the profile-link fallback could never work.
- Stale or removed usernames were never re-checked (a t.me name can be claimed by a stranger): getChat at least hourly, username overwritten from Telegram.
- A refused `tg://user` button broke the match card and lost the match notification: re-check and resend.
- Boosts could be bought/used while the profile was not shown in search.
- Refunding any subscription charge ended the whole subscription; now only the charge funding the current period ends it, older ones remove 30 days.
- Extending a paid Stars subscription made the member pay for the "free" days: extend is complimentary-only.
- Advertiser name was not part of the content that triggers re-review.
- Approval applied to content changed after the reviewer looked at it, and an editor could approve their own edit: `content_version` guard + `content_edited_by_id`.
- Master switches flipped whatever the state was at confirm time: the target is fixed when the confirmation opens.
- Enter in the feature-switch form saved without the confirmation.
- Ad `image_path` (client-controllable upload state) could point at any local file: restricted to `ads/*.jpg|png|webp`, existing, ≤ 2 MB, image MIME.
- Queued boosts overlapped (paid time lost); `users FOR UPDATE` in BoostService could deadlock with FK KEY SHARE locks: advisory lock, start after the last queued boost.
- Two parallel Stars subscriptions possible: checked at order creation and pre-checkout.
- APP_KEY rotation would turn every renewal into "charged but not granted": `APP_PREVIOUS_KEYS` honoured; unmatched payments can now be refunded from the admin panel.
- Late/out-of-order events for an elapsed period added 30 days; reconciliation now infers first charge and period end.
- A refund arriving before its payment was processed was never applied.

Low
- Deleted accounts' renewals not retried after a Telegram error (now retried by `lovmi:maintain payments`).
- Renewal charges did not restore `auto_renew` (bot's Cancel button stopped working).
- Financial data retention: subscriptions' identity hash forgotten at purge; `payment_events` pruned after 400 days.
- Missing indexes `payments.order_id`, `boosts.payment_id`.
- Boost for an account deleted between checkout and payment silently wasted (now audited as unfulfillable).
- Complimentary Premium could be granted to banned/suspended members.
- Free-text revoke reasons and ad reject notes went into the analyst-readable financial audit log.
- Image-ad caption could exceed 1024 characters.
- "Not shown" alert instead of the contact step when a member lost their contact.
- Height prompt state left open when leaving it by another button.
- Texts promising Super Likes / purchases regardless of switches; "Check again" label mismatch.
- Data export: `messages` preference still exported; new profile attributes and filters missing.
- PRIVACY.md still listed chat data; migration `down()` failed once `contact_sharing` consents existed.
- `settings.privacy_prompt` said others never see your Telegram account (contradicts match contact), en/ru/hy.

## Round 2, pass 2 (18)

- Medium-High: reconciliation only ever read the oldest 2,000 Star transactions → persistent cursor with overlap.
- Medium: getChat errors: permanent ones kept a stale username, temporary ones hid link-only members → split handling.
- Medium: a renewal charged after an admin refund (failed Telegram cancellation) gave no Premium → reactivated and audited.
- Medium: admin-refunded unmatched events were re-processed by reconciliation/redelivery → `refunded`/`refunding` are final; reconciliation only runs new or failed events.
- Medium: `refundUnmatched` could race the processor or a second admin → the event is claimed (`refunding`) before Telegram is called, reverted on failure.
- Medium: Premium comparison and invoice description promised switch-dependent features → built from the current switches; invoice text generic.
- Low-Medium: a late event for an earlier charge undid a later cancellation → only charges after `cancelled_at` re-enable renewal.
- Low-Medium: purge ignored a later account still inside its retention window.
- Low-Medium: renewal-stop retry clogged by subscriptions Telegram no longer renews.
- Low-Medium: runbook created log files the `www-data` services could not write → all artisan commands as `www-data`.
- Low: the retry after a refused profile link re-sent the same link.
- Low: refund "which charge funds the current period" decided by record id → by Telegram's period end.
- Low: image ad with a missing file broke the discovery step → text card.
- Low: two invoices could both pass pre-checkout before the first payment → first approved checkout cancels the other open subscription orders.
- Low: PRIVACY.md said the same like limit applies to everyone.
- Low: bulk feature-switch save overwrote changes made meanwhile by another administrator → snapshot + conflict refusal.
- Low: extend and revoke could interleave (re-checked under the lock).
- (Settled event statuses also exclude re-delivered `successful_payment` updates.)

## Round 2, pass 3 (6)

- Medium: a second Stars subscription could still be charged while the first payment sat in the queue → approved checkouts are recorded (`checkout_approved_at`) and block new orders/checkouts for 30 min; a duplicate that still slips through never renews and is audited for a refund decision.
- Medium/Low: during the 12-hour grace period Cancel said "no subscription" and a new subscription could be bought → same grace predicate as Membership.
- Low/Medium: a paying member given longer complimentary Premium lost the Cancel button → the paid subscription's Cancel/Resume is always shown.
- Low: reconciliation reported false "missing" payments when a run did not reach the newest transactions → reported only after a complete run.
- Low: Telegram's refund of an unmatched charge left a permanent open item → settled as processed.
- Low: file downloads ignored the test environment's `/test` path.

---

# Round 3 — full-project audit (2026-11-29)

Scope: the entire project (not a diff), every security-sensitive component, payments, all dating
flows, admin panel, performance, dead code. Counter starts at 5; +1 per newly confirmed issue; −1 per
clean pass. Reviewers were independent agents that had not written the code; every finding was
checked against the code before fixing; every fix has a regression test (`tests/Feature/Bot/AuditPass1Test.php`,
`AuditPass2Test.php`, `tests/Feature/Admin/AuditPass1AdminTest.php`, `AuditPass2AdminTest.php`, updated
`MonetizationPaymentsTest`, `PremiumFeaturesTest`).

Baseline before any change: git clean at `870b128`; 418/418 tests, 8,471 assertions; `composer audit`:
no advisories; Pint: 61 files with style violations; no static analyser installed.

| Pass | Reviewers | Confirmed issues | Fixed | Accepted | Full verification | Counter |
|---|---|---|---|---|---|---|
| 1 | 5 (security · payments · flows/privacy · dead code · performance/admin) | 23 | 22 | 1 | 433 tests ✔, Pint ✔, audit ✔, migrations up/down ✔ | 5 + 23 = **28** |
| 2 | 3 (security+payments · flows+privacy · admin/performance/cleanup) | 13 | 13 | 0 | 440 tests ✔, Pint ✔, audit ✔ | 28 + 13 = **41** |
| 3 | 2 (backend+payments · bot+admin) | 7 | 7 | 0 | 447 tests ✔, Pint ✔, audit ✔ | 41 + 7 = **48** |
| 4 | 2 (backend/payments/concurrency · bot flows/admin) | 5 | 5 | 0 | 452 tests ✔, Pint ✔, audit ✔ | 48 + 5 = **53** |
| 5 | 2 (backend incl. model docblocks · bot/admin) | 5 | 5 | 0 | 455 tests ✔, Pint ✔, audit ✔, PHPStan 45 reviewed (no defect), migrations ✔ | 53 + 5 = **58** |
| 6 | 2 (backend: NO DEFECTS FOUND · bot/admin/docs: 4) | 4 | 4 | 0 | 458 tests ✔, Pint ✔, audit ✔, PHPStan 45 reviewed | 58 + 4 = **62** |

## Round 3, pass 1 (23)

Security (all low): `monthly`/`emergency` log channels without the redaction tap; exceptions logged with
SQL bindings and trace arguments (now class + SQL without bindings + file/line/function); failed admin
logins wrote unbounded rows and stored a typed password-in-email verbatim (now ≤ 30/min, unknown values
hashed); a Telegram user id in an application log.

Payments: purchased Super Likes unusable after the switch changed (terms §4); pay/refund event lock-order
deadlock; refund-before-unmatched-payment left two open items; console `open-premium` missing from the
financial audit trail.

Flows/privacy: a reported profile returned to the reporter after the skip cooldown (and via Undo); delete +
re-register escaped an automatic hold; people aged 99 rejected (fractional `diffInYears`); hidden/under-review
members could not report from a card; `/terms` pointed to an unreachable screen; delete text wrong about
the 1-year under-18 retention; deletion left contact/skip columns.

Performance/admin: payments CSV export buffered entirely in memory by Livewire (now written to private
storage and fetched through a signed, per-admin, single-use route); photo proxy: one getFile per image view
and one audit row per image (file path cached 50 min, audit once per admin/profile/10 min, throttle 600/min);
admin "Delete member" did not take the member's bot lock; every discovery card ran a locking transaction for
the ad counter (now skipped for Premium/ads off, atomic upsert); unindexed FKs to users and audit `action`
(migration 000008); N+1 in review queue, payment view and member view. **Accepted (not fixed):** member
search uses `ILIKE '%…%'` (sequential scan, 221 ms at 50k members; trigram indexes need the `pg_trgm`
extension, which may not be installable by the production DB role).

## Round 3, pass 2 (13)

Payments: refund-first race could still deadlock (now one advisory lock per charge, taken first by both
paths); `expireDue` could overwrite a concurrent renewal/extension (conditional update); Cancel/Resume
could revive a just-refunded subscription (locked re-check, conditional `markRenewal`).

Flows: a reported liker still appeared in "who liked me" and like notifications; hidden members under
review could browse likes and liker photos; a profile held at publish was told it was live; purchase
terms §5 misdescribed purchases after deletion (en/ru/hy).

Admin/ops: Delete member threw a 500 when the bot lock was busy; stale photo list after "Remove photo"
(regression of the N+1 fix); docker-compose had no shared `storage/app` between containers; Redis
`retry_after` (90 s) shorter than the update job timeout (120 s); complimentary Extend skipped the
member checks of Grant; Premium statistics counted deleted/purged accounts (complimentary Premium now
ends at deletion).

## Dead code removed (round 3)

Each verified across DI, dynamic routing, Filament discovery, string relations, translations, tests,
Docker/docs: `App\Models\MetricCounter`; `Metrics::total()`; `NotificationService::pendingCount()`;
`TelegramApiException::isMessageNotModified()` (duplicate of `isStaleInteraction`);
`TelegramContact::ready()`; `Subscription::isCurrent()`; relations `DatingMatch::userLow/userHigh`,
`Like::liked`, `Block::blocker`, `Referral::referredUser/referrer`, `User::appeals`; unused constructor
dependency `OrderService::$membership`; `HasFactory` on `Profile` (no factory exists); unreachable chat
cases in `SendNotification::render`; translation key `registration.contact` (en/ru/hy); the Laravel
welcome view and the unused Vite/npm scaffolding (`package.json`, `vite.config.js`, `.npmrc`,
`resources/css/app.css`, `resources/js/app.js`, npm steps in `composer setup`); unused imports (Pint).
**Kept for compatibility:** `NotificationType::MessageReceived/ContactShared` (stored rows still load),
`notification_preferences.messages` column (dropping needs a migration; can follow after the 30-day
notification retention), all historical migrations, `/up` health route (may be used by external monitoring).

## Round 3, pass 3 (7, all low)

- Contact re-check could write a Telegram username back onto an account deleted meanwhile (writes now
  conditional on the same live account).
- Complimentary Premium revoke at deletion ran after the transaction, unaudited, and could lose to a
  concurrent grant (now inside the deletion transaction, financial-audited; grants lock and re-check the member).
- Premium-only "who liked me" offered an upgrade to members who could not open the list (gate first).
- A city filter from a previous country made discovery permanently empty (ignored outside the viewer's country).
- A refused "Delete member" still redirected to the member list (action marked failed).
- "Extend" was offered where the server refuses it and failed with a raw 409 (visibility aligned, refusal shown).
- Like / Super Like notifications offered a dead "who liked me" button when that feature is disabled.

Test-only helpers kept on purpose (used by tests as fixtures/inspection, no production caller):
`DailyLikeAllowance::used()/todayRow()`, `BoostService::active()`, `Features::flush()`, `App\Models\ProfileSkip`.

## Round 3, pass 4 (5, all low)

- Admin "Extend" racing an account deletion could leave complimentary Premium on the deleted identity
  (extend now locks the member before the subscription: users → subscriptions, like deletion and grants).
- A stale Undo button advertised Premium when Undo is switched off (new `disabled` status, neutral text en/ru/hy).
- Old "who liked me" card buttons said "Premium feature" when the feature is switched off.
- Block and Report on an old liker card were refused after losing list access (safety never behind a paywall).
- Caching an ad image's Telegram file id could restore the old image after an edit (conditional update).

## Round 3, pass 5 (5)

Before this pass static analysis was made usable: Larastan ignored every model's `casts()` (enum and
date columns seen as `string`), producing 444 mostly false reports. `@property` docblocks were generated
from the live schema and casts for all models, relations got generic `@return` types, query helpers got
`Builder<…>` generics, private static helpers are called with `self::`. Result: 45 reports, each reviewed
(Filament `$form`/`Model $record` typing, `selectRaw` aggregates, `match` over validated values, defensive
`?->`, two no-op `array_values`) — none is a defect.

- Medium: a ban never turned off Premium auto-renewal, so a banned member kept being charged every month
  (renewal now stopped after the ban commits; failed stops of banned identities are retried by the scheduler).
- Low: Laravel's emergency logger (used when a log channel cannot be built) ignored the redaction tap
  (`App\Logging\RedactingLogManager`; regression test forces a broken channel).
- Low: two generated docblocks were wrong (`TelegramUpdate::$payload` is an array, `AppSetting::$value` an int).
- Low (docs): PRODUCT_REQUIREMENTS still described matched people talking through the bot.

## Round 3, pass 6 (4, all low)

The backend reviewer reported **no defects** (first clean half-pass); the bot/admin/docs reviewer found:
- Ban notice, restore notice, purchase terms §8, both admin modals and docs did not say that a ban turns
  off Premium renewal (and that it stays off after a restore) — en/ru/hy, MODERATION.md, MONETIZATION.md.
- Banned/suspended members got "renew in /premium" Premium notifications with a button they cannot use.
- Payments could be switched on in the panel without a `/paysupport` contact (now refused there too).
- Retried renewal stops of banned identities were audited as `account_deleted`; docs said 14 bot commands
  (there are 16) and quoted stale test totals.

## Status of round 3

**The counter is 62, not 0.** Under the 5 + 1 rule, 62 consecutive clean passes would still be needed;
six passes were run. Findings per pass: 23 → 13 → 7 → 5 → 5 → 4; severity: pass 1 low (security) to low/medium
(functional), passes 3–4 low only (timing windows and misleading texts). No critical, high or medium
security finding was confirmed in any pass. The project must not be described as "fully reviewed".

---

# Round 4 — age entry, match notifications, Premium sections (2026-11-30)

Scope: age (18–100, whole number) instead of a birth date; free one-time match notification with photo,
name, age, city, description, Telegram username and profile button; "My matches" and "Who liked me"
Premium-only (open to everyone while Premium is not on sale); translations; tests. Counter starts at 5.

| Pass | Reviewers | Confirmed issues | Fixed | Counter |
|---|---|---|---|---|
| 1 | 2 (new features · regressions) | 8 | 8 | 5 + 8 = **13** |
| 2 | 2 (new features · regressions) | 9 | 9 | 13 + 9 = **22** |
| 3 | 1 (whole change) | 2 | 2 | 22 + 2 = **24** |
| 4 | 1 (whole change) | 2 | 2 | 24 + 2 = **26** |
| 5 | 1 (whole change) | 1 | 1 | 26 + 1 = **27** |

Findings (all fixed, each with a regression test in `tests/Feature/Bot/PremiumSectionsTest.php`,
`RegistrationTest.php` or updated tests):
- High: with payments off, the new switches locked both sections for everyone (dead end) → Premium-only
  sections are open to everyone while `Features::premiumOnSale()` is false; a missing switch row falls back
  to a safe allowed mode.
- Medium: a published member confirming an age under 18 was left as an active account without a profile
  (renewal kept charging, matches active, wrong message) → closed like /delete with the under-18 lock in the
  same transaction (365-day retention), keyboard removed, explicit warning and "close my account" button first.
- Medium: free members could lose a match entirely (muted notifications, refused profile link, failed
  delivery) and had no way to block/report/unmatch → match notifications are delivered silently when muted;
  the notification carries Block / Report / Unmatch and "check contact again"; a free contact card re-sends
  the hand-over (with a retry when Telegram refuses a profile link).
- Medium: confirm button still said "birth date".
- Low: ages up to 100 could not be chosen in preferences (default 99, two-digit parsing); offers shown for 0
  likes/matches (list, `/likes`, old card buttons); untrue texts (Premium expiry, comparison, notification
  toggle, privacy policy "birth date", docs); comparison not matching effective access; export lacked the
  entered age; 000009 rollback with a 100–100 range; readiness check did not cover the new migrations; the
  under-18 lock was written outside the deletion transaction.

**The counter is 27, not 0.** Findings per pass: 8 → 9 → 2 → 2 → 1 (the last three passes found only
user-flow edge cases and texts; no security, payment-integrity or privacy defect). Under the 5 + 1 rule,
27 consecutive clean passes would still be needed; this round was stopped after pass 5.

---

# Round 5 — Registration funnel (2026-12-01)

Scope: registration progress tracking (`RegistrationTracker`, migration 2026_12_01_000001 with backfill),
admin page Records → Registration funnel, setting `registration.abandon_after_hours`, hooks in the
registration flow, publish, under-18 lock and account deletion; tests. Counter starts at 5.

Before review: no registration analytics existed (the dashboard showed only registered vs. total accounts).

| Pass | Reviewers | Confirmed issues | Fixed | Counter |
|---|---|---|---|---|
| 0 (own verification) | — | 2 | 2 | 5 + 2 = **7** |
| 1 | 3 (write path · statistics · access/privacy) | 13 | 13 | 7 + 13 = **20** |

Pass 0 (found while testing, before the reviewers):
- High: the list's status and date filters silently did nothing (Filament injects the table query only
  into a closure parameter named `$query`; `$q` received a fresh builder from the container).
- Medium: the 30-day prune of abandoned registrations ended their journeys as "deleted", so abandoned
  registrations would have moved to "ended" after 30 days → `delete(..., endsRegistration: false)` for prunes.

Pass 1:
- Medium: a restart skips the welcome message but was counted as completing it (reached ≠ completed +
  stopped; drop-off understated) → completion counted only among journeys shown the step; clamp removed.
- Medium: summary buckets did not add up to "Started" (welcome-only visitors counted as ongoing/abandoned)
  → every bucket restricted to started registrations; welcome-only shown separately.
- Medium: backfilled history (abandoned registrations already pruned) inflated the completion rate → rates
  computed from tracked registrations only, labelled as such.
- Medium: analysts (dashboard.view without users.view) could not filter the aggregates (filters lived in the
  hidden list) → date/language/country moved to a page filter form applied to figures and list.
- Low: abandonment rate missing → abandonment and ended rates added.
- Low: preview edits and going back were mixed into time per step → first pass only.
- Low: a restart counted as a second "started" registration → restarted attempts counted once.
- Low: a preview visit (furthest = preview) was recorded when missing data sent the member back → the
  preview is recorded in `preview()` once it is really shown.
- Low: backfilled unfinished journeys never opened a visit when resumed → a step with unknown
  presentation time opens a visit.
- Low: the under-18 lock closed the journey before its own transaction committed → recorded afterwards;
  `/start` during registration did not count as activity → it does.
- Low: a crafted malformed filter date caused a 500 → strict `Y-m-d` parsing, invalid dates ignored;
  the summary query ran six times per render → computed once per filter set.

Pass 1 was followed by a full verification (510 tests, Pint, PHPStan at the 45-report baseline after
removing one new report, composer audit).

| Pass | Reviewers | Confirmed issues | Fixed | Counter |
|---|---|---|---|---|
| 2 | 2 (tracking/statistics · page/regressions/docs) | 11 | 11 | 20 + 11 = **31** |

Pass 2:
- Medium: analysts could narrow the figures to one person (one day + rare country; "ended at Age" means an
  under-18 declaration) → without `users.view`, filtered figures are hidden below 5 matching registrations.
- Low: crafted `status`/`step` filter arrays and a non-array `funnel` state caused 500s → normalised.
- Low: preview time came from the last showing after an edit; a same-second "back" counted a revisit as the
  first pass → time from the journey's first visit to a step only (ordered by id), when it moved on.
- Low: cancel and register again counted the person twice (unlike a restart) → counted once.
- Low: a registration first seen mid-way (begun before tracking, resumed from the /delete screen) was
  "tracked" with no earlier steps → stored as backfill, out of the step table.
- Docs: migration comment on when `user_id` is cleared; ARCHITECTURE on which deletions end a journey;
  this log claimed tests for the rate and query-count fixes that did not exist yet (added).
- Not fixed here (pre-existing, admin panel wide): Filament SelectFilters elsewhere still 500 on crafted
  array values; this page normalises its own.

Each fix has a regression test in `tests/Feature/Bot/RegistrationFunnelTest.php` or
`tests/Feature/Admin/RegistrationFunnelPageTest.php`.

| Pass | Reviewers | Confirmed issues | Fixed | Counter |
|---|---|---|---|---|
| 3 | 1 (whole change) + verification | 3 | 3 | 31 + 3 = **34** |

Pass 3:
- High (found by the verification, not by the change): `composer audit` reported 13 advisories published
  2026-11-28 for Filament < 5.12.1 (among them a mounted-action authorization bypass) → Filament updated to
  5.12.3 in a separate commit; full suite passes.
- Medium: a cancelled attempt vanished from "started" and "ended" when the person later only saw the welcome
  message again (or began again outside the filtered period) → only a later attempt that reached the
  language question within the same filters supersedes it.
- Medium: small-cell suppression counted journey rows, so one person's restarts could lift a single-person
  cell (e.g. an under-18 end) over the threshold → suppression uses people who started.

| Pass | Reviewers | Confirmed issues | Fixed | Counter |
|---|---|---|---|---|
| 4 | 1 (whole change) | 3 | 3 | 34 + 3 = **37** |

Pass 4:
- Medium: a restart in a later period removed the person from the earlier period's figures; and after the
  retention purge (user_id set to NULL) a cancelled attempt counted again, changing past figures → the
  continued attempt is linked when the new one is created (`continues_journey_id`, additive migration
  2026_12_01_000002) and superseding applies the same filters to restarts and cancels.
- Low: a threshold above the 30-day prune showed deleted (pruned) registrations as "ongoing" → setting
  capped at 720 h and the effective threshold never exceeds the prune window.
- Hardening (not counted, unconfirmed): the backfill no longer relies on `users.created_at` being set.
- Open design points (not defects, left for the product owner): drop-off includes registrations still in
  progress (shown separately as "ongoing"); small-cell suppression can be bypassed by differencing two
  overlapping filters, and the language/country option lists reveal that a rare value occurred.

| Pass | Reviewers | Confirmed issues | Fixed | Counter |
|---|---|---|---|---|
| 5 | 1 (whole change, focus on pass 4 changes) | 2 | 2 | 37 + 2 = **39** |

Pass 5:
- Low (counts/privacy): under a language or country filter, one person restarting with alternating
  languages counted once per matching attempt, which could also lift a single-person cell over the
  small-cell threshold → each attempt stores the first attempt of its chain (`root_journey_id`, added to the
  still-unpushed migration 000002); the summary counts each person once, by the latest attempt within the
  filters.
- Low (label): "Ended" help text did not mention restarts whose continuation is outside the filters.
- Test gap closed: the cap of the effective threshold by a shorter prune window is now tested.

**The counter is 39, not 0.** Findings per pass: 2 (own verification) → 13 → 11 → 3 → 3 → 2. Passes 3–5
found counting edge cases (restarts/cancels across filters, purge), a threshold cap and, through the
verification, Filament security advisories (fixed by updating Filament); no access-control hole for the
member list was found in any pass. Under the 5 + 1 rule, 39 consecutive clean passes would still be needed;
this round was stopped after pass 5, as Round 4 was. Open design points for the product owner are listed
under pass 4.


---

# Round 6 — optional photos, albums, in-card photo browsing (2026-12-02)

Scope: photos optional (registration "Skip", publish and approve without a photo, the last photo removable),
default avatar, "📷 Add photo" help (the Bot API has no photo-picker button), albums (one confirmation per
album), ⬅️ Previous · n/N · Next ➡️ on Discovery / Likes / Matches / own profile / preview cards, funnel
"skipped" photo steps, translations (en/ru/hy), migration 2026_12_02_000001; tests. UI checked in a rendered
transcript of the real bot output in all three languages (not in the Telegram app: the local token is the
production bot's). Counter starts at 5.

| Pass | Reviewers | Confirmed issues | Fixed | Counter |
|---|---|---|---|---|
| 1 | 3 (bot flows/albums · browsing/access · data/moderation/funnel) + own | 13 | 13 | 5 + 13 = **18** |

Pass 1:
- Medium: the rollback's `NOT VALID` constraint is still checked on every later update, so any write to a
  published photo-less profile would fail after a rollback → the rollback refuses while such profiles exist
  (no member data changed); docs corrected.
- Medium: the admin panel still hid "Approve" for photo-less profiles (the service allowed it) → shown; test revised.
- Medium: a match card whose tg:// profile link Telegram now refuses failed on every Previous/Next → retried
  without that link.
- Low: Skip → Back → adding a photo was still counted as skipped → only the last visit to the step counts.
- Low: after a photo was saved the member stayed in "add photo" mode → text leaves the flow.
- Low: "Done" (or Skip/leaving) while an album was still arriving sent the leftovers to the next step → the
  rest of a closed album is ignored quietly.
- Low: the "Replace" confirmation said "the first photo" when the first one was invalid → accurate wording.
- Low: "up to 6" ignored existing photos → "you can add N more".
- Low: an old card kept its browsing row after the owner removed photos → the row is removed on tap.
- Low: the "1/3" counter sent restriction notices to restricted members → answered silently for everyone.
- Docs: DATABASE `profiles` row still required a photo; MODERATION overstated re-review on moderator photo
  removal; REVIEW_REPORT 1-03 marked as superseded.

Each fix has a regression test (`tests/Feature/Bot/OptionalPhotosTest.php`, revised tests elsewhere).

| Pass | Reviewers | Confirmed issues | Fixed | Counter |
|---|---|---|---|---|
| 2 | 1 (whole change) | 2 | 2 | 18 + 2 = **20** |

Pass 2:
- Low: leaving the photo step by Back, a command or the menu while an album was still arriving sent the
  leftovers to the new step (duplicate prompts or "not understood") → photos of the album being uploaded are
  ignored once the member is no longer at a photo step.
- Low: removing the stale browsing row from a match card failed when Telegram refused the card's tg:// link
  → retried without the link.
- Hardening (suspicion, not confirmed): a link removed on retry no longer leaves an empty keyboard row.


| Pass | Reviewers | Confirmed issues | Fixed | Counter |
|---|---|---|---|---|
| 3 | 1 (whole change) | 1 | 1 | 20 + 1 = **21** |

Pass 3:
- Low: an album whose photos all failed, sent with no photo yet, told the member to tap a "Done" button that
  was not there (and offered no Skip) → the receipt says no photo was added and offers Skip at the photo step.
- Hardening (suspicions): text at the optional photo step now offers Skip/Done instead of "Please send a
  photo."; a rate-limited receipt edit no longer fails the update (the photo is saved, the next one updates it).

Round 6 stopped after pass 3 because the next request (album cards, browsing keyboard) replaced the
in-card discovery browsing; its review continues as Round 7 over both changes. **Counter 21, not 0.**

---

# Round 7 — album cards, ❤️ 💌 👎 💤 keyboard, likes with a personal message (2026-12-02)

Scope: at most 3 photos shown (older extras kept), discovery cards as a Telegram album with the text below,
persistent browsing keyboard with a double-tap guard, 💌 like with a personal message (filter, allowance,
notification, Premium exemption for its own buttons, match notification, report evidence), migrations
2026_12_02_000002/3, translations; also covers the Round 6 code it replaced or touched. UI checked in a
rendered transcript of the real bot output (en/ru/hy); not in the Telegram app (the local token is the
production bot's). Counter starts at 5.

| Pass | Reviewers | Confirmed issues | Fixed | Counter |
|---|---|---|---|---|
| 1 | 3 (keyboard/rapid presses · 💌 safety/privacy/Premium · photo limit/regressions) | 7 | 7 | 5 + 7 = **12** |

Pass 1:
- High (privacy): old "More photos" buttons (discovery, likes, matches) still sent the 4th–6th photos that
  profiles keep from before but no longer show → capped to the shown photos.
- Medium: a "who liked me" card with a 💌 and a long description exceeded Telegram's 1024-character caption
  limit and blocked the whole list → the description is shortened to fit.
- Medium: the reporter's details overwrote the 💌 kept for moderators (and could imitate it); a block then
  deleted the original → separate `reports.like_message` column, shown apart in the admin.
- Medium: the contact filter was bypassed with full-width/lookalike letters, zero-width characters, spaced
  digits, "@ handle", "t . me /" and more TLDs → detection on a normalised copy (NFKC, invisible characters
  removed, lookalikes mapped, spacing around "." and "/" removed); ordinary text still passes.
- Medium: the double-tap guard compared whole seconds against the server clock: a real tap in the same second
  was dropped, and clock drift could let a double tap through → compared by message id (one sequence per
  private chat), the date only as a fallback.
- Docs: MODERATION and TESTING still said "6 photos".
- Hardening (suspicions, fixed): the 💌 prompt expires after 30 minutes; refused 💌 attempts are limited to 10
  per hour; moving a kept photo into the shown ones sends the profile back to review; a saved "4+" photo
  filter shows as "3+"; the registration counter never shows more than the maximum; a browsing button with
  nothing on screen no longer repeats the introduction.
- Design notes (not changed): the browsing keyboard acts on the discovery card, not on a 💌 or match
  notification that arrived in between (those carry their own buttons); a member who muted likes still gets
  each 💌, silently.

Each fix has a regression test (`BrowsingKeyboardTest`, `OptionalPhotosTest`).

| Pass | Reviewers | Confirmed issues | Fixed | Counter |
|---|---|---|---|---|
| 2 | 1 (whole change) | 2 | 2 | 12 + 2 = **14** |

Pass 2:
- High (regression from the pass-1 filter fix): removing spaces around every "." made ordinary sentences look
  like links ("Nice profile. It seems…", "Hi. Am I…", Russian and Armenian sentences after the lookalike
  mapping) — refusing bios, names and 💌 and counting toward the refusal limit → spaces are joined only in a
  dotted name followed by "/" ("t . me / x"); TLDs that are common English words removed. 12 disguised
  contacts are still caught; 15 ordinary EN/RU/HY sentences pass.
- Low: the widened phone and @ patterns caught "50 000 - 70 000" and "@ home" → at most two separators
  between digits (runs of spaces collapsed first); "@ word" counts only with 5+ characters.
- Hardening (suspicions, fixed): no profile is current while a card is being sent (a half-sent card can no
  longer make the keyboard act on the previous profile); captions are measured in UTF-16 units as Telegram
  does; Report works on a 💌 card after Block.
- Design note: when the queue is empty the browsing keyboard stays until 💤 (its buttons look for new
  profiles again).

**The counter is 14, not 0.** Findings per pass: 7 → 2. This round was stopped after pass 2 (see the final
report); under the 5 + 1 rule 14 clean passes would still be needed.

## Round 8 — profile text as the album caption (2026-12-03)

Change, from the Leo screenshots: with 2–3 photos the profile text (name, age, city, description) is the
album's caption, so Telegram shows it under the photos in the same bubble, shortened to the 1024-unit caption
limit when needed. The likes left and the ⭐ ↩️ 🚩 buttons follow in one short line (an album cannot carry
buttons). The keyboard (❤️ 💌 👎 💤) and the 💌 flow already matched the screenshots and were not changed.

Pass 3 (independent reviewer, read-only, own test database): no confirmed bugs. Checked: caption only on the
first media item with HTML parse mode, UTF-16 caption fitting, escaping, the double-tap guard (state keeps the
follow-up line's message id, which comes after every album message), the half-sent card state, the other
album callers (byte-identical requests), report evidence, ads. One stale docblock in `renderCard` (not a bug)
was corrected. Plausible, not confirmed: a tap sent after the album but before the button line is ignored by
the guard (correct, but may feel like a dropped tap on slow connections).

Verification: 576 tests / 9,368 assertions pass, Pint passes, PHPStan unchanged at the 45-report baseline (none
in changed files), composer audit clean. New regression test:
`test_album_caption_holds_the_profile_and_fits_the_caption_limit`.

**Counter: 14 → 13** (one clean pass). Not tested in the real Telegram app: there is no test bot token, and the
local token is production's.

## Round 9 — re-engagement notifications (2026-12-05)

Built on the existing like notification and the weekly reminder (replaced, not duplicated). See
TELEGRAM_INTEGRATION.md → "Re-engagement notifications". Counter starts at 5.

Pass 1 (independent reviewer, read-only, own test database). Confirmed and fixed, each with a regression test:
1. The minimum gap was one day longer than set (the stamp is a little after the run's start) and could make the
   10-day message unreachable with larger gaps → slack of 6 h for a daily run
   (`test_minimum_gap_is_exact_at_a_fixed_daily_run_time`).
2. Saving the admin page with texts in Russian and Armenian always counted as a change and wrote an audit entry
   (jsonb reorders keys) → texts sorted before comparing (`test_saving_without_changes_writes_nothing`).
3. A member in quiet hours at run time had their turn used and never got the message → left for a later run,
   turn not used (`test_quiet_hours_postpone_without_using_the_turn`, `test_delayed_delivery_in_quiet_hours_is_skipped`).
4. "Returned" for likes was inflated (rows from before the release; active members pausing 5 minutes) → old
   rows closed in the migration; a like counts as bringing someone back only if they had been away ≥ 1 day
   (`test_like_return_counts_only_members_who_had_been_away`).
5. Rollback left `reengagement` rows the older code cannot load → `down()` deletes them (rollback and re-migrate
   checked).
6. Code deployed before the migration would fail every like notification → built-in defaults until the table
   exists (not covered by a test: a failed query inside the test transaction aborts it in PostgreSQL).

Hardening (not counted): the member's turn is claimed atomically before queueing (overlapping runs); the
registration nudge re-checks the under-18 lock at delivery. Also added: hidden/suspended/bot-blocked members get
nothing; a restricted member's tap is not counted.

Verification: 604 tests / 9,528 assertions pass, Pint passes, PHPStan at the 45-report baseline, composer audit
clean, migration rolls back and re-applies.

**Counter: 5 + 6 = 11.** One review pass so far; under the 5 + 1 rule 11 clean passes would still be needed.
Not tested in the real Telegram app (no test bot token).
