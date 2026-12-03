<?php

namespace Tests\Feature\Bot;

use App\Enums\NotificationType;
use App\Jobs\SendNotification;
use App\Models\DatingMatch;
use App\Models\Like;
use App\Models\Notification;
use App\Models\Product;
use App\Models\ProfilePhoto;
use App\Models\ProfileSkip;
use App\Models\Report;
use App\Models\User;
use App\Monetization\Features;
use App\Services\ContentFilter;
use App\Services\DailyLikeAllowance;
use App\Support\ProfileAttributes;
use App\Telegram\ProfileCard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Browsing with the ❤️ 💌 👎 💤 keyboard, and 💌 likes with a personal message. */
class BrowsingKeyboardTest extends TestCase
{
    use RefreshDatabase;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeTelegram();
        $this->viewer = User::factory()->member(['gender' => 'man', 'display_name' => 'Aram'], ['interested_in' => 'women'])->create(['telegram_id' => 7400001]);
    }

    private function woman(string $name = 'Anna'): User
    {
        return User::factory()->member(['gender' => 'woman', 'display_name' => $name], ['interested_in' => 'men'])->create();
    }

    /** Presses a browsing button a little after the current card appeared. */
    private function press(string $label, ?User $user = null): void
    {
        $this->travel(2)->seconds();
        $this->sendText($user ?? $this->viewer, $label);
    }

    private function candidate(): ?string
    {
        return $this->viewer->fresh()->conversationState?->data['candidate'] ?? null;
    }

    /** Runs the queued notifications for a member, as the worker would. */
    private function deliver(User $to): void
    {
        Notification::query()->where('user_id', $to->id)->where('status', 'pending')->get()
            ->each(fn (Notification $n) => SendNotification::dispatchSync($n->id));
    }

    public function test_like_and_skip_act_on_the_shown_profile_and_show_the_next(): void
    {
        $anna = $this->woman('Anna');
        $lilit = $this->woman('Lilit');
        $this->sendText($this->viewer, '/search');
        $first = $this->candidate();

        $this->press('❤️');
        $this->assertTrue(Like::query()->where('liker_id', $this->viewer->id)->where('liked_id', User::query()->where('public_id', $first)->value('id'))->exists());
        $second = $this->candidate();
        $this->assertNotSame($first, $second);

        $this->press('👎');
        $this->assertSame(1, Like::query()->count(), 'skip does not like');
        $this->assertContains($first, [$anna->public_id, $lilit->public_id]);
    }

    public function test_a_double_tap_is_not_applied_to_the_next_profile(): void
    {
        $this->woman('Anna');
        $this->woman('Lilit');
        $this->sendText($this->viewer, '/search');
        $this->travel(2)->seconds();
        // Two quick taps: Telegram numbers both before the next card exists, so the second one carries a lower
        // message id than that card.
        $this->sendText($this->viewer, '❤️');
        $nextCard = (int) $this->viewer->fresh()->conversationState->data['message_id'];
        $this->sendMessagePayload($this->viewer, ['text' => '❤️', 'message_id' => $nextCard - 1]);

        $this->assertSame(1, Like::query()->count());
        $this->assertNotNull($this->candidate(), 'the second profile is still waiting for a decision');
    }

    public function test_stop_returns_to_the_main_menu(): void
    {
        $this->woman();
        $this->sendText($this->viewer, '/search');
        $this->press('💤');

        $this->assertNull($this->viewer->fresh()->conversationState);
        $menu = collect($this->telegramCalls('sendMessage'))->last()[1];
        $this->assertStringContainsString('Browsing paused', $menu['text']);
        $this->assertArrayHasKey('keyboard', $menu['reply_markup']);
        $this->assertNotSame('❤️', $menu['reply_markup']['keyboard'][0][0]['text']);
    }

    public function test_a_button_without_a_shown_profile_starts_browsing(): void
    {
        $this->woman();
        $this->press('❤️');

        $this->assertNotNull($this->candidate());
        $this->assertSame(0, Like::query()->count(), 'nothing is liked that was not shown');
    }

    public function test_like_with_a_personal_message_reaches_the_recipient_with_profile_and_buttons(): void
    {
        $anna = $this->woman('Anna');
        $this->sendText($this->viewer, '/search');
        $this->press('💌');
        $this->assertSent('Write a short message to <b>Anna</b>');
        $this->sendText($this->viewer, 'Hi Anna, I love hiking too!');

        $like = Like::query()->sole();
        $this->assertSame('Hi Anna, I love hiking too!', $like->message);
        $this->assertSame(1, app(DailyLikeAllowance::class)->limit() - app(DailyLikeAllowance::class)->remaining($this->viewer), 'counted as a like');
        $this->assertSent('Your like and message were sent.');

        $this->deliver($anna);
        $card = collect($this->telegramCalls('sendPhoto'))->last(fn ($c) => $c[1]['chat_id'] == $anna->telegram_id)[1];
        $this->assertStringContainsString('<b>Aram</b> liked you and wrote:', $card['caption']);
        $this->assertStringContainsString('«Hi Anna, I love hiking too!»', $card['caption']);
        $this->assertStringNotContainsString((string) $this->viewer->telegram_username, json_encode($card), 'no contact before a match');
        $id = $this->viewer->public_id;
        $this->assertSame(["l:like:{$id}", "l:skip:{$id}", "l:block:{$id}", "l:report:{$id}"], collect($card['reply_markup']['inline_keyboard'])->flatten(1)->pluck('callback_data')->all());
    }

    public function test_a_free_member_can_answer_a_message_like_while_who_liked_me_is_premium(): void
    {
        // Premium on sale: "who liked me" is Premium-only for plain likes.
        app(Features::class)->set('payments', 'enabled', null);
        app(Features::class)->set('premium', 'enabled', null);
        Product::query()->update(['is_active' => true]);
        $this->assertTrue(app(Features::class)->premiumOnSale());
        $anna = $this->woman('Anna');
        $this->sendText($this->viewer, '/search');
        $this->press('💌');
        $this->sendText($this->viewer, 'Coffee this weekend?');

        $this->tap($anna, 'l:like:'.$this->viewer->public_id);

        $this->assertSame(1, DatingMatch::query()->count());
        // A plain like from someone else stays behind the Premium rule.
        $other = User::factory()->member(['gender' => 'man'], ['interested_in' => 'women'])->create();
        Like::query()->create(['liker_id' => $other->id, 'liked_id' => $anna->id, 'usage_date' => today(), 'created_at' => now()]);
        $this->tap($anna, 'l:like:'.$other->public_id);
        $this->assertSame(1, DatingMatch::query()->count());
    }

    public function test_the_match_notification_shows_the_personal_message(): void
    {
        $anna = $this->woman('Anna');
        Like::query()->create(['liker_id' => $anna->id, 'liked_id' => $this->viewer->id, 'usage_date' => today(), 'created_at' => now()]);
        $this->sendText($this->viewer, '/search');
        $this->press('💌');
        $this->sendText($this->viewer, 'So glad we matched');

        $this->assertSame(1, DatingMatch::query()->count());
        $this->assertSame(0, Notification::query()->where('type', NotificationType::LikeMessage)->count(), 'the match notification covers it');
        $this->deliver($anna);
        $this->assertSent('«So glad we matched»', $anna);
    }

    public function test_contact_details_links_and_spam_are_refused_and_nothing_is_sent(): void
    {
        $this->woman();
        $this->sendText($this->viewer, '/search');
        $this->press('💌');

        foreach (['write me @my_handle', 'call +374 99 123 456', 'see t.me/someone', str_repeat('a', 301), 'buy buy buy buy buy buy buy now please now'] as $text) {
            $this->sendText($this->viewer, $text);
        }
        $this->assertSent("don't share contact details");
        $this->assertSent('between 1 and 300 characters');
        $this->assertSent("can't be sent");
        $this->assertSame(0, Like::query()->count());
        $this->assertSame('message', $this->viewer->fresh()->conversationState->step, 'they can still write a proper message');
    }

    public function test_one_message_per_person_and_the_daily_limit_applies(): void
    {
        config(['lovmi.likes.daily_limit' => 1]);
        $this->woman('Anna');
        $this->woman('Lilit');
        $this->sendText($this->viewer, '/search');
        $this->press('💌');
        $this->sendText($this->viewer, 'Hello there');
        $this->assertSame(1, Like::query()->count());

        // Limit reached: 💌 explains it and does not ask for a message.
        $this->press('💌');
        $this->assertSent('likes');
        $this->assertSame('card', $this->viewer->fresh()->conversationState->step);
        $this->assertSame(1, Like::query()->count());
    }

    public function test_a_report_keeps_the_personal_message_for_moderators(): void
    {
        $anna = $this->woman('Anna');
        $this->sendText($this->viewer, '/search');
        $this->press('💌');
        $this->sendText($this->viewer, 'You look nice');

        $this->tap($anna, 'l:report:'.$this->viewer->public_id);
        $this->tap($anna, 'r:c:harassment');
        $report = Report::query()->sole();
        $this->assertSame('You look nice', $report->like_message);
    }

    public function test_the_message_goes_to_the_profile_it_was_written_for(): void
    {
        $this->woman('Anna');
        $this->woman('Lilit');
        $this->sendText($this->viewer, '/search');
        $target = $this->candidate();
        $this->press('💌');
        $this->sendText($this->viewer, 'Only for you');

        $this->assertSame($target, User::query()->whereKey(Like::query()->sole()->liked_id)->value('public_id'));
        $this->assertNotSame($target, $this->candidate(), 'the next profile is shown afterwards');
    }

    public function test_other_flows_are_left_when_a_browsing_button_is_pressed(): void
    {
        $this->woman();
        $this->tap($this->viewer, 'p:e:name');
        $this->assertSame('edit', $this->viewer->fresh()->conversationState->flow);
        $this->press('👎');

        $this->assertSame('discovery', $this->viewer->fresh()->conversationState->flow);
        $this->assertNotSame('👎', $this->viewer->fresh()->profile->display_name);
    }

    /** Regression (round 7, pass 1): a real tap in the same second the card appeared is applied. */
    public function test_a_quick_real_tap_on_the_new_card_is_applied(): void
    {
        $this->woman('Anna');
        $this->sendText($this->viewer, '/search');
        $this->sendText($this->viewer, '👎'); // same second, but sent after the card arrived (higher message id)

        $this->assertSame(1, ProfileSkip::query()->count());
    }

    /** Regression (round 7, pass 1): contact details hidden with lookalikes, spacing or invisible characters are refused. */
    public function test_disguised_contact_details_are_refused(): void
    {
        $this->woman();
        $this->sendText($this->viewer, '/search');
        $this->press('💌');
        foreach (['＠my_handle', "@my\u{200B}_handle", '@ my_handle', '０９９１２３４５６', '0 9 9   1 2 3   4 5 6', 't . me / someone', 'т.me/someone', 'mysite.de'] as $text) {
            $this->sendText($this->viewer, $text);
        }
        $this->assertSame(0, Like::query()->count());

        $this->sendText($this->viewer, 'Let us meet at 7. Me too, I like jazz');
        $this->assertSame(1, Like::query()->count(), 'ordinary text is not mistaken for contact details');
    }

    /** Regression (round 7, pass 1): refused attempts are limited. */
    public function test_refused_messages_are_rate_limited(): void
    {
        $this->woman();
        $this->sendText($this->viewer, '/search');
        $this->press('💌');
        foreach (range(1, 10) as $i) {
            $this->sendText($this->viewer, "write me @handle_{$i}");
        }
        $this->sendText($this->viewer, 'A proper message');

        $this->assertSent('Too many messages were refused');
        $this->assertSame(0, Like::query()->count());
    }

    /** Regression (round 7, pass 1): a 💌 is not sent to a profile seen more than 30 minutes ago. */
    public function test_the_message_step_expires(): void
    {
        $this->woman();
        $this->sendText($this->viewer, '/search');
        $this->press('💌');
        $this->travel(31)->minutes();
        $this->sendText($this->viewer, 'Hello, much later');

        $this->assertSame(0, Like::query()->count());
        $this->assertSent('more than 30 minutes have passed');
        $this->assertSame('card', $this->viewer->fresh()->conversationState->step);
    }

    /** Regression (round 7, pass 1): the reporter's details never replace the 💌 kept for moderators. */
    public function test_the_personal_message_is_kept_apart_from_the_reporters_details(): void
    {
        $anna = $this->woman('Anna');
        $this->sendText($this->viewer, '/search');
        $this->press('💌');
        $this->sendText($this->viewer, 'You look nice');

        $this->tap($anna, 'l:report:'.$this->viewer->public_id);
        $this->tap($anna, 'r:c:harassment');
        $this->sendText($anna, 'He keeps writing to me');
        $this->tap($anna, 'r:block');

        $report = Report::query()->sole();
        $this->assertSame('You look nice', $report->like_message);
        $this->assertSame('He keeps writing to me', $report->description, 'the reporter\'s own words, separately');
    }

    /** Regression (round 7, pass 1): a liker card with a message and a long description stays within 1024 characters. */
    public function test_a_likes_card_with_a_message_and_a_long_bio_fits_the_caption_limit(): void
    {
        $this->openPremiumSections();
        $anna = $this->woman('Anna');
        $A = ProfileAttributes::class;
        $this->viewer->profile->update(['bio' => str_repeat('Long description. ', 27).'The end of it', 'interests' => array_slice($A::INTERESTS, 0, 5),
            'languages' => $A::LANGUAGES, 'intention' => $A::INTENTIONS[0], 'height_cm' => 180]);
        $this->sendText($this->viewer, '/search');
        $this->press('💌');
        $words = ['hiking', 'coffee', 'mountains', 'books', 'music', 'travel', 'jazz', 'sunsets', 'cooking', 'films', 'chess', 'running', 'lakes', 'poetry', 'museums', 'markets', 'bicycles', 'gardens', 'theatre', 'photography'];
        $this->sendText($this->viewer, 'Message text: I really like '.implode(', ', $words).' and also '.implode('; ', array_slice($words, 0, 8)).'.');
        $this->assertSame(1, Like::query()->count());

        $this->sendText($anna, '/likes');
        $caption = collect($this->telegramCalls('sendPhoto'))->last(fn ($c) => $c[1]['chat_id'] == $anna->telegram_id)[1]['caption'];
        $this->assertLessThanOrEqual(1024, mb_strlen(html_entity_decode(strip_tags($caption))));
        $this->assertStringContainsString('Message text: I really like', $caption);
        $this->assertStringContainsString('…', $caption, 'the description was shortened to make room');
    }

    /** Regression (round 7, pass 2): ordinary sentences, prices and "@ home" are not mistaken for contact details. */
    public function test_ordinary_text_is_not_refused_as_contact_details(): void
    {
        $filter = app(ContentFilter::class);
        foreach (['Nice profile. It seems we like the same music', 'Hi. Am I your type?', 'Love travel. By the way…',
            'Я из Еревана. Со мной не скучно', 'լավ ես. ես էլ', 'Price 50 000 - 70 000', 'I am @ work', 'Born in 1998, 182 cm'] as $text) {
            $this->assertNull($filter->likeMessage($text), $text);
            $this->assertNull($filter->bio($text), $text);
        }
    }

    /** Regression (round 7, pass 2): if a card is only half sent, the keyboard does not act on the previous profile. */
    public function test_a_half_sent_card_does_not_leave_the_previous_profile_current(): void
    {
        $anna = $this->woman('Anna');
        $lilit = $this->woman('Lilit');
        $this->photosFor($anna, 2);
        $this->photosFor($lilit, 2);
        $this->sendText($this->viewer, '/search');
        $first = $this->candidate();

        // The next card's album goes out, but its text is refused.
        Http::swap(new Factory);
        $this->fakeTelegram(['telegram.test/*/sendMessage' => Http::response(['ok' => false, 'error_code' => 500, 'description' => 'Internal Server Error'], 500)]);
        $this->press('👎');
        $this->assertNull($this->candidate(), 'no profile is current while the card is incomplete');

        $this->fakeTelegram();
        $this->press('❤️');
        $this->assertFalse(Like::query()->where('liked_id', User::query()->where('public_id', $first)->value('id'))->exists(), 'the skipped profile is not liked');
    }

    /** Regression (round 7, pass 2): Report still works on a 💌 card after Block. */
    public function test_report_works_after_blocking_someone_who_wrote(): void
    {
        $anna = $this->woman('Anna');
        $this->sendText($this->viewer, '/search');
        $this->press('💌');
        $this->sendText($this->viewer, 'Hello you');
        $this->tap($anna, 'l:block:'.$this->viewer->public_id);
        $this->tap($anna, 'l:report:'.$this->viewer->public_id);
        $this->tap($anna, 'r:c:harassment');

        $this->assertSame($this->viewer->id, Report::query()->sole()->reported_user_id);
    }

    /** Regression (round 7, pass 2): captions are measured as Telegram does (UTF-16; an emoji counts as two). */
    public function test_an_emoji_heavy_caption_fits_in_telegram_units(): void
    {
        $profile = $this->viewer->profile;
        $profile->bio = str_repeat('😀', 500);
        $caption = app(ProfileCard::class)->fittedCaption($profile, 'en', null, str_repeat('🌸', 300));

        $this->assertLessThanOrEqual(1024, ProfileCard::telegramLength(html_entity_decode(strip_tags($caption))));
    }

    /** Round 8: the profile text is the album caption — within Telegram's 1024 limit, the counter apart. */
    public function test_album_caption_holds_the_profile_and_fits_the_caption_limit(): void
    {
        $anna = $this->woman('Anna');
        $this->photosFor($anna, 3);
        $anna->profile->update(['bio' => str_repeat('💜', 500), 'intention' => 'serious', 'languages' => ['hy', 'ru', 'en']]); // 500 characters, 1000 UTF-16 units

        $this->sendText($this->viewer, '/search');

        $media = $this->telegramCalls('sendMediaGroup')[0][1]['media'];
        $this->assertCount(3, $media);
        $caption = $media[0]['caption'];
        $this->assertStringContainsString('<b>Anna, 25</b>', $caption);
        $this->assertStringEndsWith('…', $caption);
        $this->assertLessThanOrEqual(1024, ProfileCard::telegramLength(html_entity_decode(strip_tags($caption))));
        $this->assertStringNotContainsString('Likes remaining', $caption);
        // The current profile is the short line after the album (it holds the buttons).
        $this->assertSame($anna->public_id, $this->candidate());
        $this->assertStringContainsString('d:report:'.$anna->public_id, json_encode(collect($this->telegramCalls('sendMessage'))->last()[1]['reply_markup']));
    }

    private function photosFor(User $user, int $count): void
    {
        $user->profile->photos()->delete();
        for ($i = 0; $i < $count; $i++) {
            ProfilePhoto::query()->create(['profile_id' => $user->profile->id, 'telegram_file_id' => "f{$user->id}-{$i}", 'telegram_file_unique_id' => "u{$user->id}-{$i}", 'position' => $i]);
        }
        $user->profile->update(['photos_count' => $count]);
    }
}
