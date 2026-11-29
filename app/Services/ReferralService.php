<?php

namespace App\Services;

use App\Models\AccountDeletionRequest;
use App\Models\Referral;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Organic referral tracking. No rewards of any kind, and nothing here touches the like limit. */
class ReferralService
{
    public function newCode(): string
    {
        do {
            // Unambiguous alphabet, cryptographically random (Str::random uses random_bytes).
            $code = strtoupper(Str::random(8));
        } while (User::query()->where('referral_code', $code)->exists());

        return $code;
    }

    public function link(User $user): string
    {
        return 'https://t.me/'.config('telegram.bot_username').'?start=ref_'.$user->referral_code;
    }

    public function parsePayload(?string $payload): ?string
    {
        return $payload !== null && preg_match('/^ref_([A-Za-z0-9]{6,12})$/', $payload, $m) ? strtoupper($m[1]) : null;
    }

    /**
     * Attributes a brand-new account to a referrer. Ignored for existing accounts, self-referrals,
     * unknown codes, and identities that already had an account before (re-registration farming).
     */
    public function attribute(User $newUser, string $code, bool $isNewUser): bool
    {
        $referrer = User::query()->where('referral_code', $code)->first();
        if ($referrer === null) {
            return false;
        }

        if ($referrer->id === $newUser->id) {
            return false; // the owner opening their own link is not a use
        }
        // Counts first-time openers only, so repeated /start taps do not inflate it.
        if ($isNewUser) {
            DB::table('users')->where('id', $referrer->id)->increment('referral_link_uses');
        }

        if (! $isNewUser || ! $referrer->isMember()) {
            return false;
        }
        if ($newUser->identity_hash !== null && (
            $referrer->identity_hash === $newUser->identity_hash
            || AccountDeletionRequest::query()->where('identity_hash', $newUser->identity_hash)->exists()
        )) {
            return false;
        }

        return DB::table('referrals')->insertOrIgnore([
            'referrer_id' => $referrer->id,
            'referred_user_id' => $newUser->id,
            'link_used_at' => now(),
        ]) === 1;
    }

    public function markRegistered(User $user): void
    {
        $this->stamp($user, 'registered_at');
    }

    public function markProfileCompleted(User $user): void
    {
        $this->stamp($user, 'profile_completed_at');
    }

    public function markActivated(User $user): void
    {
        $this->stamp($user, 'activated_at');
    }

    /** @return array{link_uses: int, joined: int, completed: int, activated: int} */
    public function stats(User $user): array
    {
        $row = Referral::query()->where('referrer_id', $user->id)
            // "joined" means accepted the terms and started a profile, not merely opened the link.
            ->selectRaw('count(registered_at) as joined, count(profile_completed_at) as completed, count(activated_at) as activated')
            ->first();

        return [
            'link_uses' => (int) $user->referral_link_uses,
            'joined' => (int) $row->joined,
            'completed' => (int) $row->completed,
            'activated' => (int) $row->activated,
        ];
    }

    private function stamp(User $user, string $column): void
    {
        Referral::query()->where('referred_user_id', $user->id)->whereNull($column)->update([$column => now()]);
    }
}
