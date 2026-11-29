<?php

namespace App\Http\Controllers\Admin;

use App\Filament\Support\Access;
use App\Models\ProfilePhoto;
use App\Services\AuditLogger;
use App\Telegram\TelegramClient;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Streams a member photo to an authorised administrator. The bytes are fetched server-side;
 * neither the bot token nor any Telegram URL or file id is ever sent to the browser.
 */
class PhotoController
{
    public function __invoke(ProfilePhoto $photo, TelegramClient $telegram): Response
    {
        abort_unless(Access::canAny('users.view', 'profiles.review'), 403);

        try {
            $bytes = $telegram->downloadFile($photo->telegram_file_id);
        } catch (Throwable) {
            // The client already logs (redacted). Never surface an upstream message: it may contain the tokenised URL.
            $bytes = null;
        }

        abort_if($bytes === null || $bytes === '', 404);

        // Viewing a member's photos is access to personal data and is recorded like a profile view: once
        // per administrator and profile every 10 minutes (a review page shows many photos at once).
        $admin = Access::admin();
        if (Cache::add('lovmi:audit:photo:'.($admin?->id).':'.$photo->profile_id, 1, now()->addMinutes(10))) {
            app(AuditLogger::class)->log('photo.view', $photo, ['profile_id' => $photo->profile_id]);
        }

        return response($bytes, 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Length' => (string) strlen($bytes),
            // Not cached: the image must not stay in the browser after sign-out.
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
            'Content-Security-Policy' => "default-src 'none'",
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
