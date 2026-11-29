<?php

namespace Tests\Feature\Admin;

use App\Enums\UserStatus;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Models\AccountDeletionRequest;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\LikeService;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;

/** Super administrators can delete a member's account from the panel; nobody else can. */
class MemberDeletionTest extends AdminTestCase
{
    public function test_super_admin_deletes_a_member_like_their_own_delete(): void
    {
        $admin = $this->signIn('super_admin');
        $member = $this->member(['telegram_username' => 'gone_handle'], ['display_name' => 'Gone']);
        $other = $this->member([], ['display_name' => 'Other']);
        app(LikeService::class)->like($member, $other);
        $telegramId = $member->telegram_id;

        Livewire::test(ViewMember::class, ['record' => $member->id])
            ->callAction('deleteMember', ['reason' => 'Fake profile, confirmed', 'notify' => true, 'confirm' => 'DELETE'])
            ->assertHasNoActionErrors()
            ->assertRedirect();

        $member->refresh();
        $this->assertSame(UserStatus::Deleted, $member->status);
        $this->assertNull($member->telegram_id);
        $this->assertNull($member->telegram_username);
        $this->assertNull($member->profile);
        $this->assertDatabaseMissing('likes', ['liker_id' => $member->id]);
        $this->assertTrue(AccountDeletionRequest::query()->where('user_id', $member->id)->exists());
        $this->assertNotNull($member->identity_hash); // kept for the retention window (bans, like counter)
        $this->assertTrue(AuditLog::query()->where('action', 'member.delete')->where('admin_user_id', $admin->id)->exists());

        $sent = collect($this->telegramCalls('sendMessage'))->last();
        $this->assertEquals($telegramId, $sent[1]['chat_id']);
        $this->assertStringContainsString('Fake profile, confirmed', $sent[1]['text']);
        $this->assertSame(UserStatus::Active, $other->fresh()->status);
    }

    public function test_confirmation_and_reason_are_required(): void
    {
        $this->signIn('super_admin');
        $member = $this->member();

        Livewire::test(ViewMember::class, ['record' => $member->id])
            ->callAction('deleteMember', ['reason' => 'x', 'notify' => false, 'confirm' => 'delete'])
            ->assertHasActionErrors(['confirm']);
        Livewire::test(ViewMember::class, ['record' => $member->id])
            ->callAction('deleteMember', ['reason' => '', 'notify' => false, 'confirm' => 'DELETE'])
            ->assertHasActionErrors(['reason']);

        $this->assertNotSame(UserStatus::Deleted, $member->fresh()->status);
    }

    public function test_without_notification_nothing_is_sent_and_renewal_is_stopped(): void
    {
        $this->signIn('super_admin');
        $member = $this->member();
        Payment::query()->create([
            'public_id' => 'paydeltest00001', 'user_id' => $member->id, 'identity_hash' => $member->identity_hash, 'telegram_user_id' => $member->telegram_id,
            'kind' => 'subscription', 'quantity' => 1, 'currency' => 'XTR', 'stars' => 100, 'telegram_payment_charge_id' => 'charge-del-1',
            'status' => 'paid', 'paid_at' => now(), 'is_recurring' => true, 'is_first_recurring' => true,
        ]);
        Subscription::query()->create(['user_id' => $member->id, 'identity_hash' => $member->identity_hash, 'source' => 'stars', 'status' => 'active',
            'auto_renew' => true, 'telegram_payment_charge_id' => 'charge-del-1', 'started_at' => now(), 'current_period_end' => now()->addDays(20)]);

        Livewire::test(ViewMember::class, ['record' => $member->id])
            ->callAction('deleteMember', ['reason' => 'Requested by email', 'notify' => false, 'confirm' => 'DELETE']);

        $this->assertSame([], $this->telegramCalls('sendMessage'));
        $this->assertCount(1, $this->telegramCalls('editUserStarSubscription'));
        $this->assertFalse(Subscription::query()->sole()->auto_renew);
    }

    public static function otherRoles(): array
    {
        return ['moderator' => ['moderator'], 'support' => ['support'], 'analyst' => ['analyst']];
    }

    #[DataProvider('otherRoles')]
    public function test_other_roles_cannot_delete_members(string $role): void
    {
        $member = $this->member();
        $this->signIn($role);

        if ($this->get('/admin/members/'.$member->id)->status() === 403) {
            // This role cannot even open the member (e.g. analyst).
            $this->assertNotSame(UserStatus::Deleted, $member->fresh()->status);

            return;
        }
        $page = Livewire::test(ViewMember::class, ['record' => $member->id])->assertActionHidden('deleteMember');
        try {
            $page->callAction('deleteMember', ['reason' => 'x', 'notify' => false, 'confirm' => 'DELETE']);
        } catch (\Throwable) {
            // Refusing loudly is fine.
        }
        $this->assertNotSame(UserStatus::Deleted, User::query()->find($member->id)->status);
    }

    public function test_deleted_member_shows_no_delete_button(): void
    {
        $this->signIn('super_admin');
        $member = $this->member(['status' => UserStatus::Deleted]);
        Livewire::test(ViewMember::class, ['record' => $member->id])->assertActionHidden('deleteMember');
    }
}
