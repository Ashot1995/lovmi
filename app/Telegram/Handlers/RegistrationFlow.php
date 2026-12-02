<?php

namespace App\Telegram\Handlers;

use App\Enums\Gender;
use App\Enums\InterestedIn;
use App\Models\City;
use App\Models\Profile;
use App\Services\ContentFilter;
use App\Services\Eligibility;
use App\Services\GeoService;
use App\Services\ProfileService;
use App\Services\ReferralService;
use App\Services\RegistrationTracker;
use App\Support\Html;
use App\Support\ProfileAttributes;
use App\Telegram\Context;
use App\Telegram\Keyboard;
use App\Telegram\PhotoBrowser;
use App\Telegram\ProfileCard;
use App\Telegram\TelegramApiException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Guided registration, and the same field steps reused for editing a published profile
 * (flow "edit"). Answers are written straight to the draft rows in PostgreSQL, and the current
 * step lives in conversation_states, so nothing is lost on restart.
 */
class RegistrationFlow
{
    public const STEPS = ['language', 'consent', 'name', 'age', 'gender', 'interest', 'location', 'photos', 'bio', 'intention', 'contact', 'preview'];

    /** Steps a member may reopen from the preview. */
    private const EDITABLE = ['name', 'age', 'gender', 'interest', 'location', 'photos', 'bio', 'intention'];

    public function __construct(
        private readonly ProfileService $profiles,
        private readonly ContentFilter $filter,
        private readonly ReferralService $referrals,
        private readonly GeoService $geo,
        private readonly ProfileCard $card,
    ) {}

    public function begin(Context $ctx): void
    {
        $ctx->setState('registration', 'language');
        $this->prompt($ctx);
    }

    public function languageChosen(Context $ctx): void
    {
        $this->advance($ctx);
    }

