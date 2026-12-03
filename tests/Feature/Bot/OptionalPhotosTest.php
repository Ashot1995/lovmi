<?php

namespace Tests\Feature\Bot;

use App\Filament\Support\RegistrationFunnelStats;
use App\Models\Block;
use App\Models\City;
use App\Models\DatingMatch;
use App\Models\ProfilePhoto;
use App\Models\RegistrationStepVisit;
use App\Models\User;
use App\Services\DiscoveryService;
use App\Services\LikeService;
use App\Services\ProfileService;
use App\Telegram\DefaultAvatar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Optional profile photos, albums, the "📷 Add photo" help, in-card photo browsing and the default avatar. */
class OptionalPhotosTest extends TestCase
{
    use RefreshDatabase;

    private const TG = 7300001;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeTelegram();
    }

    private function user(): User
    {
        return User::query()->where('telegram_id', self::TG)->firstOrFail();
    }

    /** Registration up to the photo step (as a real member would go). */
    private function untilPhotos(): void
    {
        $this->sendText(self::TG, '/start');
        $this->tap(self::TG, 'reg:begin');
        $this->tap(self::TG, 'lang:en');
        $this->tap(self::TG, 'reg:accept');
        $this->sendText(self::TG, 'Anna');
        $this->sendText(self::TG, '28');
        $this->tap(self::TG, 'reg:g:woman');
        $this->tap(self::TG, 'reg:i:men');
        $this->sendText(self::TG, '🏙 Choose a city');
        $this->tap(self::TG, 'reg:c:AM');
        $this->tap(self::TG, 'reg:ct:'.City::query()->value('id'));
        $this->assertSame('photos', $this->user()->conversationState->step);
    }

    /** A photo message that belongs to an album (Telegram sends one message per album item). */
    private function albumPhoto(User|int $user, string $group, string $unique, int $width = 800): string
    {
        return $this->sendMessagePayload($user, ['media_group_id' => $group, 'photo' => [
            ['file_id' => 'big-'.$unique, 'file_unique_id' => $unique, 'width' => $width, 'height' => 1000, 'file_size' => 90_000],
        ]]);
    }

    /** A button tap on a card message, as Telegram sends it back (photo, caption with entities, keyboard). */
    private function tapCard(User $user, string $data, array $card): string
    {
        return $this->sendUpdate(['callback_query' => [
            'id' => 'cb'.random_int(1, PHP_INT_MAX), 'from' => $this->tgFrom($user), 'data' => $data,
            'message' => $card + ['message_id' => 555, 'date' => time(), 'chat' => ['id' => $user->telegram_id, 'type' => 'private']],
        ]]);
    }

    /** The card as Telegram would echo it: the sendPhoto payload turned into a received message. */
    private function cardFrom(array $sendPhoto): array
    {
        return [
            'photo' => [['file_id' => (string) ($sendPhoto['photo'] ?? 'x'), 'file_unique_id' => 'x', 'width' => 800, 'height' => 1000]],
            'caption' => strip_tags((string) $sendPhoto['caption']),
            'caption_entities' => [['type' => 'bold', 'offset' => 0, 'length' => 4]],
            'reply_markup' => $sendPhoto['reply_markup'],
        ];
    }

    private function photos(User $user, int $count): void
    {
        $user->profile->photos()->delete();
        for ($i = 0; $i < $count; $i++) {
            ProfilePhoto::query()->create(['profile_id' => $user->profile->id, 'telegram_file_id' => "file-{$i}", 'telegram_file_unique_id' => "uniq-{$user->id}-{$i}", 'position' => $i]);
        }
        $user->profile->update(['photos_count' => $count]);
    }

    public function test_registration_can_skip_photos_publish_and_the_funnel_records_the_skip(): void
    {
        $this->untilPhotos();
        $this->tap(self::TG, 'reg:pskip');
        $this->assertSame('bio', $this->user()->conversationState->step);

        $visit = RegistrationStepVisit::query()->where('step', 'photos')->sole();
        $this->assertTrue($visit->skipped);
        $this->assertSame('advanced', $visit->outcome);
        $photos = collect((new RegistrationFunnelStats)->steps())->firstWhere('step', 'photos');
        $this->assertSame(['reached' => 1, 'completed' => 1, 'skipped' => 1, 'stopped' => 0],
            array_intersect_key($photos, array_flip(['reached', 'completed', 'skipped', 'stopped'])));

        // The rest of the registration, then publish without any photo.
        $this->tap(self::TG, 'reg:skip');
        $this->user()->conversationState->update(['step' => 'contact']);
        $this->user()->forceFill(['contact_consent_at' => now(), 'contact_method' => 'username'])->save();
        $this->user()->legalConsents()->delete();
        foreach (['terms', 'privacy', 'age_18'] as $doc) {
            $this->user()->legalConsents()->create(['document' => $doc, 'version' => '1', 'accepted_at' => now()]);
        }
        $this->assertTrue(app(ProfileService::class)->publish($this->user()));
        $this->assertSame(0, $this->user()->profile->photos_count);
        $this->assertTrue($this->user()->profile->is_complete);
    }

    public function test_a_skipped_photo_step_is_not_counted_as_abandoned(): void
    {
        $this->untilPhotos();
        $this->tap(self::TG, 'reg:pskip');
        $this->travel(3)->days(); // long past the abandonment threshold, now at the bio step

        $rows = collect((new RegistrationFunnelStats)->steps())->keyBy('step');
        $this->assertSame([0, 1], [$rows['photos']['abandoned'], $rows['bio']['abandoned']]);
    }

    public function test_an_album_is_saved_with_one_confirmation_that_is_updated(): void
    {
        $this->untilPhotos();
        Http::recorded(); // keep counting from here
        $before = count($this->telegramCalls('sendMessage'));

        foreach (['a1', 'a2', 'a3'] as $unique) {
            $this->albumPhoto(self::TG, 'album-1', $unique);
        }

        $this->assertSame(3, $this->user()->profile->photos()->count());
        $this->assertSame($before + 1, count($this->telegramCalls('sendMessage')), 'one confirmation for the album');
        $edits = $this->telegramCalls('editMessageText');
        $this->assertCount(2, $edits);
        $this->assertStringContainsString('Photos added: 3. You now have 3/3.', end($edits)[1]['text']);
        $this->assertSame(['reg:pd'], collect(end($edits)[1]['reply_markup']['inline_keyboard'])->flatten(1)->pluck('callback_data')->all());
        $this->assertSame('photos', $this->user()->conversationState->step, 'more photos can follow');
    }

    public function test_an_album_over_the_limit_keeps_three_and_says_why(): void
    {
        $this->untilPhotos();
        foreach (['b1', 'b2'] as $unique) {
            $this->sendPhoto(self::TG, $unique);
        }
        foreach (['c1', 'c2', 'c3'] as $unique) {
            $this->albumPhoto(self::TG, 'album-2', $unique);
        }

        $this->assertSame(3, $this->user()->profile->photos()->count());
        $last = collect($this->telegramCalls('editMessageText'))->last();
        $this->assertStringContainsString('Photos added: 1. You now have 3/3.', $last[1]['text']);
        $this->assertStringContainsString('maximum of 3 photos. (×2)', $last[1]['text']);
        $this->assertStringContainsString('reached the maximum', $last[1]['text']);
    }

    public function test_a_too_small_photo_in_an_album_is_reported_and_the_rest_saved(): void
    {
        $this->untilPhotos();
        $this->albumPhoto(self::TG, 'album-3', 'd1');
        $this->albumPhoto(self::TG, 'album-3', 'd2', 100);

        $this->assertSame(1, $this->user()->profile->photos()->count());
        $this->assertStringContainsString('too small', collect($this->telegramCalls('editMessageText'))->last()[1]['text']);
    }

    public function test_members_add_an_album_later_from_their_profile_and_finish_with_done(): void
    {
        $member = User::factory()->member([], [], 1)->create(['telegram_id' => 7300002]);
        $this->tap($member, 'p:ph:add:0');
        $this->assertSent('you can add 2 more', $member);
        $this->assertSame('photo_add', $member->fresh()->conversationState->step);

        foreach (['e1', 'e2'] as $unique) {
            $this->albumPhoto($member, 'album-4', $unique);
        }
        $this->assertSame(3, $member->profile->photos()->count());
        $this->assertSame('photo_add', $member->fresh()->conversationState?->step, 'the whole album is accepted');
        $this->assertSame('p:photos', collect(collect($this->telegramCalls('editMessageText'))->last()[1]['reply_markup']['inline_keyboard'])->flatten(1)->pluck('callback_data')->last());

        $this->tap($member, 'p:photos');
        $this->assertNull($member->fresh()->conversationState);
        $this->assertSent('You have 3 of 3 photos.', $member);
    }

    public function test_replacing_with_an_album_uses_the_first_photo_and_ignores_the_rest_quietly(): void
    {
        $member = User::factory()->member([], [], 2)->create(['telegram_id' => 7300003]);
        $this->tap($member, 'p:ph:rep:1');
        $this->albumPhoto($member, 'album-5', 'r1');
        $this->albumPhoto($member, 'album-5', 'r2');

        $this->assertSame(['file-x', 'big-r1'], array_map(fn ($id) => str_starts_with($id, 'big-') ? $id : 'file-x', $member->profile->photos()->pluck('telegram_file_id')->all()));
        $this->assertSent('Only one photo of the album was used', $member);
        $this->assertNotSent('did not understand', $member);
    }

    public function test_the_last_photo_can_be_removed_and_the_profile_shows_the_default_avatar(): void
    {
        $member = User::factory()->member(['display_name' => 'Lilit'], [], 1)->create(['telegram_id' => 7300004]);
        $this->tap($member, 'p:ph:rm:0');

        $this->assertSame(0, $member->profile->fresh()->photos_count);
        $this->assertSent('You have no photos yet', $member);

        Http::swap(new Factory);
        $this->fakeTelegram();
        $this->tap($member, 'p:view');
        $this->assertSent('Your profile has no photo yet', $member);
        // The card is a photo message with the bundled avatar uploaded as a file (no file id yet).
        $upload = collect(Http::recorded())->first(fn (array $pair) => str_ends_with($pair[0]->url(), '/sendPhoto') && $pair[0]->isMultipart());
        $this->assertNotNull($upload, 'the default avatar is uploaded');
        $this->assertStringContainsString('Lilit', collect($upload[0]->data())->firstWhere('name', 'caption')['contents'] ?? json_encode($upload[0]->data()));
    }

    public function test_the_default_avatar_is_uploaded_once_and_then_reused(): void
    {
        $viewer = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create(['telegram_id' => 7300005]);
        $anna = User::factory()->member(['gender' => 'woman'], ['interested_in' => 'men'])->create();
        $this->photos($anna, 0);
        Http::swap(new Factory);
        $this->fakeTelegram(['telegram.test/*/sendPhoto' => fn (Request $request) => Http::response(['ok' => true, 'result' => [
            'message_id' => 77, 'photo' => [['file_id' => 'avatar-small', 'file_unique_id' => 's', 'width' => 90, 'height' => 90], ['file_id' => 'avatar-big', 'file_unique_id' => 'b', 'width' => 640, 'height' => 640]],
        ]])]);
        Cache::forget(DefaultAvatar::CACHE_KEY);

        $this->sendText($viewer, '/search');
        $this->assertSame('avatar-big', Cache::get(DefaultAvatar::CACHE_KEY));

        app(DiscoveryService::class)->skip($viewer, $anna);
        $again = User::factory()->member(['gender' => 'woman'], ['interested_in' => 'men'])->create();
        $this->photos($again, 0);
        $this->sendText($viewer, '/search');
        $last = collect(Http::recorded())->filter(fn (array $pair) => str_ends_with($pair[0]->url(), '/sendPhoto'))->last()[0];
        $this->assertFalse($last->isMultipart());
        $this->assertSame('avatar-big', $last['photo']);
    }

    public function test_a_stale_cached_avatar_is_uploaded_again(): void
    {
        $member = User::factory()->member([], [], 1)->create(['telegram_id' => 7300006]);
        $this->photos($member, 0);
        Cache::forever(DefaultAvatar::CACHE_KEY, 'gone');
        Http::swap(new Factory);
        $this->fakeTelegram(['telegram.test/*/sendPhoto' => fn (Request $request) => $request->isMultipart()
            ? Http::response(['ok' => true, 'result' => ['message_id' => 1, 'photo' => [['file_id' => 'fresh', 'file_unique_id' => 'f', 'width' => 640, 'height' => 640]]]])
            : Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: wrong file identifier/HTTP URL specified'], 400)]);

        $this->tap($member, 'p:view');
        $this->assertSame('fresh', Cache::get(DefaultAvatar::CACHE_KEY));
    }

    public function test_discovery_shows_up_to_three_photos_as_an_album_with_the_text_below(): void
    {
        $viewer = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create(['telegram_id' => 7300007]);
        $anna = User::factory()->member(['gender' => 'woman', 'display_name' => 'Anna'], ['interested_in' => 'men'])->create();
        $this->photos($anna, 5); // kept from when six were allowed: only the first three are shown, none deleted
        $this->sendText($viewer, '/search');

        $media = $this->telegramCalls('sendMediaGroup')[0][1]['media'];
        $this->assertSame(['file-0', 'file-1', 'file-2'], array_column($media, 'media'));
        // The profile text is the album's caption (first item), shown under all photos in one bubble.
        $this->assertStringContainsString('<b>Anna, 25</b>', $media[0]['caption']);
        $this->assertSame('HTML', $media[0]['parse_mode']);
        $this->assertArrayNotHasKey('caption', $media[1]);
        $this->assertArrayNotHasKey('caption', $media[2]);
        $this->assertSame(5, $anna->profile->photos()->count());
    }

    public function test_discovery_with_zero_or_one_photo_sends_a_single_photo_with_the_text(): void
    {
        $viewer = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create(['telegram_id' => 7300018]);
        $one = User::factory()->member(['gender' => 'woman', 'display_name' => 'Ani'], ['interested_in' => 'men'], 1)->create();
        $this->sendText($viewer, '/search');
        $this->assertCount(0, $this->telegramCalls('sendMediaGroup'));
        $photo = $this->telegramCalls('sendPhoto')[0][1];
        $this->assertStringContainsString('<b>Ani, 25</b>', $photo['caption']);
        $this->assertStringContainsString('d:report:', json_encode($photo['reply_markup']));

        $this->travel(2)->seconds(); // a press after the card appeared (an earlier one would be a double tap)
        $this->sendText($viewer, '👎');
        // (the next profile, if any, follows; here none is left)
        $none = User::factory()->member(['gender' => 'woman', 'display_name' => 'Gayane'], ['interested_in' => 'men'])->create();
        $this->photos($none, 0);
        $this->travel(2)->seconds();
        $this->sendText($viewer, '❤️');
        $this->assertTrue(collect(Http::recorded())->contains(fn (array $pair) => str_ends_with($pair[0]->url(), '/sendPhoto') && $pair[0]->isMultipart()),
            'the default avatar for a profile without photos');
    }

    public function test_photos_of_a_blocked_or_hidden_profile_cannot_be_browsed(): void
    {
        $viewer = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create(['telegram_id' => 7300008]);
        $anna = User::factory()->member(['gender' => 'woman'], ['interested_in' => 'men'])->create();
        $this->photos($anna, 3);
        $card = ['photo' => [['file_id' => 'x', 'file_unique_id' => 'x', 'width' => 1, 'height' => 1]], 'caption' => 'Anna', 'reply_markup' => ['inline_keyboard' => []]];

        Block::query()->create(['blocker_id' => $anna->id, 'blocked_id' => $viewer->id, 'created_at' => now()]);
        $this->tapCard($viewer, "d:pv:{$anna->public_id}:1", $card);
        Block::query()->delete();
        $anna->update(['status' => 'hidden']);
        $this->tapCard($viewer, "d:pv:{$anna->public_id}:1", $card);

        $this->assertCount(0, $this->telegramCalls('editMessageMedia'));
    }

    public function test_own_profile_and_matches_cards_browse_their_own_photos_only(): void
    {
        $ara = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create(['telegram_id' => 7300009]);
        $anna = User::factory()->member(['gender' => 'woman'], ['interested_in' => 'men'])->create();
        $this->photos($ara, 2);
        $this->photos($anna, 3);
        $card = ['photo' => [['file_id' => 'x', 'file_unique_id' => 'x', 'width' => 1, 'height' => 1]], 'caption' => 'card', 'reply_markup' => ['inline_keyboard' => []]];

        // p:pv always pages through the member's own photos.
        $this->tapCard($ara, 'p:pv:1', $card);
        $this->assertSame('file-1', $this->telegramCalls('editMessageMedia')[0][1]['media']['media']);

        // A match card browses the partner's photos only while the match is active (Premium section open here).
        $this->openPremiumSections();
        app(LikeService::class)->like($ara, $anna);
        app(LikeService::class)->like($anna, $ara);
        $match = DatingMatch::query()->sole();
        $this->tapCard($ara, "m:pv:{$match->public_id}:2", $card);
        $this->assertSame('file-2', $this->telegramCalls('editMessageMedia')[1][1]['media']['media']);
        $match->update(['status' => 'ended', 'ended_at' => now()]);
        $this->tapCard($ara, "m:pv:{$match->public_id}:1", $card);
        $this->assertCount(2, $this->telegramCalls('editMessageMedia'));
    }

    public function test_a_card_with_one_photo_has_no_browsing_row(): void
    {
        $viewer = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create(['telegram_id' => 7300010]);
        User::factory()->member(['gender' => 'woman'], ['interested_in' => 'men'], 1)->create();
        $this->sendText($viewer, '/search');

        $data = collect($this->telegramCalls('sendPhoto')[0][1]['reply_markup']['inline_keyboard'])->flatten(1)->pluck('callback_data')->all();
        $this->assertNotContains('noop', $data);
    }

    /** Regression (round 6, pass 1): Skip, then Back and adding a photo after all, is not counted as skipped. */
    public function test_going_back_and_adding_a_photo_after_skipping_is_not_a_skip(): void
    {
        $this->untilPhotos();
        $this->tap(self::TG, 'reg:pskip');
        $this->tap(self::TG, 'reg:back');
        $this->assertSame('photos', $this->user()->conversationState->step);
        $this->sendPhoto(self::TG, 'late');
        $this->tap(self::TG, 'reg:pd');

        $photos = collect((new RegistrationFunnelStats)->steps())->firstWhere('step', 'photos');
        $this->assertSame([1, 0], [$photos['completed'], $photos['skipped']]);
    }

    /** Regression (round 6, pass 1): the rollback refuses while published profiles have no photo. */
    public function test_rollback_refuses_while_published_profiles_have_no_photo(): void
    {
        $member = User::factory()->member([], [], 1)->create();
        $this->photos($member, 0);
        $migration = require database_path('migrations/2026_12_02_000001_optional_profile_photos.php');

        try {
            $migration->down();
            $this->fail('the rollback should refuse');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('1 published profile(s) have no photo', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('registration_step_visits', 'skipped'), 'nothing was changed');
    }

    /** Regression (round 6, pass 1): a match card whose tg:// link Telegram now refuses still browses, without the link. */
    public function test_browsing_a_match_card_survives_a_refused_profile_link(): void
    {
        $ara = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create(['telegram_id' => 7300011]);
        $anna = User::factory()->member(['gender' => 'woman'], ['interested_in' => 'men'])->create();
        $this->photos($anna, 2);
        $this->openPremiumSections();
        app(LikeService::class)->like($ara, $anna);
        app(LikeService::class)->like($anna, $ara);
        $match = DatingMatch::query()->sole();
        Http::swap(new Factory);
        $this->fakeTelegram(['telegram.test/*/editMessageMedia' => fn (Request $request) => str_contains(json_encode($request['reply_markup']), 'tg:\/\/')
            ? Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: BUTTON_USER_PRIVACY_RESTRICTED'], 400)
            : Http::response(['ok' => true, 'result' => true])]);
        $card = ['photo' => [['file_id' => 'x', 'file_unique_id' => 'x', 'width' => 1, 'height' => 1]], 'caption' => 'Anna', 'reply_markup' => ['inline_keyboard' => [
            [['text' => '⬅️', 'callback_data' => "m:pv:{$match->public_id}:1"], ['text' => '1/2', 'callback_data' => 'noop'], ['text' => '➡️', 'callback_data' => "m:pv:{$match->public_id}:1"]],
            [['text' => 'Open Telegram', 'url' => 'tg://user?id=123']],
            [['text' => 'Unmatch', 'callback_data' => "m:unmatch:{$match->public_id}"]],
        ]]];

        $this->assertSame('processed', $this->tapCard($ara, "m:pv:{$match->public_id}:1", $card));
        $retry = $this->telegramCalls('editMessageMedia')[1][1];
        $this->assertSame('file-1', $retry['media']['media']);
        $this->assertStringNotContainsString('tg://', json_encode($retry['reply_markup'], JSON_UNESCAPED_SLASHES));
        $this->assertStringContainsString('m:unmatch:', json_encode($retry['reply_markup']));
        $this->assertNotContains([], $retry['reply_markup']['inline_keyboard'], 'no empty row is left behind');
    }

    /** Regression (round 6, pass 1): after the owner removed photos, an old card loses its browsing row. */
    public function test_an_old_card_loses_its_browsing_row_when_fewer_than_two_photos_remain(): void
    {
        $viewer = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create(['telegram_id' => 7300012]);
        $anna = User::factory()->member(['gender' => 'woman'], ['interested_in' => 'men'])->create();
        $this->photos($anna, 1);
        $card = ['photo' => [['file_id' => 'x', 'file_unique_id' => 'x', 'width' => 1, 'height' => 1]], 'caption' => 'Anna', 'reply_markup' => ['inline_keyboard' => [
            [['text' => '⬅️', 'callback_data' => "d:pv:{$anna->public_id}:1"], ['text' => '1/2', 'callback_data' => 'noop'], ['text' => '➡️', 'callback_data' => "d:pv:{$anna->public_id}:1"]],
            [['text' => 'Like', 'callback_data' => "d:like:{$anna->public_id}"]],
        ]]];

        $this->tapCard($viewer, "d:pv:{$anna->public_id}:1", $card);
        $this->assertCount(0, $this->telegramCalls('editMessageMedia'));
        $markup = collect($this->telegramCalls('editMessageReplyMarkup'))->last()[1]['reply_markup'];
        $this->assertSame([["d:like:{$anna->public_id}"]], array_map(fn ($row) => array_column($row, 'callback_data'), $markup['inline_keyboard']));
    }

    /** Regression (round 6, pass 1): the photo counter button is answered silently, also for restricted members. */
    public function test_the_counter_button_does_nothing_for_anyone(): void
    {
        $member = User::factory()->member([], [], 1)->create(['telegram_id' => 7300013, 'status' => 'suspended', 'suspended_until' => now()->addDay()]);
        $this->tap($member, 'noop');

        $this->assertCount(0, $this->telegramCalls('sendMessage'));
        $this->assertCount(1, $this->telegramCalls('answerCallbackQuery'));
    }

    /** Regression (round 6, pass 1): text while adding photos leaves the add flow; later photos are not added. */
    public function test_text_while_adding_photos_leaves_the_add_flow(): void
    {
        $member = User::factory()->member([], [], 1)->create(['telegram_id' => 7300014]);
        $this->tap($member, 'p:ph:add:0');
        $this->sendPhoto($member, 'one');
        $this->sendText($member, 'hello');

        $this->assertNull($member->fresh()->conversationState);
        $this->assertSent('You have 2 of 3 photos.', $member);
        $this->sendPhoto($member, 'later');
        $this->assertSame(2, $member->profile->photos()->count(), 'a later photo is not added by surprise');
    }

    /** Regression (round 6, pass 1): "Done" while an album is still arriving: the rest is ignored, not sent to the next step. */
    public function test_done_in_the_middle_of_an_album_ignores_the_rest_quietly(): void
    {
        $this->untilPhotos();
        $this->albumPhoto(self::TG, 'album-6', 'm1');
        $this->tap(self::TG, 'reg:pd');
        $this->assertSame('bio', $this->user()->conversationState->step);
        $sent = count($this->telegramCalls('sendMessage'));

        $this->albumPhoto(self::TG, 'album-6', 'm2');
        $this->albumPhoto(self::TG, 'album-6', 'm3');

        $this->assertSame(1, $this->user()->profile->photos()->count());
        $this->assertCount($sent, $this->telegramCalls('sendMessage'), 'no "send a text" replies for the leftovers');
        $this->assertSame('bio', $this->user()->conversationState->step);
    }

    /** Regression (round 6, pass 1): an album whose first photo is invalid replaces with the next one and says so truthfully. */
    public function test_replace_with_an_album_whose_first_photo_is_invalid(): void
    {
        $member = User::factory()->member([], [], 1)->create(['telegram_id' => 7300015]);
        $this->tap($member, 'p:ph:rep:0');
        $this->albumPhoto($member, 'album-7', 's1', 100);
        $this->albumPhoto($member, 'album-7', 's2');
        $this->albumPhoto($member, 'album-7', 's3');

        $this->assertSame(['big-s2'], $member->profile->photos()->pluck('telegram_file_id')->all());
        $this->assertSent('too small', $member);
        $this->assertSent('Only one photo of the album was used; the others were not added.', $member);
    }

    /** Regression (round 6, pass 2): Back while an album is arriving: the leftovers do not reach the previous step. */
    public function test_back_in_the_middle_of_an_album_ignores_the_rest_quietly(): void
    {
        $this->untilPhotos();
        $this->albumPhoto(self::TG, 'album-8', 'k1');
        $this->tap(self::TG, 'reg:back');
        $this->assertSame('location', $this->user()->conversationState->step);
        $sent = count($this->telegramCalls('sendMessage'));

        $this->albumPhoto(self::TG, 'album-8', 'k2');
        $this->albumPhoto(self::TG, 'album-8', 'k3');

        $this->assertCount($sent, $this->telegramCalls('sendMessage'));
        $this->assertSame(1, $this->user()->profile->photos()->count());
    }

    /** Regression (round 6, pass 2): a command while an album is arriving: the leftovers are not answered as "not understood". */
    public function test_a_command_in_the_middle_of_an_album_ignores_the_rest_quietly(): void
    {
        $member = User::factory()->member([], [], 1)->create(['telegram_id' => 7300016]);
        $this->tap($member, 'p:ph:add:0');
        $this->albumPhoto($member, 'album-9', 'n1');
        $this->sendText($member, '/profile');
        $sent = count($this->telegramCalls('sendMessage')) + count($this->telegramCalls('sendPhoto'));

        $this->albumPhoto($member, 'album-9', 'n2');

        $this->assertSame($sent, count($this->telegramCalls('sendMessage')) + count($this->telegramCalls('sendPhoto')));
        $this->assertSame(2, $member->profile->photos()->count());
        // A new album later is handled normally.
        $this->tap($member, 'p:ph:add:0');
        $this->albumPhoto($member, 'album-10', 'n3');
        $this->assertSame(3, $member->profile->photos()->count());
    }

    /** Regression (round 6, pass 2): removing the stale browsing row survives a refused tg:// profile link. */
    public function test_stale_row_removal_survives_a_refused_profile_link(): void
    {
        $ara = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create(['telegram_id' => 7300017]);
        $anna = User::factory()->member(['gender' => 'woman'], ['interested_in' => 'men'])->create();
        $this->photos($anna, 1);
        $this->openPremiumSections();
        app(LikeService::class)->like($ara, $anna);
        app(LikeService::class)->like($anna, $ara);
        $match = DatingMatch::query()->sole();
        Http::swap(new Factory);
        $this->fakeTelegram(['telegram.test/*/editMessageReplyMarkup' => fn (Request $request) => str_contains(json_encode($request['reply_markup']), 'tg:\/\/')
            ? Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: BUTTON_USER_PRIVACY_RESTRICTED'], 400)
            : Http::response(['ok' => true, 'result' => true])]);
        $card = ['photo' => [['file_id' => 'x', 'file_unique_id' => 'x', 'width' => 1, 'height' => 1]], 'caption' => 'Anna', 'reply_markup' => ['inline_keyboard' => [
            [['text' => '⬅️', 'callback_data' => "m:pv:{$match->public_id}:1"], ['text' => '1/2', 'callback_data' => 'noop'], ['text' => '➡️', 'callback_data' => "m:pv:{$match->public_id}:1"]],
            [['text' => 'Open Telegram', 'url' => 'tg://user?id=123']],
            [['text' => 'Unmatch', 'callback_data' => "m:unmatch:{$match->public_id}"]],
        ]]];

        $this->assertSame('processed', $this->tapCard($ara, "m:pv:{$match->public_id}:1", $card));
        $last = collect($this->telegramCalls('editMessageReplyMarkup'))->last()[1]['reply_markup']['inline_keyboard'];
        $this->assertSame([["m:unmatch:{$match->public_id}"]], array_map(fn ($row) => array_column($row, 'callback_data'), $last));
    }

    /** Regression (round 7, pass 1): old "more photos" buttons never send photos beyond the ones shown. */
    public function test_old_more_photos_buttons_do_not_reveal_hidden_photos(): void
    {
        $viewer = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create(['telegram_id' => 7300019]);
        $anna = User::factory()->member(['gender' => 'woman'], ['interested_in' => 'men'])->create();
        $this->photos($anna, 6);
        $this->tap($viewer, 'd:photos:'.$anna->public_id);

        $this->assertSame(['file-1', 'file-2'], array_column($this->telegramCalls('sendMediaGroup')[0][1]['media'], 'media'));
    }

    /** Regression (round 7, pass 1): moving a kept photo into the shown ones sends the profile back to review. */
    public function test_moving_a_hidden_photo_into_view_is_reviewed_again(): void
    {
        $member = User::factory()->member([], [], 1)->create(['telegram_id' => 7300020]);
        $this->photos($member, 5);
        $member->profile->update(['moderation_status' => 'approved']);

        $this->tap($member, 'p:ph:up:3');
        $this->assertSame('pending', $member->profile->fresh()->moderation_status->value);
    }
}
