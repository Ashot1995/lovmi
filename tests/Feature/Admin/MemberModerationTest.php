<?php

namespace Tests\Feature\Admin;

use App\Enums\ModerationStatus;
use App\Enums\UserStatus;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Filament\Resources\Reports\Pages\ViewReport;
use App\Models\AuditLog;
use App\Models\ModerationAction;
use App\Models\Report;
use App\Models\User;
use Livewire\Livewire;

class MemberModerationTest extends AdminTestCase
{
    public function test_list_shows_members_and_searches_without_exposing_telegram_identifiers(): void
    {
        $anna = $this->member(['telegram_username' => 'anna_handle'], ['display_name' => 'Annabelle']);
        $boris = $this->member(['telegram_username' => 'boris_handle'], ['display_name' => 'Borislav']);
        Report::factory()->create(['reported_user_id' => $boris->id]);
        $this->signIn('moderator');

        $this->get('/admin/members')->assertOk()->assertSee('Annabelle')->assertSee('Borislav')
            ->assertDontSee('anna_handle')->assertDontSee((string) $anna->telegram_id)->assertDontSee($anna->identity_hash);

        Livewire::test(ListMembers::class)
            ->assertCanSeeTableRecords([$anna, $boris])
            ->searchTable('annab')->assertCanSeeTableRecords([$anna])->assertCanNotSeeTableRecords([$boris])
            ->searchTable('@boris_handle')->assertCanSeeTableRecords([$boris])->assertCanNotSeeTableRecords([$anna])
            ->searchTable($anna->public_id)->assertCanSeeTableRecords([$anna])->assertCanNotSeeTableRecords([$boris])
            ->searchTable((string) $boris->telegram_id)->assertCanSeeTableRecords([$boris])->assertCanNotSeeTableRecords([$anna])
            ->searchTable(null)
            ->filterTable('status', UserStatus::Banned->value)->assertCanNotSeeTableRecords([$anna, $boris])
            ->resetTableFilters()
            ->filterTable('created_at', ['created_from' => now()->addDay()->toDateString()])->assertCanNotSeeTableRecords([$anna, $boris])
            ->resetTableFilters()
            ->filterTable('created_at', ['created_from' => now()->subDay()->toDateString(), 'created_until' => now()->toDateString()])
            ->assertCanSeeTableRecords([$anna, $boris]);
    }

    public function test_viewing_a_member_is_audited_and_never_shows_the_identity_hash(): void
    {
        $member = $this->member(['telegram_username' => 'anna_handle'], ['display_name' => 'Annabelle', 'bio' => 'Likes hiking.'], 2);
        Report::factory()->create(['reported_user_id' => $member->id, 'description' => 'Rude messages']);
        $admin = $this->signIn('support');

        $this->get('/admin/members/'.$member->id)->assertOk()
            ->assertSee('Annabelle')->assertSee('Likes hiking.')->assertSee('@anna_handle')->assertSee((string) $member->telegram_id)
            ->assertSee('Rude messages')
            ->assertSee('/admin/photos/'.$member->profile->photos[0]->id)
            ->assertDontSee($member->identity_hash)
            ->assertDontSee($member->profile->photos[0]->telegram_file_id)
            ->assertDontSee('telegram.test')->assertDontSee(config('telegram.bot_token'));

        $log = AuditLog::query()->where('action', 'member.view')->sole();
        $this->assertSame($admin->id, $log->admin_user_id);
        $this->assertSame('User', $log->subject_type);
        $this->assertSame($member->id, $log->subject_id);
    }