    public function callback(Context $ctx, array $args): void
    {
        $action = $args[0] ?? '';
        $arg = $args[1] ?? '';
        $user = $ctx->user;

        if ($action === 'begin' || $action === 'restart') {
            if ($user->isMember()) {
                return;
            }
            if ($action === 'restart') {
                app(RegistrationTracker::class)->ended($user, 'restarted');
                $this->profiles->discardDraft($user);
            }
            $ctx->removeButtons();
            $this->begin($ctx);

            return;
        }

        $state = $ctx->state();
        if ($state?->flow === 'registration') {
            app(RegistrationTracker::class)->activity($user);
        }
        if ($state === null || ! in_array($state->flow, ['registration', 'edit'], true)) {
            $ctx->answer($ctx->t('errors.expired'), true);

            return;
        }
        $step = $state->step;
        $isRegistration = $state->flow === 'registration';

        switch ($action) {
            case 'resume':
                $ctx->removeButtons();
                $this->prompt($ctx);

                return;

            case 'back':
                $ctx->removeButtons();
                $this->back($ctx);

                return;

            case 'accept':
                if ($isRegistration && $step === 'consent') {
                    $this->acceptConsent($ctx);
                }

                return;

            case 'underage':
                if ($isRegistration && $step === 'consent') {
                    $ctx->removeButtons();
                    $this->profiles->lockUnderage($user);
                    $ctx->send($ctx->t('registration.underage_locked'));
                }

                return;

            case 'agek':
                // The under-18 confirmation, in registration and when a published member edits their age.
                if ($step === 'age') {
                    $ctx->removeButtons();
                    if ($arg === 'yes' && isset($state->data['pending_age'])) {
                        if ($user->isMember()) {
                            // A published member says they are under 18: the account is closed like a deletion
                            // (matches ended, likes removed, Premium renewal stopped) and the lock is kept.
                            $locale = $ctx->locale();
                            $this->profiles->closeUnderageMember($user);
                            // The account row is anonymous now: the locale was taken first, the menu keyboard goes.
                            $ctx->tg->sendMessage($ctx->chatId, __('bot.account.underage_closed', [], $locale), Keyboard::remove());
                        } else {
                            $this->profiles->lockUnderage($user);
                            $ctx->send($ctx->t('registration.underage_locked'));
                        }
                    } else {
                        $this->setData($ctx, ['pending_age' => null]);
                        $this->prompt($ctx);
                    }
                }

                return;

            case 'g':
                if ($step === 'gender' && $isRegistration && ($gender = Gender::tryFrom($arg))) {
                    $this->profiles->setGender($this->profile($ctx), $gender);
                    $ctx->removeButtons();
                    $this->advance($ctx);
                }

                return;

            case 'i':
                if ($step === 'interest' && ($interest = InterestedIn::tryFrom($arg))) {
                    $this->profiles->setInterest($user->load('profile'), $interest);
                    $ctx->removeButtons();
                    $this->advance($ctx);
                }

                return;

            case 'c':
                if ($step === 'location' && in_array($arg, config('lovmi.countries'), true)) {
                    $this->chooseCountry($ctx, $arg);
                }

                return;

            case 'ct':
                if ($step === 'location' && ($city = City::query()->find((int) $arg))) {
                    $this->profiles->setCity($this->profile($ctx), $city);
                    $ctx->removeButtons();
                    $this->locationSaved($ctx);
                }

                return;

            case 'co':
                if ($step === 'location' && isset($state->data['country'])) {
                    $this->setData($ctx, ['sub' => 'city_text']);
                    $ctx->removeButtons();
                    $ctx->send($ctx->t('registration.city_text'));
                }

                return;

            case 'pd':
            case 'pskip':
                if ($step === 'photos') {
                    // Photos are optional. "Skip" with no photo is recorded for the registration funnel, so a
                    // skipped photo step is never mistaken for a registration abandoned there.
                    if ($this->profile($ctx)->photos()->count() < 1 && $isRegistration) {
                        app(RegistrationTracker::class)->skipped($user, 'photos');
                    }
                    self::closeAlbum($ctx);
                    $ctx->removeButtons();
                    $this->advance($ctx);
                }

                return;

            case 'padd':
                // Telegram has no button that opens the photo picker: explain how to send photos instead.
                if (in_array($step, ['photos', 'photo_add', 'photo_replace'], true)) {
                    $ctx->answer();
                    $ctx->send($ctx->t('photos.how_to_send', ['max' => config('lovmi.profile.max_photos')]));
                }

                return;

            case 'pv':
                if ($step === 'preview' && ($profile = $ctx->user->profile()->first())) {
                    app(PhotoBrowser::class)->navigate($ctx, $profile, (int) $arg, 'reg:pv');
                }

                return;

            case 'prm':
                if ($step === 'photos' && $isRegistration) {
                    $profile = $this->profile($ctx);
                    $this->profiles->removePhoto($profile, max(0, $profile->photos()->count() - 1));
                    $ctx->removeButtons();
                    $this->prompt($ctx);
                }

                return;

            case 'tgcheck':
                if ($step === 'contact') {
                    app(ContactHandler::class)->recheck($ctx, 'reg');
                }

                return;

            case 'tgok':
                if ($step === 'contact' && app(ContactHandler::class)->accept($ctx, 'reg')) {
                    $this->advance($ctx);
                }

                return;

            case 'in':
                // Optional: what the member is looking for (skippable, editable later in the profile).
                if ($step === 'intention') {
                    $this->profiles->setDetails($this->profile($ctx), ['intention' => $arg === 'skip' ? null : $arg]);
                    $ctx->removeButtons();
                    $this->advance($ctx);
                }

                return;

            case 'bs':
                if ($step === 'bio') {
                    $this->profiles->setBio($this->profile($ctx), null);
                    $ctx->removeButtons();
                    $this->advance($ctx);
                }

                return;

            case 'edit':
                if ($isRegistration && $step === 'preview') {
                    $ctx->removeButtons();
                    $rows = array_map(fn (string $field) => [[$ctx->t('fields.'.$field), 'reg:go:'.$field]], self::EDITABLE);
                    $rows[] = [[$ctx->t('buttons.back_to_preview'), 'reg:go:preview']];
                    $ctx->send($ctx->t('registration.choose_field'), Keyboard::inline($rows));
                }

                return;

            case 'go':
                if ($isRegistration && $step === 'preview' && (in_array($arg, self::EDITABLE, true) || $arg === 'preview')) {
                    $ctx->removeButtons();
                    $ctx->setState('registration', $arg, $arg === 'preview' ? [] : ['return' => true]);
                    $this->prompt($ctx);
                }

                return;

            case 'publish':
                if ($isRegistration && $step === 'preview') {
                    $this->publish($ctx);
                }

                return;

            case 'cancel':
                if ($isRegistration) {
                    $ctx->removeButtons();
                    $ctx->send($ctx->t('registration.cancel_confirm'), Keyboard::inline([
                        [[$ctx->t('buttons.yes_cancel'), 'reg:cancel_yes']],
                        [[$ctx->t('buttons.no_continue'), 'reg:resume']],
                    ]));
                }

                return;

            case 'cancel_yes':
                if ($isRegistration) {
                    $ctx->removeButtons();
                    app(RegistrationTracker::class)->ended($user, 'cancelled');
                    $this->profiles->discardDraft($user);
                    $ctx->send($ctx->t('registration.cancelled'), Keyboard::remove());
                }

                return;
        }
    }

