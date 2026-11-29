<?php

namespace App\Telegram\Handlers;

use App\Enums\ModerationStatus;
use App\Enums\UserStatus;
use App\Services\ProfileService;
use App\Telegram\Context;
use App\Telegram\Keyboard;
use App\Telegram\ProfileCard;

class ProfileHandler
{
    public function __construct(private readonly ProfileService $profiles, private readonly ProfileCard $card) {}

    public function show(Context $ctx, ?string $prefix = null): void
    {
        $user = $ctx->user;
        $profile = $user->profile()->with(['photos', 'city'])->first();
        if ($profile === null) {
            app(MenuHandler::class)->show($ctx);

            return;
        }
        if ($profile->photos->isEmpty()) {
            // Should not happen for a published profile, but never leave the member without a way out.
            $ctx->setState('edit', 'photo_add');
            $ctx->send($ctx->t('profile.no_photos'));

            return;
        }

        $status = match (true) {
            $profile->moderation_status === ModerationStatus::Rejected => $ctx->t('profile.status_rejected', ['reason' => \App\Support\Html::e($profile->moderation_note ?? '')]),
            $profile->moderation_status === ModerationStatus::Held => $ctx->t('profile.status_held'),
            $profile->moderation_status === ModerationStatus::Resubmitted => $ctx->t('profile.status_resubmitted'),
            $user->status === UserStatus::Hidden => $ctx->t('profile.status_hidden'),
            $profile->moderation_status === ModerationStatus::Pending && config('lovmi.moderation.premoderation') => $ctx->t('profile.status_pending'),
            default => $ctx->t('profile.status_visible'),
        };
        $appealable = in_array($profile->moderation_status, [ModerationStatus::Rejected, ModerationStatus::Held, ModerationStatus::Resubmitted], true);

        if ($prefix) {
            $ctx->send($prefix);
        }
        // Sent separately: a 500-character bio plus a moderation note would exceed the 1024-character caption.
        $ctx->send($status, $appealable ? Keyboard::inline([[[$ctx->t('buttons.appeal'), 'ap:start']]]) : null);
        $ctx->sendPhoto($this->card->mainPhoto($profile), $this->card->caption($profile, $ctx->locale()), Keyboard::inline([
            [[$ctx->t('buttons.edit_name'), 'p:e:name'], [$ctx->t('buttons.edit_bio'), 'p:e:bio']],
            [[$ctx->t('buttons.edit_photos'), 'p:photos'], [$ctx->t('buttons.edit_location'), 'p:e:location']],
            [$user->status === UserStatus::Hidden ? [$ctx->t('buttons.show_profile'), 'acc:show'] : [$ctx->t('buttons.hide_profile'), 'acc:hide']],
            [[$ctx->t('buttons.preferences'), 's:main']],
        ]));
    }

    public function callback(Context $ctx, array $args): void
    {
        $action = $args[0] ?? 'view';

        if ($action === 'e' && in_array($args[1] ?? '', ['name', 'bio', 'location'], true)) {
            $ctx->setState('edit', $args[1]);
            app(RegistrationFlow::class)->prompt($ctx);

            return;
        }
        if ($action === 'photos') {
            $ctx->clearState();
            $this->photos($ctx);

            return;
        }
        if ($action === 'ph') {
            $this->photoAction($ctx, $args[1] ?? '', (int) ($args[2] ?? -1));

            return;
        }

        $ctx->clearState();
        $this->show($ctx);
    }

    /** Photo manager: one message per photo, each with its own controls. */
    public function photos(Context $ctx, ?string $prefix = null): void
    {
        $profile = $ctx->user->profile()->with('photos')->first();
        $photos = $profile->photos->values();
        $total = $photos->count();
        $max = (int) config('lovmi.profile.max_photos');

        if ($prefix) {
            $ctx->send($prefix);
        }

        foreach ($photos as $index => $photo) {
            $rows = [];
            $move = [];
            if ($index > 0) {
                $rows[] = [[$ctx->t('buttons.photo_main'), "p:ph:main:{$index}"]];
                $move[] = [$ctx->t('buttons.photo_earlier'), "p:ph:up:{$index}"];
            }
            if ($index < $total - 1) {
                $move[] = [$ctx->t('buttons.photo_later'), "p:ph:down:{$index}"];
            }
            $rows[] = $move;
            $last = [[$ctx->t('buttons.photo_replace'), "p:ph:rep:{$index}"]];
            if ($total > 1) {
                $last[] = [$ctx->t('buttons.photo_remove'), "p:ph:rm:{$index}"];
            }
            $rows[] = $last;

            $ctx->sendPhoto(
                $photo->telegram_file_id,
                $ctx->t($index === 0 ? 'profile.photo_caption_main' : 'profile.photo_caption', ['n' => $index + 1, 'total' => $total]),
                Keyboard::inline($rows),
            );
        }

        $rows = [];
        if ($total < $max) {
            $rows[] = [[$ctx->t('buttons.photo_add'), 'p:ph:add:0']];
        }
        $rows[] = [[$ctx->t('buttons.back_to_profile'), 'p:view']];
        $ctx->send($ctx->t('profile.photos_summary', ['count' => $total, 'max' => $max]), Keyboard::inline($rows));
    }

    private function photoAction(Context $ctx, string $action, int $index): void
    {
        // The index always refers to the member's own photo list; nothing else can be addressed.
        $profile = $ctx->user->profile()->first();
        $count = $profile->photos()->count();

        if ($action === 'add') {
            if ($count >= (int) config('lovmi.profile.max_photos')) {
                $ctx->answer($ctx->t('validation.photo_limit', ['max' => config('lovmi.profile.max_photos')]), true);

                return;
            }
            $ctx->setState('edit', 'photo_add');
            app(RegistrationFlow::class)->prompt($ctx);

            return;
        }

        if ($index < 0 || $index >= $count) {
            $ctx->answer($ctx->t('errors.expired'), true);

            return;
        }

        if ($action === 'rep') {
            $ctx->setState('edit', 'photo_replace', ['index' => $index]);
            app(RegistrationFlow::class)->prompt($ctx);

            return;
        }

        $done = match ($action) {
            'main' => $this->profiles->movePhoto($profile, $index, 0),
            'up' => $this->profiles->movePhoto($profile, $index, $index - 1),
            'down' => $this->profiles->movePhoto($profile, $index, $index + 1),
            'rm' => $this->profiles->removePhoto($profile, $index),
            default => false,
        };

        if (! $done) {
            $ctx->answer($ctx->t($action === 'rm' ? 'profile.photo_last' : 'errors.expired'), true);

            return;
        }

        $ctx->clearState();
        $this->photos($ctx, $ctx->t('profile.saved'));
    }
}
