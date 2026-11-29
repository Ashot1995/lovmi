<?php

namespace Tests\Feature\Bot;

use App\Models\City;
use App\Models\Referral;
use App\Models\User;
use App\Services\AccountDeletionService;
use App\Services\LikeService;
use App\Services\ReferralService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReferralTest extends TestCase
{
    use RefreshDatabase;

    private User $referrer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeTelegram();
        $this->referrer = User::factory()->member(['gender' => 'man'])->create();
    }

    public function test_every_member_has_a_unique_code_and_a_deep_link(): void
    {
        $other = User::factory()->member()->create();

        $this->assertNotSame($this->referrer->referral_code, $other->referral_code);
        $this->assertSame('https://t.me/Lovmi_bot?start=ref_'.$this->referrer->referral_code, app(ReferralService::class)->link($this->referrer));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{1,64}$/', 'ref_'.$this->referrer->referral_code);

        $this->sendText($this->referrer, '/invite');
        $this->assertSent('?start=ref_'.$this->referrer->referral_code, $this->referrer);
    }

    public function test_funnel_is_tracked_from_link_to_activation(): void
    {
        $tg = 7_200_000_001;
        $this->sendText($tg, '/start ref_'.$this->referrer->referral_code);

        $referral = Referral::query()->firstOrFail();
        $this->assertSame($this->referrer->id, $referral->referrer_id);
        $this->assertNotNull($referral->link_used_at);
        $this->assertNull($referral->registered_at);
        $this->assertSame(1, $this->referrer->fresh()->referral_link_uses);

        $this->tap($tg, 'reg:begin');
        $this->tap($tg, 'lang:en');
        $this->tap($tg, 'reg:accept');
        $this->assertNotNull($referral->fresh()->registered_at);
        $this->assertNull($referral->fresh()->profile_completed_at);

        $this->sendText($tg, 'Nare');
        $this->sendText($tg, '02.02.1999');
        $this->tap($tg, 'reg:g:woman');
        $this->tap($tg, 'reg:i:men');
        $this->sendText($tg, '🏙 Choose a city');
        $this->tap($tg, 'reg:c:AM');
        $this->tap($tg, 'reg:ct:'.City::query()->where('name_en', 'Yerevan')->value('id'));
        $this->sendPhoto($tg);
        $this->tap($tg, 'reg:pd');
        $this->tap($tg, 'reg:bs');
        $this->tap($tg, 'reg:in:skip');
        $this->tap($tg, 'reg:tgok');
        $this->tap($tg, 'reg:publish');
        $this->assertNotNull($referral->fresh()->profile_completed_at);
        $this->assertNull($referral->fresh()->activated_at);

        app(LikeService::class)->like(User::query()->where('telegram_id', $tg)->first(), $this->referrer);
        $this->assertNotNull($referral->fresh()->activated_at);

        $this->assertSame(['link_uses' => 1, 'joined' => 1, 'completed' => 1, 'activated' => 1], app(ReferralService::class)->stats($this->referrer->fresh()));
    }

    public function test_self_referral_is_ignored(): void
    {
        $this->sendText($this->referrer, '/start ref_'.$this->referrer->referral_code);

        $this->assertSame(0, Referral::query()->count());
        $this->assertSame(0, $this->referrer->fresh()->referral_link_uses);
    }

    public function test_link_openers_are_not_counted_as_joined(): void
    {
        $this->sendText(7_200_000_050, '/start ref_'.$this->referrer->referral_code);
        $this->sendText(7_200_000_050, '/start ref_'.$this->referrer->referral_code);

        $stats = app(ReferralService::class)->stats($this->referrer->fresh());
        $this->assertSame(1, $stats['link_uses']);
        $this->assertSame(0, $stats['joined']);
    }

    public function test_existing_accounts_and_repeat_links_are_not_attributed(): void
    {
        $second = User::factory()->member(['gender' => 'man'])->create();
        $existing = User::factory()->member()->create();
        $this->sendText($existing, '/start ref_'.$this->referrer->referral_code);
        $this->assertSame(0, Referral::query()->count());

        $tg = 7_200_000_002;
        $this->sendText($tg, '/start ref_'.$this->referrer->referral_code);
        $this->sendText($tg, '/start ref_'.$this->referrer->referral_code);
        $this->sendText($tg, '/start ref_'.$second->referral_code);

        $this->assertSame(1, Referral::query()->count());
        $this->assertSame($this->referrer->id, Referral::query()->value('referrer_id'));
    }

    public function test_unknown_or_malformed_codes_are_ignored(): void
    {
        foreach (['ref_NOPE1234', 'ref_', 'ref_<script>', 'somethingelse', 'ref_'.str_repeat('A', 40)] as $i => $payload) {
            $this->sendText(7_200_000_010 + $i, '/start '.$payload);
        }

        $this->assertSame(0, Referral::query()->count());
        $this->assertSame(5, User::query()->where('status', 'registering')->count());
    }

    public function test_deleting_and_rejoining_does_not_create_new_referrals(): void
    {
        $tg = 7_200_000_003;
        $this->sendText($tg, '/start ref_'.$this->referrer->referral_code);
        app(AccountDeletionService::class)->delete(User::query()->where('telegram_id', $tg)->first());
        $this->assertSame(0, Referral::query()->count());

        $this->sendText($tg, '/start ref_'.$this->referrer->referral_code);
        $this->assertSame(0, Referral::query()->count());
    }

    public function test_database_enforces_single_attribution_and_no_self_referral(): void
    {
        $friend = User::factory()->create();
        Referral::query()->create(['referrer_id' => $this->referrer->id, 'referred_user_id' => $friend->id, 'link_used_at' => now()]);

        try {
            \DB::transaction(fn () => Referral::query()->create(['referrer_id' => $this->referrer->id, 'referred_user_id' => $friend->id, 'link_used_at' => now()]));
            $this->fail('Duplicate attribution was accepted.');
        } catch (QueryException) {
        }

        $this->expectException(QueryException::class);
        Referral::query()->create(['referrer_id' => $friend->id, 'referred_user_id' => $friend->id, 'link_used_at' => now()]);
    }
}
