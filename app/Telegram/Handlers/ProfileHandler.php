<?php

namespace App\Telegram\Handlers;

use App\Enums\ModerationStatus;
use App\Enums\UserStatus;
use App\Services\ProfileService;
use App\Support\Html;
use App\Support\ProfileAttributes;
use App\Telegram\Context;
use App\Telegram\Keyboard;
use App\Telegram\PhotoBrowser;
use App\Telegram\ProfileCard;
use App\Telegram\TelegramApiException;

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

        $status = match (true) {
            $profile->moderation_status === ModerationStatus::Rejected => $ctx->t('profile.status_rejected', ['reason' => Html::e($profile->moderation_note ?? '')]),
            $profile->moderation_status === ModerationStatus::Held => $ctx->t('profile.status_held'),
            $profile->moderation_status === ModerationStatus::Resubmitted => $ctx->t('profile.status_resubmitted'),
            $user->status === UserStatus::Hidden => $ctx->t('profile.status_hidden'),
            $user->contact_consent_at === null || $user->contact_method === null => $ctx->t('profile.status_no_contact'),
            $profile->moderation_status === ModerationStatus::Pending && config('lovmi.moderation.premoderation') => $ctx->t('profile.status_pending'),
            default => $ctx->t('profile.status_visible'),
        };
        $appealable = in_array($profile->moderation_status, [ModerationStatus::Rejected, ModerationStatus::Held, ModerationStatus::Resubmitted], true);

        if ($prefix) {
            $ctx->send($prefix);
        }
        // Sent separately: a 500-character bio plus a moderation note would exceed the 1024-character caption.
        $ctx->send($status, $appealable ? Keyboard::inline([[[$ctx->t('buttons.appeal'), 'ap:start']]]) : null);
        if ($profile->photos->isEmpty()) {
            // Photos are optional: others see the default avatar. A gentle hint, with the way to add one.
            $ctx->send($ctx->t('profile.no_photos'), Keyboard::inline([[[$ctx->t('buttons.add_photo'), 'p:ph:add:0']]]));
        }
        $ctx->sendCard($this->card->mainPhoto($profile), $this->card->caption($profile, $ctx->locale()), Keyboard::inline([
            PhotoBrowser::row($ctx, 'p:pv', $profile->photos->count()),
            [[$ctx->t('buttons.edit_name'), 'p:e:name'], [$ctx->t('buttons.edit_age'), 'p:e:age']],
            [[$ctx->t('buttons.edit_bio'), 'p:e:bio'], [$ctx->t('buttons.edit_photos'), 'p:photos']],
            [[$ctx->t('buttons.edit_location'), 'p:e:location']],
            [$user->status === UserStatus::Hidden ? [$ctx->t('buttons.show_profile'), 'acc:show'] : [$ctx->t('buttons.hide_profile'), 'acc:hide']],
            [[$ctx->t('buttons.more_about_me'), 'p:det'], [$ctx->t('buttons.preferences'), 's:main']],
        ]));
    }

    public function callback(Context $ctx, array $args): void
    {
        $action = $args[0] ?? 'view';

        if ($action === 'e' && in_array($args[1] ?? '', ['name', 'age', 'bio', 'location'], true)) {
            $ctx->setState('edit', $args[1]);
            app(RegistrationFlow::class)->prompt($ctx);

            return;
        }
        if (in_array($action, ['det', 'in', 'hgt', 'lg', 'it'], true)) {
            $this->details($ctx, $action, $args[1] ?? null);

            return;
        }
        if ($action === 'photos') {
            RegistrationFlow::closeAlbum($ctx);
            $ctx->clearState();
            $this->photos($ctx);

            return;
        }
        if ($action === 'pv') {
            // The member's own photos only: the profile comes from the member, never from the button.
            $profile = $ctx->user->profile()->first();
            $profile ? app(PhotoBrowser::class)->navigate($ctx, $profile, (int) ($args[1] ?? 0), 'p:pv') : $ctx->answer();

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
            // Photos are optional: any photo can be removed, the last one too.
            $rows[] = [[$ctx->t('buttons.photo_replace'), "p:ph:rep:{$index}"], [$ctx->t('buttons.photo_remove'), "p:ph:rm:{$index}"]];

            $ctx->sendPhoto(
                $photo->telegram_file_id,
                $ctx->t(match (true) {
                    $index === 0 => 'profile.photo_caption_main',
                    // Kept from when more photos were allowed: stored, but not shown to others.
                    $index >= $max => 'profile.photo_caption_hidden',
                    default => 'profile.photo_caption',
                }, ['n' => $index + 1, 'total' => $total]),
                Keyboard::inline($rows),
            );
        }

        $rows = [];
        if ($total < $max) {
            $rows[] = [[$ctx->t('buttons.add_photo'), 'p:ph:add:0']];
        }
        $rows[] = [[$ctx->t('buttons.back_to_profile'), 'p:view']];
        // More than the maximum: kept from when more photos were allowed (nothing is deleted); only the first
        // ones are shown, and that is what the summary explains.
        $text = $ctx->t(match (true) {
            $total === 0 => 'profile.photos_none',
            $total > $max => 'profile.photos_over_limit',
            default => 'profile.photos_summary',
        }, ['count' => $total, 'max' => $max, 'extra' => $total - $max]);
        $ctx->send($text, Keyboard::inline($rows));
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
            $ctx->answer($ctx->t('errors.expired'), true);

            return;
        }

        $ctx->clearState();
        $this->photos($ctx, $ctx->t('profile.saved'));
    }

    /** "More about me": intention, height, languages, interests (all optional, from fixed lists). */
    public function details(Context $ctx, string $action, ?string $arg = null): void
    {
        $profile = $ctx->user->profile()->first();
        if ($profile === null) {
            return;
        }
        $A = ProfileAttributes::class;
        // Leaving the height prompt by any other button must not keep reading later text as a height.
        if ($action !== 'hgt' && $ctx->state()?->flow === 'edit' && $ctx->state()?->step === 'height') {
            $ctx->clearState();
        }

        switch ($action) {
            case 'in':
                $this->profiles->setDetails($profile, ['intention' => $arg === 'none' ? null : $arg]);
                break;
            case 'hgt':
                if ($arg === 'clear') {
                    $ctx->clearState();
                    $this->profiles->setDetails($profile, ['height_cm' => null]);
                    break;
                }
                $ctx->setState('edit', 'height');
                $ctx->send($ctx->t('details.height_prompt', ['min' => $A::HEIGHT_MIN, 'max' => $A::HEIGHT_MAX]),
                    Keyboard::inline([[[$ctx->t('details.clear'), 'p:hgt:clear'], [$ctx->t('buttons.back'), 'p:det']]]));

                return;
            case 'lg':
                if ($arg !== null && in_array($arg, $A::LANGUAGES, true)) {
                    $current = $profile->languages ?? [];
                    $this->profiles->setDetails($profile, ['languages' => in_array($arg, $current, true) ? array_diff($current, [$arg]) : [...$current, $arg]]);
                }
                $this->toggles($ctx, 'lg', $A::LANGUAGES, $profile->fresh()->languages ?? [], 'attr.language.', 'details.languages_prompt');

                return;
            case 'it':
                if ($arg !== null && in_array($arg, $A::INTERESTS, true)) {
                    $current = $profile->interests ?? [];
                    if (! in_array($arg, $current, true) && count($current) >= $A::MAX_INTERESTS) {
                        $ctx->answer($ctx->t('details.interests_max', ['max' => $A::MAX_INTERESTS]), true);
                    } else {
                        $this->profiles->setDetails($profile, ['interests' => in_array($arg, $current, true) ? array_diff($current, [$arg]) : [...$current, $arg]]);
                    }
                }
                $this->toggles($ctx, 'it', $A::INTERESTS, $profile->fresh()->interests ?? [], 'attr.interest.', 'details.interests_prompt');

                return;
        }

        $profile->refresh();
        $rows = collect($A::INTENTIONS)->map(fn ($code) => [($profile->intention === $code ? '✅ ' : '').$ctx->t('attr.intention.'.$code), 'p:in:'.$code])
            ->chunk(2)->map->values()->map->all()->values()->all();
        $rows[] = [[$ctx->t('details.height_button', ['value' => $profile->height_cm ? $ctx->t('attr.height', ['cm' => $profile->height_cm]) : '—']), 'p:hgt']];
        $rows[] = [[$ctx->t('details.languages_button'), 'p:lg'], [$ctx->t('details.interests_button'), 'p:it']];
        $rows[] = [[$ctx->t('buttons.back_to_profile'), 'p:view']];
        $ctx->removeButtons();
        $ctx->send($ctx->t('details.title'), Keyboard::inline($rows));
    }

    private function toggles(Context $ctx, string $prefix, array $catalogue, array $selected, string $labelKey, string $promptKey): void
    {
        $rows = collect($catalogue)->map(fn ($code) => [(in_array($code, $selected, true) ? '✅ ' : '').$ctx->t($labelKey.$code), "p:{$prefix}:{$code}"])
            ->chunk(2)->map->values()->map->all()->values()->all();
        $rows[] = [[$ctx->t('buttons.back'), 'p:det']];
        if ($id = $ctx->callbackMessageId()) {
            try {
                $ctx->tg->editText($ctx->chatId, $id, $ctx->t($promptKey), Keyboard::inline($rows));

                return;
            } catch (TelegramApiException) {
                // fall through and send a new message
            }
        }
        $ctx->send($ctx->t($promptKey), Keyboard::inline($rows));
    }
}