    public function message(Context $ctx): void
    {
        $state = $ctx->state();
        if ($state?->flow === 'registration') {
            app(RegistrationTracker::class)->activity($ctx->user);
        }
        $text = $ctx->text();
        $message = $ctx->message ?? [];

        switch ($state->step) {
            case 'name':
                if ($text === null) {
                    $ctx->send($ctx->t('validation.text_expected'));

                    return;
                }
                $name = preg_replace('~\s+~u', ' ', $text);
                if ($error = $this->filter->name($name)) {
                    $ctx->send($ctx->t('validation.'.$error, ['min' => config('lovmi.profile.name_min'), 'max' => config('lovmi.profile.name_max')]));

                    return;
                }
                $this->profiles->setName($this->profile($ctx), $name);
                $this->advance($ctx);

                return;

            case 'age':
                // A whole number, 18–100 (registration and profile editing).
                $age = $text === null ? null : $this->profiles->parseAge($text);
                $verdict = $this->profiles->classifyAge($age);
                if ($verdict === ProfileService::AGE_INVALID) {
                    $ctx->send($ctx->t('validation.age', ['min' => (int) config('lovmi.min_age'), 'max' => (int) config('lovmi.max_age')]));

                    return;
                }
                if ($verdict === ProfileService::AGE_UNDERAGE) {
                    // Guard against typos before locking the account.
                    $this->setData($ctx, ['pending_age' => $age]);
                    // A published member is told beforehand that confirming closes the account.
                    $member = $ctx->user->isMember();
                    $ctx->send($ctx->t($member ? 'account.underage_close_confirm' : 'registration.underage_confirm', ['age' => $age]), Keyboard::inline([
                        [[$ctx->t($member ? 'buttons.underage_close_yes' : 'buttons.underage_yes'), 'reg:agek:yes']],
                        [[$ctx->t('buttons.underage_no'), 'reg:agek:no']],
                    ]));

                    return;
                }
                $this->profiles->setAge($this->profile($ctx), $age);
                $this->advance($ctx);

                return;

            case 'location':
                $this->locationMessage($ctx, $state->data);

                return;

            case 'height':
                $height = $text !== null && preg_match('/^\s*(\d{3})\s*(cm|см|սմ)?\s*$/iu', $text, $m) ? (int) $m[1] : null;
                if ($height === null || $height < ProfileAttributes::HEIGHT_MIN || $height > ProfileAttributes::HEIGHT_MAX) {
                    $ctx->send($ctx->t('details.height_invalid', ['min' => ProfileAttributes::HEIGHT_MIN, 'max' => ProfileAttributes::HEIGHT_MAX]));

                    return;
                }
                $this->profiles->setDetails($this->profile($ctx), ['height_cm' => $height]);
                $ctx->clearState();
                app(ProfileHandler::class)->details($ctx, 'det');

                return;

            case 'photo_add':
                // Text instead of a photo while adding photos: the member has moved on. Leave the add flow
                // (so later photos are never added by surprise) and show the photo manager.
                if (! isset($ctx->message['photo']) && $text !== null) {
                    self::closeAlbum($ctx);
                    $ctx->clearState();
                    app(ProfileHandler::class)->photos($ctx);

                    return;
                }
                $this->photoMessage($ctx, $state->step, $state->data);

                return;

            case 'photos':
            case 'photo_replace':
                $this->photoMessage($ctx, $state->step, $state->data);

                return;

            case 'bio':
                if ($text === null) {
                    $ctx->send($ctx->t('validation.text_expected'));

                    return;
                }
                if ($error = $this->filter->bio($text)) {
                    $ctx->send($ctx->t('validation.'.$error, ['max' => config('lovmi.profile.bio_max')]));

                    return;
                }
                $this->profiles->setBio($this->profile($ctx), $text);
                $this->advance($ctx);

                return;

            default:
                // Steps answered with buttons: show the question again.
                $this->prompt($ctx, $ctx->t('validation.use_buttons'));
        }
    }

