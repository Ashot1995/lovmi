<?php

namespace App\Services;

use App\Models\User;
use App\Telegram\TelegramApiException;
use App\Telegram\TelegramClient;
use Illuminate\Support\Facades\DB;

/**
 * How a mutual match reaches a member directly on Telegram (Lovmi has no internal chat).
 *
 * 1. A public @username → https://t.me/<username> (preferred; works for everyone).
 * 2. No username, but the member's privacy settings allow it → tg://user?id=<id> button. Telegram
 *    only lets bots link to a user this way when the user has not restricted forwarded messages
 *    (ChatFullInfo.has_private_forwards = false) and has talked to the bot.
 * 3. Neither → no contact: the member is asked to set a username and is not discoverable meanwhile.
 *
 * Contact details are revealed only to the other member of an active mutual match, only with the
 * member's consent, never before the match, and never a phone number.
 */
class TelegramContact
{
    public const RECHECK_MINUTES = 60;

    public function __construct(private readonly TelegramClient $telegram) {}

    /**
     * Re-detects the contact method and stores it. After RECHECK_MINUTES it always asks Telegram
     * (getChat), so a username that was changed or removed is never handed out for long: a stale
     * t.me link could be claimed by a stranger.
     */
    public function check(User $user, bool $force = false): ?string
    {
        if ($user->telegram_id === null) {
            return null;
        }
        if (! $force && $user->contact_checked_at?->gt(now()->subMinutes(self::RECHECK_MINUTES))) {
            return $user->contact_method;
        }

        try {
            $chat = $this->telegram->getChat($user->telegram_id);
        } catch (TelegramApiException $e) {
            if ($e->isRetryable() || $e->isRateLimited()) {
                // Temporary failure: keep what we know and try again on the next view.
                return $user->contact_method;
            }
            // Permanent refusal (account deleted, chat not found): no stale username or link is handed out.
            $changes = ['telegram_username' => null, 'contact_method' => null, 'contact_checked_at' => now()];
            $this->store($user, $changes);
            $user->forceFill($changes)->syncOriginal();

            return null;
        }

        $username = is_string($chat['username'] ?? null) && $chat['username'] !== '' ? mb_substr($chat['username'], 0, 64) : null;
        // ChatFullInfo.has_private_forwards is of type True: Telegram omits it unless forwards are restricted.
        $method = match (true) {
            $username !== null => 'username',
            empty($chat['has_private_forwards']) => 'link',
            default => null,
        };

        $changes = ['telegram_username' => $username, 'contact_method' => $method, 'contact_checked_at' => now()];
        if (! $this->store($user, $changes)) {
            // The account was deleted (or its Telegram account changed) while Telegram answered: nothing
            // is written back onto the anonymised row and no contact is handed out.
            return null;
        }
        $user->forceFill($changes)->syncOriginal();

        return $method;
    }

    /** Writes only onto the same live account the check started from. */
    private function store(User $user, array $changes): bool
    {
        return DB::table('users')->where('id', $user->id)->where('telegram_id', $user->telegram_id)
            ->where('status', '!=', 'deleted')->update($changes) === 1;
    }

    /**
     * What a mutual match may see: the @username and the profile URL, both null unless the member has
     * consented to contact sharing (members from the chat era stay hidden until they agree).
     *
     * @return array{username: string|null, url: string|null}
     */
    public function forMatch(User $partner): array
    {
        if (! $this->hasConsented($partner)) {
            return ['username' => null, 'url' => null];
        }
        $this->check($partner);

        return ['username' => filled($partner->telegram_username) ? $partner->telegram_username : null, 'url' => $this->url($partner)];
    }

    /** Telegram refused a tg://user button because of the member's privacy settings. */
    public static function isPrivacyRefusal(TelegramApiException $e): bool
    {
        return $e->errorCode === 400 && str_contains(strtolower($e->description), 'privacy');
    }

    public function hasConsented(User $user): bool
    {
        return $user->contact_consent_at !== null;
    }

    public function consent(User $user): void
    {
        $version = config('lovmi.legal.privacy_version');
        DB::transaction(function () use ($user, $version) {
            DB::table('users')->where('id', $user->id)->whereNull('contact_consent_at')->update(['contact_consent_at' => now()]);
            DB::table('legal_consents')->insertOrIgnore(['user_id' => $user->id, 'document' => 'contact_sharing', 'version' => $version, 'accepted_at' => now()]);
        });
        $user->refresh();
    }

    /** URL that opens the member's Telegram profile, or null. Never contains a phone number. */
    public function url(User $user): ?string
    {
        return match (true) {
            ! $this->hasConsented($user) => null,
            filled($user->telegram_username) => 'https://t.me/'.rawurlencode($user->telegram_username),
            $user->contact_method === 'link' && $user->telegram_id !== null => 'tg://user?id='.$user->telegram_id,
            default => null,
        };
    }
}
