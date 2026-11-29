<?php

namespace Tests\Feature\Bot;

use App\Enums\UserStatus;
use App\Models\City;
use App\Models\ConversationState;
use App\Models\LegalConsent;
use App\Models\Like;
use App\Models\Profile;
use App\Models\User;
use App\Services\ProfileService;
use App\Telegram\Handlers\RegistrationFlow;
use App\Telegram\Router;
use App\Telegram\UpdateProcessor;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const TG = 7_000_000_001;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeTelegram();
    }

    private function user(): User
    {
        return User::query()->where('telegram_id', self::TG)->firstOrFail();
    }

    private function untilName(string $language = 'en'): void
    {
        $this->sendText(self::TG, '/start');
        $this->tap(self::TG, 'reg:begin');
        $this->tap(self::TG, 'lang:'.$language);
        $this->tap(self::TG, 'reg:accept');
    }

    private function completeUntilPreview(): void
    {
        $this->untilName();
        $this->sendText(self::TG, 'Anna');
        $this->sendText(self::TG, '14.03.1998');
        $this->tap(self::TG, 'reg:g:woman');
        $this->tap(self::TG, 'reg:i:men');
        $this->sendText(self::TG, '🏙 Choose a city');
        $this->tap(self::TG, 'reg:c:AM');
        $this->tap(self::TG, 'reg:ct:'.City::query()->where('name_en', 'Yerevan')->value('id'));
        $this->sendPhoto(self::TG, 'photo-one');
        $this->tap(self::TG, 'reg:pd');
        $this->sendText(self::TG, 'I enjoy travelling, music and meeting new people.');
        // Optional step added with the profile attributes: what the member is looking for.
        $this->tap(self::TG, 'reg:in:serious');
        // Consent to show the Telegram profile to mutual matches (matches talk on Telegram).
        $this->tap(self::TG, 'reg:tgok');
    }

    public function test_start_shows_localized_welcome_with_three_buttons(): void
    {
        $this->sendText(self::TG, '/start');

        $this->assertSent('Welcome to Lovmi');
        $buttons = collect($this->telegramCalls('sendMessage')[0][1]['reply_markup']['inline_keyboard'])->flatten(1)->pluck('callback_data')->all();
        $this->assertSame(['reg:begin', 'info:how', 'info:safety'], $buttons);
        $this->assertSame(UserStatus::Registering, $this->user()->status);
    }

    public function test_telegram_language_is_only_a_suggestion(): void
    {
        $this->sendText(self::TG, '/start', ['language_code' => 'ru']);
        $this->assertSent('Добро пожаловать');
        $this->assertNull($this->user()->locale);

        $this->tap(self::TG, 'reg:begin');
        $this->tap(self::TG, 'lang:hy');
        $this->assertSame('hy', $this->user()->locale);
    }

    public function test_successful_registration_publishes_profile(): void
    {
        $this->completeUntilPreview();

        $this->assertSent('exactly as other people will see it');
        $this->assertSent('<b>Anna, '.now()->diffInYears('1998-03-14', true) % 100);
        $this->assertSame(UserStatus::Registering, $this->user()->status);

        $this->tap(self::TG, 'reg:publish');

        $user = $this->user();
        $this->assertSame(UserStatus::Active, $user->status);
        $this->assertNotNull($user->registered_at);
        $profile = $user->profile;
        $this->assertTrue($profile->is_complete);
        $this->assertSame('Anna', $profile->display_name);
        $this->assertSame('1998-03-14', $profile->birth_date->toDateString());
        $this->assertSame('AM', $profile->country_code);
        $this->assertSame(1, $profile->photos()->count());
        $this->assertSame('big-photo-one', $profile->photos()->first()->telegram_file_id);
        $this->assertSame('men', $user->preferences->interested_in->value);
        $this->assertNull(ConversationState::query()->where('user_id', $user->id)->first());
        $this->assertSent('Your profile is live');
    }

    public function test_legal_consent_versions_and_timestamps_are_stored(): void
    {
        $this->untilName();

        $consents = LegalConsent::query()->where('user_id', $this->user()->id)->get()->keyBy('document');
        $this->assertEqualsCanonicalizing(['terms', 'privacy', 'age_18'], $consents->keys()->all());
        $this->assertSame(config('lovmi.legal.privacy_version'), $consents['privacy']->version);
        $this->assertNotNull($consents['terms']->accepted_at);
    }

    public function test_cannot_skip_consent(): void
    {
        $this->sendText(self::TG, '/start');
        $this->tap(self::TG, 'reg:begin');
        $this->tap(self::TG, 'lang:en');
        // Tries to jump ahead without accepting.
        $this->sendText(self::TG, 'Anna');
        $this->tap(self::TG, 'reg:g:woman');
        $this->tap(self::TG, 'reg:publish');

        $this->assertSame(0, LegalConsent::query()->count());
        $this->assertSame(0, Profile::query()->count());
        $this->assertSame('consent', $this->user()->conversationState->step);
    }

    public function test_declaring_under_18_locks_registration(): void
    {
        $this->sendText(self::TG, '/start');
        $this->tap(self::TG, 'reg:begin');
        $this->tap(self::TG, 'lang:en');
        $this->tap(self::TG, 'reg:underage');

        $this->assertNotNull($this->user()->underage_locked_at);
        $this->assertSent('only for people aged 18 or older');

        // Cannot simply start again.
        $this->sendText(self::TG, '/start');
        $this->tap(self::TG, 'reg:begin');
        $this->tap(self::TG, 'reg:accept');
        $this->assertSame(0, Profile::query()->count());
        $this->assertNull(ConversationState::query()->first());
        $this->assertSame(UserStatus::Registering, $this->user()->status);
    }

    public function test_underage_birth_date_is_rejected_after_confirmation(): void
    {
        $this->untilName();
        $this->sendText(self::TG, 'Anna');
        $this->sendText(self::TG, now()->subYears(16)->format('d.m.Y'));

        $this->assertSent('Is that correct?');
        $this->assertNull($this->user()->underage_locked_at);
        $this->assertNull($this->user()->profile->birth_date);

        $this->tap(self::TG, 'reg:agek:yes');
        $this->assertNotNull($this->user()->underage_locked_at);
        $this->assertSame(0, Profile::query()->count());
    }

    public function test_underage_typo_can_be_corrected(): void
    {
        $this->untilName();
        $this->sendText(self::TG, 'Anna');
        $this->sendText(self::TG, now()->subYears(10)->format('d.m.Y'));
        $this->tap(self::TG, 'reg:agek:no');
        $this->sendText(self::TG, '01.01.1995');

        $this->assertNull($this->user()->underage_locked_at);
        $this->assertSame('1995-01-01', $this->user()->profile->birth_date->toDateString());
        $this->assertSame('gender', $this->user()->conversationState->step);
    }

    public function test_day_before_18th_birthday_is_underage_and_birthday_is_adult(): void
    {
        $service = app(ProfileService::class);
        $today = CarbonImmutable::today('UTC');

        $this->assertSame('underage', $service->classifyBirthDate($today->subYears(18)->addDay()));
        $this->assertSame('ok', $service->classifyBirthDate($today->subYears(18)));
    }

    public function test_invalid_dates_are_rejected(): void
    {
        $this->untilName();
        $this->sendText(self::TG, 'Anna');

        foreach (['31.02.1998', 'yesterday', '1998-03-14x', '14.13.1998', '01.01.1850', now()->addYear()->format('d.m.Y')] as $input) {
            $this->sendText(self::TG, $input);
            $this->assertSame('birth_date', $this->user()->conversationState->step, $input);
        }
        $this->assertNull($this->user()->profile->birth_date);
        $this->assertSent('does not look like a valid date');
    }

    public function test_invalid_names_are_rejected(): void
    {
        $this->untilName();

        foreach (['A', str_repeat('x', 31), 'Anna123', 'visit t.me/spam', '@anna_handle', 'Anna 🙂'] as $name) {
            $this->sendText(self::TG, $name);
            $this->assertSame('name', $this->user()->conversationState->step, $name);
        }
        $this->sendText(self::TG, 'Աննա-Մարիա');
        $this->assertSame('Աննա-Մարիա', $this->user()->profile->display_name);
    }

    public function test_photo_is_required_and_invalid_photos_are_rejected(): void
    {
        $this->untilName();
        $this->sendText(self::TG, 'Anna');
        $this->sendText(self::TG, '14.03.1998');
        $this->tap(self::TG, 'reg:g:woman');
        $this->tap(self::TG, 'reg:i:men');
        $this->sendText(self::TG, '🏙 Choose a city');
        $this->tap(self::TG, 'reg:c:AM');
        $this->tap(self::TG, 'reg:ct:'.City::query()->value('id'));

        // Finishing without a photo is refused.
        $this->tap(self::TG, 'reg:pd');
        $this->assertSame('photos', $this->user()->conversationState->step);

        // A document, a tiny image and plain text are not accepted as photos.
        $this->sendMessagePayload(self::TG, ['document' => ['file_id' => 'doc', 'file_unique_id' => 'd', 'mime_type' => 'application/x-msdownload']]);
        $this->assertSent('as a photo, not as a file');
        $this->sendPhoto(self::TG, 'tiny', 100, 100);
        $this->assertSent('too small');
        $this->sendText(self::TG, 'no photo');
        $this->assertSame(0, $this->user()->profile->photos()->count());

        // Publishing is impossible without a photo even by calling the action directly.
        $this->assertFalse(app(ProfileService::class)->publish($this->user()));
    }

    public function test_at_most_six_photos_and_no_duplicates(): void
    {
        $this->untilName();
        $this->user()->conversationState->update(['step' => 'photos']);

        $this->sendPhoto(self::TG, 'same');
        $this->sendPhoto(self::TG, 'same');
        $this->assertSent('already added that photo');

        foreach (range(2, 7) as $i) {
            $this->sendPhoto(self::TG, 'p'.$i);
        }
        $this->assertSame(6, $this->user()->profile->photos()->count());
        $this->assertSent('maximum of 6 photos');
        $this->assertSame(range(0, 5), $this->user()->profile->photos()->pluck('position')->all());
    }

    public function test_invalid_biography_is_rejected_and_bio_can_be_skipped(): void
    {
        $this->untilName();
        $this->user()->conversationState->update(['step' => 'bio']);

        $this->sendText(self::TG, str_repeat('a b ', 200));
        $this->assertSent('too long');
        $this->sendText(self::TG, 'Write me on https://example.com/me');
        $this->sendText(self::TG, 'my telegram is @some_handle');
        $this->sendText(self::TG, 'call +374 91 123 456');
        $this->assertSame('bio', $this->user()->conversationState->step);
        $this->assertNull($this->user()->profile->bio);

        $this->tap(self::TG, 'reg:bs');
        $this->assertNotSame('bio', $this->user()->conversationState->step);
    }

    public function test_interrupted_registration_survives_and_resumes(): void
    {
        $this->untilName();
        $this->sendText(self::TG, 'Anna');

        // "Restart": nothing is kept in memory between updates — every update builds its Context
        // from the database — so dropping all resolved services is equivalent to a new process.
        $this->app->forgetScopedInstances();
        foreach ([UpdateProcessor::class, Router::class, RegistrationFlow::class] as $class) {
            $this->app->forgetInstance($class);
        }
        $this->sendText(self::TG, '/start');
        $this->assertSent('unfinished registration');

        $this->tap(self::TG, 'reg:resume');
        $this->assertSent('When were you born');
        $this->sendText(self::TG, '14.03.1998');
        $this->assertSame('gender', $this->user()->conversationState->step);
        $this->assertSame('Anna', $this->user()->profile->display_name);
    }

    public function test_back_returns_to_previous_step_and_cancel_keeps_progress(): void
    {
        $this->untilName();
        $this->sendText(self::TG, 'Anna');
        $this->tap(self::TG, 'reg:back');
        $this->assertSame('name', $this->user()->conversationState->step);

        $this->sendText(self::TG, '/cancel');
        $this->assertSent('Registration paused');
        $this->assertSame('name', $this->user()->conversationState->step);
    }

    public function test_registration_can_be_cancelled_and_restarted(): void
    {
        $this->completeUntilPreview();
        $this->tap(self::TG, 'reg:cancel');
        $this->tap(self::TG, 'reg:cancel_yes');

        $this->assertSame(0, Profile::query()->count());
        $this->assertNull(ConversationState::query()->first());

        $this->sendText(self::TG, '/start');
        $this->tap(self::TG, 'reg:begin');
        $this->assertSame('language', $this->user()->conversationState->step);
    }

    public function test_fields_can_be_edited_from_preview(): void
    {
        $this->completeUntilPreview();
        $this->tap(self::TG, 'reg:edit');
        $this->tap(self::TG, 'reg:go:name');
        $this->sendText(self::TG, 'Anahit');

        $this->assertSame('preview', $this->user()->conversationState->step);
        $this->assertSame('Anahit', $this->user()->profile->display_name);
    }

    public function test_shared_location_is_stored_coarsely_and_mapped_to_city(): void
    {
        $this->untilName();
        $this->user()->conversationState->update(['step' => 'location']);

        $this->sendMessagePayload(self::TG, ['location' => ['latitude' => 40.177628, 'longitude' => 44.512546]]);

        $profile = $this->user()->profile;
        $this->assertSame(40.18, $profile->latitude);
        $this->assertSame(44.51, $profile->longitude);
        $this->assertSame('Yerevan', $profile->city->name_en);
        $this->assertSame('AM', $profile->country_code);
        $this->assertSent('Location saved: Yerevan');
    }

    public function test_live_location_is_refused(): void
    {
        $this->untilName();
        $this->user()->conversationState->update(['step' => 'location']);
        $this->sendMessagePayload(self::TG, ['location' => ['latitude' => 40.17, 'longitude' => 44.51, 'live_period' => 900]]);

        $this->assertNull($this->user()->profile->latitude);
    }

    public function test_member_commands_are_unavailable_before_registration(): void
    {
        $this->sendText(self::TG, '/search');
        $this->assertSent('Welcome to Lovmi');
        $this->tap(self::TG, 'd:like:whatever');
        $this->assertSame(0, Like::query()->count());
    }

    public function test_birth_date_cannot_be_changed_after_publishing(): void
    {
        $this->completeUntilPreview();
        $this->tap(self::TG, 'reg:publish');
        $profile = $this->user()->profile;

        $this->assertFalse(app(ProfileService::class)->setBirthDate($profile, CarbonImmutable::parse('1990-01-01')));
        $this->assertSame('1998-03-14', $profile->fresh()->birth_date->toDateString());
    }

    public function test_database_rejects_underage_birth_date(): void
    {
        $user = User::factory()->create();
        $this->expectException(QueryException::class);
        Profile::query()->create(['user_id' => $user->id, 'birth_date' => now()->subYears(17)->toDateString(), 'published_at' => now()]);
    }
}