    /** Sends the question for the current step. */
    public function prompt(Context $ctx, ?string $prefix = null): void
    {
        $state = $ctx->state();
        $step = $state->step;
        $isRegistration = $state->flow === 'registration';
        if ($isRegistration && $step !== 'preview') {
            // The funnel records when each question is shown, not only when it is answered. The preview is
            // recorded in preview(), once it is known to be shown (missing data sends the member back instead).
            app(RegistrationTracker::class)->presented($ctx->user, $step);
        }
        $back = [[$ctx->t('buttons.back'), 'reg:back']];
        $p = fn (string $text) => ($prefix ? $prefix."\n\n" : '').$text;
        $progress = $isRegistration && ($index = array_search($step, self::STEPS, true)) !== false && $step !== 'preview'
            ? $ctx->t('registration.progress', ['step' => $index + 1, 'total' => count(self::STEPS) - 1])."\n"
            : '';

        switch ($step) {
            case 'language':
                $ctx->send($p($ctx->t('registration.language')), Keyboard::inline([
                    [['Հայերեն', 'lang:hy'], ['Русский', 'lang:ru'], ['English', 'lang:en']],
                ]));
                break;

            case 'consent':
                $ctx->send($p($progress.$ctx->t('registration.consent')), Keyboard::inline([
                    [[$ctx->t('buttons.accept'), 'reg:accept']],
                    [[$ctx->t('buttons.read_terms'), 'info:terms'], [$ctx->t('buttons.read_privacy'), 'info:privacy']],
                    [[$ctx->t('buttons.under_18'), 'reg:underage']],
                    $back,
                ]));
                break;

            case 'name':
                $ctx->send($p($progress.$ctx->t('registration.name')), Keyboard::inline([$back]));
                break;

            case 'age':
                $ctx->send($p($progress.$ctx->t('registration.age', ['min' => (int) config('lovmi.min_age'), 'max' => (int) config('lovmi.max_age')])), Keyboard::inline([$back]));
                break;

            case 'gender':
                $ctx->send($p($progress.$ctx->t('registration.gender')), Keyboard::inline([
                    [[$ctx->t('gender.man'), 'reg:g:man'], [$ctx->t('gender.woman'), 'reg:g:woman']],
                    [[$ctx->t('gender.non_binary'), 'reg:g:non_binary']],
                    $back,
                ]));
                break;

            case 'interest':
                $ctx->send($p($progress.$ctx->t('registration.interest')), Keyboard::inline([
                    [[$ctx->t('interest.men'), 'reg:i:men'], [$ctx->t('interest.women'), 'reg:i:women']],
                    [[$ctx->t('interest.everyone'), 'reg:i:everyone']],
                    $back,
                ]));
                break;

            case 'location':
                $ctx->send($p($progress.$ctx->t('registration.location')), Keyboard::reply([
                    [['text' => $ctx->t('buttons.share_location'), 'request_location' => true]],
                    [$ctx->t('buttons.choose_city')],
                    [$ctx->t('buttons.back')],
                ], true));
                break;

            case 'photos':
                $count = $this->profile($ctx)->photos()->count();
                $max = (int) config('lovmi.profile.max_photos');
                $rows = [];
                if ($count < $max) {
                    $rows[] = [[$ctx->t('buttons.add_photo'), 'reg:padd']];
                }
                if ($count >= 1) {
                    $rows[] = [[$ctx->t('buttons.photos_done'), 'reg:pd']];
                    if ($isRegistration) {
                        $rows[] = [[$ctx->t('buttons.remove_last_photo'), 'reg:prm']];
                    }
                } else {
                    $rows[] = [[$ctx->t('buttons.skip_photos'), 'reg:pskip']];
                }
                $rows[] = $back;
                $ctx->send($p($progress.$ctx->t('registration.photos', ['count' => min($count, $max), 'max' => $max])), Keyboard::inline($rows));
                break;

            case 'photo_add':
                $left = max(0, (int) config('lovmi.profile.max_photos') - $this->profile($ctx)->photos()->count());
                $ctx->send($p($ctx->t('profile.send_photos', ['left' => $left])),
                    Keyboard::inline([[[$ctx->t('buttons.add_photo'), 'reg:padd']], [[$ctx->t('buttons.back_to_photos'), 'p:photos']]]));
                break;

            case 'photo_replace':
                $ctx->send($p($ctx->t('profile.send_photo')), Keyboard::inline([[[$ctx->t('buttons.add_photo'), 'reg:padd']], [[$ctx->t('buttons.back_to_photos'), 'p:photos']]]));
                break;

            case 'bio':
                $ctx->send($p($progress.$ctx->t('registration.bio', ['max' => config('lovmi.profile.bio_max')])), Keyboard::inline([
                    [[$ctx->t('buttons.skip_step'), 'reg:bs']],
                    $back,
                ]));
                break;

            case 'contact':
                app(ContactHandler::class)->prompt($ctx, 'reg', $progress !== '' ? trim($progress) : null);
                break;

            case 'intention':
                $rows = collect(ProfileAttributes::INTENTIONS)->map(fn ($code) => [$ctx->t('attr.intention.'.$code), 'reg:in:'.$code])
                    ->chunk(2)->map->values()->map->all()->values()->all();
                $rows[] = [[$ctx->t('buttons.skip_step'), 'reg:in:skip']];
                $rows[] = $back;
                $ctx->send($p($progress.$ctx->t('registration.intention')), Keyboard::inline($rows));
                break;

            case 'preview':
                $this->preview($ctx);
                break;
        }
    }

