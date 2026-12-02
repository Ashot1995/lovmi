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
        $this->sendText(self::TG, '28');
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
        $this->assertSame(28, $profile->age());
        $this->assertNull($profile->birth_date); // never an invented birth date
        $this->assertSame(28, $profile->age_years);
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

    public function test_underage_age_is_rejected_after_confirmation(): void
    {
        $this->untilName();
        $this->sendText(self::TG, 'Anna');
        $this->sendText(self::TG, '16');

        $this->assertSent('Is that correct?');
        $this->assertNull($this->user()->underage_locked_at);
        $this->assertNull($this->user()->profile->age());

        $this->tap(self::TG, 'reg:agek:yes');
        $this->assertNotNull($this->user()->underage_locked_at);
        $this->assertSame(0, Profile::query()->count());
    }

    public function test_underage_typo_can_be_corrected(): void
    {
        $this->untilName();
        $this->sendText(self::TG, 'Anna');
        $this->sendText(self::TG, '10');
        $this->tap(self::TG, 'reg:agek:no');
        $this->sendText(self::TG, '31');

        $this->assertNull($this->user()->underage_locked_at);
        $this->assertSame(31, $this->user()->profile->age());
        $this->assertSame('gender', $this->user()->conversationState->step);
    }

    public function test_age_boundaries(): void
    {
        $service = app(ProfileService::class);

        $this->assertSame(ProfileService::AGE_UNDERAGE, $service->classifyAge(17));
        $this->assertSame(ProfileService::AGE_OK, $service->classifyAge(18));
        $this->assertSame(ProfileService::AGE_OK, $service->classifyAge(100));
        $this->assertSame(ProfileService::AGE_INVALID, $service->classifyAge(101));
        $this->assertSame(ProfileService::AGE_INVALID, $service->classifyAge(0));
        $this->assertSame(ProfileService::AGE_INVALID, $service->classifyAge(null));
        $this->assertSame(25, $service->parseAge(' 25 '));
        foreach (['25.5', '25 years', 'twenty', '-25', '1e2', '', '25,0', '٢٥'] as $input) {
            $this->assertNull($service->parseAge($input), $input);
        }
    }

    public function test_invalid_ages_are_rejected(): void
    {
        $this->untilName();
        $this->sendText(self::TG, 'Anna');

        foreach (['14.03.1998', 'yesterday', '25 years', '101', '0', '18.5', '999'] as $input) {
            $this->sendText(self::TG, $input);
            $this->assertSame('age', $this->user()->conversationState->step, $input);
        }
        $this->assertNull($this->user()->profile->age());
        $this->assertNull($this->user()->underage_locked_at);
        $this->assertSent('whole number between 18 and 100');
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

    public function test_photos_are_optional_and_invalid_photos_are_rejected(): void
    {
        $this->untilName();
        $this->sendText(self::TG, 'Anna');
        $this->sendText(self::TG, '28');
        $this->tap(self::TG, 'reg:g:woman');
        $this->tap(self::TG, 'reg:i:men');
        $this->sendText(self::TG, '🏙 Choose a city');
        $this->tap(self::TG, 'reg:c:AM');
        $this->tap(self::TG, 'reg:ct:'.City::query()->value('id'));

        // The photo step offers "📷 Add photo" (instructions: bots cannot open the gallery) and "Skip".
        $keyboard = collect($this->telegramCalls('sendMessage'))->last()[1]['reply_markup']['inline_keyboard'];
        $this->assertSame(['reg:padd', 'reg:pskip', 'reg:back'], collect($keyboard)->flatten(1)->pluck('callback_data')->all());
        $this->tap(self::TG, 'reg:padd');
        $this->assertSent('paperclip');
        $this->assertSame('photos', $this->user()->conversationState->step);

        // A document, a tiny image and plain text are not accepted as photos.
        $this->sendMessagePayload(self::TG, ['document' => ['file_id' => 'doc', 'file_unique_id' => 'd', 'mime_type' => 'application/x-msdownload']]);
        $this->assertSent('as a photo, not as a file');
        $this->sendPhoto(self::TG, 'tiny', 100, 100);
        $this->assertSent('too small');
        $this->sendText(self::TG, 'no photo');
        $this->assertSame(0, $this->user()->profile->photos()->count());

        // Skipping moves on; the registration can be finished without a photo.
        $this->tap(self::TG, 'reg:pskip');
        $this->assertSame('bio', $this->user()->conversationState->step);
        $this->assertNotContains('photos', app(ProfileService::class)->missingRequirements($this->user()));
    }

    public function test_at_most_three_photos_and_no_duplicates(): void
    {
        $this->untilName();
        $this->user()->conversationState->update(['step' => 'photos']);

        $this->sendPhoto(self::TG, 'same');
        $this->sendPhoto(self::TG, 'same');
        $this->assertSent('already added that photo');

        foreach (range(2, 4) as $i) {
            $this->sendPhoto(self::TG, 'p'.$i);
        }
        $this->assertSame(3, $this->user()->profile->photos()->count());
        $this->assertSent('maximum of 3 photos');
        $this->assertSame(range(0, 2), $this->user()->profile->photos()->pluck('position')->all());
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
        $this->assertSent('How old are you');
        $this->sendText(self::TG, '28');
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

    public function test_age_can_be_edited_after_publishing(): void
    {
        $this->completeUntilPreview();
        $this->tap(self::TG, 'reg:publish');

        $this->tap(self::TG, 'p:e:age');
        $this->sendText(self::TG, '150');
        $this->assertSame(28, $this->user()->profile->age());
        $this->sendText(self::TG, '33');
        $this->assertSame(33, $this->user()->profile->fresh()->age());
        $this->assertNull($this->user()->conversationState);
    }

    public function test_editing_age_of_an_older_profile_replaces_the_birth_date_without_inventing_one(): void
    {
        $member = User::factory()->member(['birth_date' => now()->subYears(40)->toDateString(), 'age_years' => null, 'age_set_on' => null])->create();
        $this->assertSame(40, $member->profile->age());

        $this->tap($member, 'p:e:age');
        $this->sendText($member, '41');

        $profile = $member->profile->fresh();
        $this->assertSame(41, $profile->age());
        $this->assertNull($profile->birth_date);
    }

    public function test_a_member_declaring_under_18_when_editing_is_locked_after_confirmation(): void
    {
        $member = User::factory()->member()->create();
        $this->tap($member, 'p:e:age');
        $this->sendText($member, '15');
        $this->assertSent('your account will be closed', $member);
        $this->assertSame(25, $member->profile->fresh()->age());

        $this->tap($member, 'reg:agek:yes');
        $this->assertNotNull($member->fresh()->underage_locked_at);
    }

    public function test_database_rejects_an_out_of_range_age(): void
    {
        $user = User::factory()->create();
        $this->expectException(QueryException::class);
        Profile::query()->create(['user_id' => $user->id, 'age_years' => 17, 'age_set_on' => now()->toDateString()]);
    }

    public function test_database_rejects_underage_birth_date(): void
    {
        $user = User::factory()->create();
        $this->expectException(QueryException::class);
        Profile::query()->create(['user_id' => $user->id, 'birth_date' => now()->subYears(17)->toDateString(), 'published_at' => now()]);
    }
}