    public function test_note_and_warn(): void
    {
        $member = $this->member();
        $admin = $this->signIn('moderator');

        Livewire::test(ViewMember::class, ['record' => $member->id])
            ->callAction('note', data: ['reason' => ''])->assertHasActionErrors(['reason' => 'required'])->unmountAction()
            ->callAction('note', data: ['reason' => str_repeat('x', 1001)])->assertHasActionErrors(['reason'])->unmountAction()
            ->callAction('note', data: ['reason' => 'Watch this account.'])->assertHasNoActionErrors()
            ->callAction('warn', data: ['reason' => 'Be polite.'])->assertHasNoActionErrors();

        $this->assertSame(1, $member->fresh()->warnings_count);
        $this->assertDatabaseHas('moderation_actions', ['user_id' => $member->id, 'admin_user_id' => $admin->id, 'action' => 'note', 'reason' => 'Watch this account.']);
        $this->assertDatabaseHas('moderation_actions', ['user_id' => $member->id, 'admin_user_id' => $admin->id, 'action' => 'warning', 'reason' => 'Be polite.']);
        $this->assertAudited('moderation.note', $admin->id, $member->id);
        $this->assertAudited('moderation.warning', $admin->id, $member->id);
        $this->assertSent('Be polite.', $member);
        $this->assertNotSent('Watch this account.');
    }

    public function test_suspend_then_restore(): void
    {
        $member = $this->member();
        $admin = $this->signIn('moderator');
        $this->travelTo(now()->startOfSecond());

        $page = Livewire::test(ViewMember::class, ['record' => $member->id])
            ->assertActionHidden('restore')
            ->callAction('suspend', data: ['days' => 99, 'reason' => 'Spam.'])->assertHasActionErrors(['days'])->unmountAction()
            ->callAction('suspend', data: ['days' => 3, 'reason' => 'Spam.'])->assertHasNoActionErrors();

        $member->refresh();
        $this->assertSame(UserStatus::Suspended, $member->status);
        $this->assertTrue($member->suspended_until->equalTo(now()->addDays(3)));
        $action = ModerationAction::query()->where('action', 'suspend')->sole();
        $this->assertSame([$member->id, $admin->id, 'Spam.'], [$action->user_id, $action->admin_user_id, $action->reason]);
        $this->assertTrue($action->expires_at->equalTo(now()->addDays(3)));
        $this->assertAudited('moderation.suspend', $admin->id, $member->id);

        $page->assertActionVisible('restore')
            ->callAction('restore', data: ['reason' => 'Mistake.'])->assertHasNoActionErrors();

        $member->refresh();
        $this->assertSame(UserStatus::Active, $member->status);
        $this->assertNull($member->suspended_until);
        $this->assertDatabaseHas('moderation_actions', ['user_id' => $member->id, 'admin_user_id' => $admin->id, 'action' => 'restore', 'reason' => 'Mistake.']);
        $this->assertAudited('moderation.restore', $admin->id, $member->id);
    }

    public function test_ban_records_the_identity_and_restore_lifts_it(): void
    {
        $member = $this->member();
        $admin = $this->signIn('moderator');

        $page = Livewire::test(ViewMember::class, ['record' => $member->id])
            ->callAction('ban', data: ['reason' => 'Scam.'])->assertHasNoActionErrors();

        $this->assertSame(UserStatus::Banned, $member->fresh()->status);
        $this->assertDatabaseHas('moderation_actions', ['user_id' => $member->id, 'admin_user_id' => $admin->id, 'action' => 'ban', 'reason' => 'Scam.']);
        $this->assertDatabaseHas('banned_identities', ['identity_hash' => $member->identity_hash]);
        $this->assertAudited('moderation.ban', $admin->id, $member->id);
        $this->assertSent('Scam.', $member);

        $page->assertActionHidden('ban')->assertActionHidden('suspend')
            ->callAction('restore', data: ['reason' => 'Appeal by email.'])->assertHasNoActionErrors();

        $this->assertSame(UserStatus::Active, $member->fresh()->status);
        $this->assertDatabaseMissing('banned_identities', ['identity_hash' => $member->identity_hash]);
        $this->assertAudited('moderation.restore', $admin->id, $member->id);
    }

    public function test_support_can_neither_restore_nor_restrict(): void
    {
        $member = $this->member(['status' => UserStatus::Banned]);
        $this->signIn('support');

        Livewire::test(ViewMember::class, ['record' => $member->id])
            ->assertActionHidden('restore')
            ->assertActionHidden('ban')
            ->assertActionVisible('note');

        $this->assertSame(UserStatus::Banned, $member->fresh()->status);
    }