    private function acceptConsent(Context $ctx): void
    {
        $user = $ctx->user;
        $now = now();

        DB::transaction(function () use ($user, $now) {
            foreach ([
                'terms' => config('lovmi.legal.terms_version'),
                'privacy' => config('lovmi.legal.privacy_version'),
                'age_18' => config('lovmi.legal.terms_version'),
            ] as $document => $version) {
                DB::table('legal_consents')->insertOrIgnore([
                    'user_id' => $user->id, 'document' => $document, 'version' => $version, 'accepted_at' => $now,
                ]);
            }
            $this->profiles->ensureDraft($user);
            $this->referrals->markRegistered($user);
        });

        $ctx->removeButtons();
        $this->advance($ctx);
    }

    private function chooseCountry(Context $ctx, string $country): void
    {
        $this->setData($ctx, ['country' => $country, 'sub' => 'city']);
        $ctx->removeButtons();

        $cities = City::query()->where('country_code', $country)->orderByDesc('population')->limit(40)->get();
        if ($cities->isEmpty()) {
            $this->setData($ctx, ['sub' => 'city_text']);
            $ctx->send($ctx->t('registration.city_text'));

            return;
        }

        $rows = $cities->map(fn (City $city) => [$city->name($ctx->locale()), 'reg:ct:'.$city->id])->chunk(2)->map->values()->map->all()->values()->all();
        $rows[] = [[$ctx->t('buttons.other_city'), 'reg:co']];
        $ctx->send($ctx->t('registration.choose_city'), Keyboard::inline($rows));
    }

