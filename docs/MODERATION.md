# Moderation

## Principles

- People decide. There is no automated banning and no AI or biometric analysis of photos. Photos
  are never sent to any external service.
- No shadow bans. Every restriction is announced to the member with its reason and an appeal button.
- Suspected minors and threats are reviewed first.
- No verification badge exists, because no verification process exists.

## What members can do

- **Report** from a discovery card, a received like, a match, or `/report` (general issue).
  Categories: under 18, fake profile, harassment, scam or fraud, spam, inappropriate content,
  impersonation, threats, something else. A description is optional. Limit: 10 reports per day.
  A reported profile is no longer offered to the reporter.
- **Block**: immediate. Ends any match, hides pending likes, and from then on neither person can
  discover, like, message or receive notifications about the other.
- **Appeal** a suspension, a ban, or a rejected/held profile (one pending appeal at a time).

## Queue priority

`reports.priority` is set from the category: under 18 = 100, threats = 90, harassment = 70,
scam = 60, inappropriate = 50, impersonation = 40, fake = 30, spam = 20, other = 10.
The admin queue sorts by priority, then age.

## Automatic safeguards (no decision is taken automatically)

| Trigger | Effect |
|---|---|
| 5 open reports from different people (configurable, minimum 2) | profile is **held**: out of discovery until a moderator approves or rejects it; the member is told and can appeal |
| Under-18 declaration or age | during registration: registration locked; a published member who enters an age under 18 (after confirming) has the account closed like /delete, with the lock kept for 365 days; a moderator can lift it ("Lift under-18 lock", `users.restore`, reason required, audited) once the person has credibly shown they are an adult |
| Links, @handles, phone numbers in name / bio | rejected at input |
| Message, report, appeal and update rate limits | request refused |

## Moderator actions (admin panel → `ModerationService`)

| Action | Permission | Effect on the member |
|---|---|---|
| Note | `users.note` | internal only |
| Warning | `users.warn` | counter + message with reason |
| Suspend 1/3/7/30 days | `users.suspend` | no access until the date; ends automatically |
| Ban | `users.ban` | permanent; identity hash banned, so re-registration stays banned; Premium renewal turned off at Telegram (no automatic refund) |
| Restore | `users.restore` | lifts suspension/ban; the member returns to the visibility they had chosen (e.g. hidden) |
| Approve / reject profile | `profiles.review` | rejected profiles are hidden with the reason; an edit sends them back to the queue as *resubmitted* but they stay hidden until approved |
| Remove photo | `profiles.review` | photo deleted, the member is told why; since 2026-12-02 photos are optional, so the only photo can be removed too (the profile then shows the default avatar) |
| Assign / resolve / dismiss report | `reports.manage` | — |
| Accept / reject appeal | `appeals.manage` | accepting restores the account or profile |

Every action writes `moderation_actions` and `audit_logs`.

### Deleting a member (super administrators only)

Member view → **Delete member** (permission `members.delete`, granted only to `super_admin`). It needs a
reason and typing `DELETE`. It runs exactly the same deletion as the member's own `/delete` (see
PRIVACY.md → Account deletion). The member is optionally told in the bot, with the reason. The action is
recorded as `member.delete` in the audit log.
- Premium renewal is turned off at Telegram; paid time is not refunded automatically (refund under
  Monetization → Payments if appropriate).
- Deletion does not keep a person out: the same Telegram account can register again. To keep someone
  out, **ban** them; a ban also applies to an account that was already deleted.

## Profile review

New and edited profiles are `pending` and, by default, visible immediately (post-moderation).
Setting `lovmi.moderation.premoderation = true` hides profiles until approved. A rejected
profile that is edited returns as `resubmitted` and is not visible until approved; a profile held
after reports stays held when edited. The queue shows
held, then resubmitted, then pending profiles, oldest request first (`review_requested_at`).

Deleting an account does not escape moderation: suspensions, warnings, the under-18 lock, blocks
and open reports carry over if the same Telegram account registers again within the retention
window, and a deleted account can still be banned while its identity hash is retained.

## Roles

| Role | Can |
|---|---|
| Super administrator | everything, including admin accounts and settings |
| Moderator | members, reports, profile review, appeals, all restrictions |
| Support administrator | view members and reports, add notes (no restrictions, no restores) |
| Analytics viewer | dashboard only — no personal data |

## Known limitations

- Age is self-declared. Reports are the only detection mechanism for minors.
- Conversations happen on Telegram, so moderators cannot read them; they rely on
  the reporter's description.
- No automated image screening.
- Moderators cannot contact members except through the action reason text.

## Optional photos (2026-12-02)

Photos are optional. A profile without a photo is shown everywhere with a neutral default avatar
(`resources/images/default-avatar.png`) and can be approved like any other profile. Photo validation is
unchanged (real photos only, at least 200 px per side, at most 10 MB, no duplicates, at most 3 shown — older profiles keep up to 6 stored, all visible to moderators), and every
photo change a member makes to a reviewed profile still sends it back to the review queue. A moderator's photo
removal does not change the review status (as before): the moderator decides in the same step whether to
approve or reject the rest of the profile.