    public function test_profile_reject_approve_and_photo_removal(): void
    {
        $member = $this->member([], [], 2);
        $other = $this->member();
        $admin = $this->signIn('moderator');
        [$first, $second] = $member->profile->photos->all();

        $page = Livewire::test(ViewMember::class, ['record' => $member->id])
            ->assertActionHidden('approveProfile')
            ->callAction('rejectProfile', data: ['reason' => 'Fake photos.'])->assertHasNoActionErrors();
        $this->assertSame(ModerationStatus::Rejected, $member->profile->fresh()->moderation_status);
        $this->assertDatabaseHas('moderation_actions', ['user_id' => $member->id, 'admin_user_id' => $admin->id, 'action' => 'profile_reject', 'reason' => 'Fake photos.']);

        $page->callAction('approveProfile')->assertHasNoActionErrors();
        $this->assertSame(ModerationStatus::Approved, $member->profile->fresh()->moderation_status);
        $this->assertAudited('moderation.profile_approve', $admin->id, $member->id);

        // A photo of another member is never accepted.
        $foreign = $other->profile->photos->first();
        try {
            $page->callAction('removePhoto', data: ['photo_id' => $foreign->id, 'reason' => 'Not yours.']);
        } catch (\Throwable) {
        }
        $this->assertDatabaseHas('profile_photos', ['id' => $foreign->id]);

        Livewire::test(ViewMember::class, ['record' => $member->id])
            ->callAction('removePhoto', data: ['photo_id' => $first->id, 'reason' => 'Nudity.'])->assertHasNoActionErrors();
        $this->assertDatabaseMissing('profile_photos', ['id' => $first->id]);
        $this->assertDatabaseHas('profile_photos', ['id' => $second->id, 'position' => 0]);
        $this->assertSame(1, $member->profile->fresh()->photos_count);
        $this->assertDatabaseHas('moderation_actions', ['user_id' => $member->id, 'action' => 'photo_remove', 'reason' => 'Nudity.']);
    }

    public function test_view_renders_for_accounts_without_a_profile_and_general_reports(): void
    {
        $registering = User::factory()->create();
        $deleted = User::factory()->create(['status' => UserStatus::Deleted, 'telegram_id' => null, 'telegram_username' => null, 'deleted_at' => now()]);
        $general = Report::factory()->create(['reported_user_id' => null, 'reporter_id' => $registering->id, 'description' => 'General safety concern']);
        $this->signIn('moderator');

        $this->get('/admin/members/'.$registering->id)->assertOk()->assertSee('Not completed')->assertSee('No photos');
        $this->get('/admin/members/'.$deleted->id)->assertOk()->assertSee('Removed');
        $this->get('/admin/reports/'.$general->id)->assertOk()->assertSee('General safety concern')->assertDontSee('Other reports about this member');
        $this->get('/admin/reports')->assertOk()->assertSee('General report');

        // A deleted account can still be banned while its identity hash is retained (no escape by
        // deleting before review); nothing else applies to it.
        Livewire::test(ViewMember::class, ['record' => $deleted->id])
            ->assertActionVisible('ban')->assertActionHidden('suspend')->assertActionHidden('warn')->assertActionHidden('removePhoto')
            ->callAction('ban', data: ['reason' => 'Scam reported before deletion.'])->assertHasNoActionErrors();
        $this->assertDatabaseHas('banned_identities', ['identity_hash' => $deleted->identity_hash]);
        $this->assertSame(UserStatus::Deleted, $deleted->fresh()->status);

        $deleted->update(['identity_hash' => null]); // after the retention purge
        Livewire::test(ViewMember::class, ['record' => $deleted->id])->assertActionHidden('ban');
        Livewire::test(ViewReport::class, ['record' => $general->id])
            ->assertActionHidden('ban')->assertActionHidden('warn')->assertActionHidden('suspend')->assertActionVisible('dismiss');
    }
}