    private function locationMessage(Context $ctx, array $data): void
    {
        $message = $ctx->message ?? [];
        $text = $ctx->text();
        $location = $message['location'] ?? null;

        if (is_array($location)) {
            // Live locations are refused: Lovmi never tracks movement.
            if (isset($location['live_period']) || ! $this->geo->isValid($location['latitude'] ?? null, $location['longitude'] ?? null)) {
                $ctx->send($ctx->t('validation.location'));

                return;
            }
            $known = $this->profiles->setSharedLocation($this->profile($ctx), (float) $location['latitude'], (float) $location['longitude']);
            if ($known) {
                $this->locationSaved($ctx);
            } else {
                $this->countryPrompt($ctx, $ctx->t('registration.location_unknown_city'));
            }

            return;
        }

        if ($text === $ctx->t('buttons.back')) {
            $this->back($ctx);

            return;
        }
        if ($text === $ctx->t('buttons.choose_city')) {
            $this->countryPrompt($ctx, $ctx->t('registration.choose_country'));

            return;
        }
        if (($data['sub'] ?? null) === 'city_text' && isset($data['country']) && $text !== null) {
            $name = preg_replace('~\s+~u', ' ', $text);
            if (mb_strlen($name) < 2 || mb_strlen($name) > 60 || ! preg_match("~^[\p{L}\p{M}][\p{L}\p{M} .'’-]*$~u", $name)) {
                $ctx->send($ctx->t('validation.city'));

                return;
            }
            // Typing the name of a known city selects that city.
            $city = City::query()->where('country_code', $data['country'])
                ->where(fn ($q) => $q->whereRaw('lower(name_en) = ?', [mb_strtolower($name)])
                    ->orWhereRaw('lower(name_hy) = ?', [mb_strtolower($name)])
                    ->orWhereRaw('lower(name_ru) = ?', [mb_strtolower($name)]))->first();
            $city ? $this->profiles->setCity($this->profile($ctx), $city)
                  : $this->profiles->setManualCity($this->profile($ctx), $data['country'], $name);
            $this->locationSaved($ctx);

            return;
        }

        $this->prompt($ctx, $ctx->t('validation.location'));
    }

    private function countryPrompt(Context $ctx, string $text): void
    {
        $rows = collect(config('lovmi.countries'))->map(fn (string $code) => [$ctx->t('countries.'.$code), 'reg:c:'.$code])
            ->chunk(2)->map->values()->map->all()->values()->all();
        $ctx->send($text, Keyboard::inline($rows));
    }

    private function locationSaved(Context $ctx): void
    {
        $profile = $this->profile($ctx)->load('city');
        $place = $profile->cityLabel($ctx->locale()) ?? $ctx->t('countries.'.$profile->country_code);
        $keyboard = $ctx->user->isMember() ? app(MenuHandler::class)->keyboard($ctx) : Keyboard::remove();
        $ctx->send($ctx->t('registration.location_saved', ['place' => Html::e($place)]), $keyboard);
        $this->advance($ctx);
    }

    private function photoMessage(Context $ctx, string $step, array $data): void
    {
        $message = $ctx->message ?? [];
        $group = is_string($message['media_group_id'] ?? null) ? $message['media_group_id'] : null;

        if (! isset($message['photo']) || ! is_array($message['photo'])) {
            $asFile = isset($message['document']) || isset($message['video']) || isset($message['animation']);
            if ($step === 'photos' && ! $asFile) {
                // The photo step is optional: say so, with the way on.
                $hasPhotos = $this->profile($ctx)->photos()->exists();
                $ctx->send($ctx->t('photos.expected_or_skip'), Keyboard::inline([[$hasPhotos
                    ? [$ctx->t('buttons.photos_done'), 'reg:pd'] : [$ctx->t('buttons.skip_photos'), 'reg:pskip']]]));

                return;
            }
            $ctx->send($ctx->t($asFile ? 'validation.photo_as_photo' : 'validation.photo_expected'));

            return;
        }

        $profile = $this->profile($ctx);
        $max = (int) config('lovmi.profile.max_photos');

        if ($step === 'photo_replace') {
            $result = $this->profiles->addPhoto($profile, $message['photo'], (int) ($data['index'] ?? 0));
            if ($result !== 'added') {
                $ctx->send($ctx->t('validation.photo_'.$result, ['max' => $max, 'min' => config('lovmi.profile.photo_min_side')]));

                return;
            }
            if ($group !== null) {
                // A replacement takes one photo: the rest of an album sent here is ignored, not added.
                Cache::put(self::albumKey($ctx, $group).':ignore', true, now()->addMinutes(5));
            }
            $ctx->clearState();
            app(ProfileHandler::class)->photos($ctx, $ctx->t($group !== null ? 'photos.replaced_first_of_album' : 'profile.photo_saved'));

            return;
        }

        $result = $this->profiles->addPhoto($profile, $message['photo']);
        $count = $profile->photos()->count();
        $done = $step === 'photos' ? 'reg:pd' : 'p:photos';
        $rows = [];
        if ($count < $max) {
            $rows[] = [[$ctx->t('buttons.add_photo'), 'reg:padd']];
        }
        if ($count >= 1) {
            $rows[] = [[$ctx->t('buttons.photos_done'), $done]];
        } elseif ($step === 'photos') {
            $rows[] = [[$ctx->t('buttons.skip_photos'), 'reg:pskip']];
        }

        if ($group === null) {
            // A single photo: confirm it, or say why it was not added (the step stays open for another try).
            if ($result !== 'added') {
                $ctx->send($ctx->t('validation.photo_'.$result, ['max' => $max, 'min' => config('lovmi.profile.photo_min_side')]),
                    $count >= 1 ? Keyboard::inline($rows) : null);

                return;
            }
            $ctx->send($this->photoReceipt($ctx, ['added' => 1, 'failed' => []], $count, $max), Keyboard::inline($rows));

            return;
        }

        // An album arrives as one message per photo (same media_group_id, no "last photo" marker): one
        // confirmation per album, updated as each photo is saved.
        $key = self::albumKey($ctx, $group);
        Cache::put('lovmi:album:last:'.$ctx->user->id, $group, now()->addMinutes(5));
        $receipt = Cache::get($key, ['added' => 0, 'failed' => [], 'message_id' => null]);
        if ($result === 'added') {
            $receipt['added']++;
        } else {
            $receipt['failed'][$result] = ($receipt['failed'][$result] ?? 0) + 1;
        }
        $text = $this->photoReceipt($ctx, $receipt, $count, $max);
        $edited = false;
        if ($receipt['message_id'] !== null) {
            try {
                $ctx->tg->editText($ctx->chatId, (int) $receipt['message_id'], $text, Keyboard::inline($rows));
                $edited = true;
            } catch (TelegramApiException $e) {
                if ($e->isRateLimited()) {
                    // Photos of an album arrive quickly: the photo is saved, the next one updates the receipt.
                    $edited = true;
                } elseif (! $e->isStaleInteraction()) {
                    throw $e;
                } else {
                    $edited = str_contains(strtolower($e->description), 'not modified');
                }
            }
        }
        if (! $edited) {
            $sent = $ctx->send($text, Keyboard::inline($rows));
            $receipt['message_id'] = $sent['message_id'] ?? null;
        }
        Cache::put($key, $receipt, now()->addMinutes(5));
    }

    /** @param  array{added: int, failed: array<string, int>}  $receipt */
    private function photoReceipt(Context $ctx, array $receipt, int $count, int $max): string
    {
        $lines = [];
        if ($receipt['added'] > 0) {
            $lines[] = $ctx->t('photos.added', ['added' => $receipt['added'], 'count' => $count, 'max' => $max]);
        }
        foreach ($receipt['failed'] as $reason => $times) {
            $lines[] = '⚠️ '.$ctx->t('validation.photo_'.$reason, ['max' => $max, 'min' => config('lovmi.profile.photo_min_side')])
                .($times > 1 ? ' (×'.$times.')' : '');
        }
        $lines[] = '';
        $lines[] = $ctx->t(match (true) {
            $count >= $max => 'photos.full',
            $count === 0 => 'photos.none_added',
            default => 'photos.send_more_or_done',
        });

        return implode("\n", $lines);
    }

    public static function albumKey(Context $ctx, string $group): string
    {
        return 'lovmi:album:'.$ctx->user->id.':'.substr(sha1($group), 0, 16);
    }

    /**
     * "Done", "Skip" or leaving while an album is still arriving: its remaining photos are ignored quietly
     * instead of reaching the next step (or being added after the member finished).
     */
    public static function closeAlbum(Context $ctx): void
    {
        $group = Cache::pull('lovmi:album:last:'.$ctx->user->id);
        if (is_string($group)) {
            Cache::put(self::albumKey($ctx, $group).':ignore', true, now()->addMinutes(5));
        }
    }

    /**
     * Photos of an album that was closed (Done, Skip, or a replacement that took one photo), or of the album the
     * member was uploading that arrive after they left the photo step by any other way (Back, a command, the
     * menu): ignored quietly instead of reaching another step.
     */
    public static function isIgnoredAlbumPhoto(Context $ctx): bool
    {
        $group = $ctx->message['media_group_id'] ?? null;
        if (! is_string($group) || ! isset($ctx->message['photo'])) {
            return false;
        }
        if (Cache::has(self::albumKey($ctx, $group).':ignore')) {
            return true;
        }
        $state = $ctx->state();
        $atPhotoStep = $state !== null && in_array($state->flow, ['registration', 'edit'], true)
            && in_array($state->step, ['photos', 'photo_add', 'photo_replace'], true);

        return ! $atPhotoStep && Cache::get('lovmi:album:last:'.$ctx->user->id) === $group;
    }

    private function preview(Context $ctx): void
    {
        $profile = $this->profile($ctx)->load(['photos', 'city']);
        $missing = $this->profiles->missingRequirements($ctx->user);

        if ($missing !== []) {
            // Something mandatory is still missing: go to the first such step instead.
            $step = ['name' => 'name', 'age' => 'age', 'gender' => 'gender', 'interest' => 'interest', 'location' => 'location', 'photos' => 'photos', 'contact' => 'contact'][$missing[0]];
            $ctx->setState('registration', $step, ['return' => true]);
            $this->prompt($ctx, $ctx->t('registration.missing', ['field' => $ctx->t('fields.'.$step)]));

            return;
        }

        if ($ctx->state()?->flow === 'registration') {
            app(RegistrationTracker::class)->presented($ctx->user, 'preview');
        }
        $ctx->send($ctx->t('registration.preview_intro'));
        $ctx->sendCard($this->card->mainPhoto($profile), $this->card->caption($profile, $ctx->locale()),
            Keyboard::inline([PhotoBrowser::row($ctx, 'reg:pv', $profile->photos->count())]));
        if ($profile->photos->isEmpty()) {
            $ctx->send($ctx->t('registration.preview_no_photo'));
        }
        $ctx->send($ctx->t('registration.preview_question'), Keyboard::inline([
            [[$ctx->t('buttons.publish'), 'reg:publish']],
            [[$ctx->t('buttons.edit_profile'), 'reg:edit']],
            [[$ctx->t('buttons.cancel_registration'), 'reg:cancel']],
        ]));
    }

    private function publish(Context $ctx): void
    {
        if (! $this->profiles->publish($ctx->user)) {
            $ctx->answer($ctx->t('registration.publish_failed'), true);
            $this->preview($ctx);

            return;
        }

        $ctx->removeButtons();
        $ctx->user->refresh();
        $ctx->clearState();
        // Held at publish (open reports carried over from an earlier account): never claim the profile is live.
        $held = ! in_array($ctx->user->profile?->fresh()?->moderation_status?->value, app(Eligibility::class)->visibleModerationStatuses(), true);
        app(MenuHandler::class)->show($ctx, $ctx->t($held || config('lovmi.moderation.premoderation') ? 'registration.published_premoderation' : 'registration.published'));
    }

    private function advance(Context $ctx): void
    {
        $state = $ctx->state();

        if ($state->flow === 'edit') {
            $ctx->clearState();
            app(ProfileHandler::class)->show($ctx, $ctx->t('profile.saved'));

            return;
        }

        $index = array_search($state->step, self::STEPS, true);
        $next = ($state->data['return'] ?? false) ? 'preview' : self::STEPS[min($index + 1, count(self::STEPS) - 1)];
        $ctx->setState('registration', $next);
        $this->prompt($ctx);
    }

    private function back(Context $ctx): void
    {
        $state = $ctx->state();

        if ($state->flow === 'edit') {
            $ctx->clearState();
            // Restores the main keyboard that the location step replaced.
            app(MenuHandler::class)->show($ctx, $ctx->t('common.cancelled'));

            return;
        }
        if ($state->data['return'] ?? false) {
            $ctx->setState('registration', 'preview');
            $this->prompt($ctx);

            return;
        }

        $index = max(0, (int) array_search($state->step, self::STEPS, true) - 1);
        $extra = $state->step === 'location' ? Keyboard::remove() : null;
        if ($extra) {
            $ctx->send($ctx->t('common.ok'), $extra);
        }
        $ctx->setState('registration', self::STEPS[$index]);
        $this->prompt($ctx);
    }

    private function setData(Context $ctx, array $changes): void
    {
        $state = $ctx->state();
        $ctx->setState($state->flow, $state->step, array_filter(array_merge($state->data ?? [], $changes), fn ($value) => $value !== null));
    }

    private function profile(Context $ctx): Profile
    {
        return $this->profiles->ensureDraft($ctx->user);
    }
}
