<?php

namespace Tests\Feature\Admin;

use App\Enums\AppealStatus;
use App\Enums\ModerationStatus;
use App\Enums\UserStatus;
use App\Filament\Resources\Appeals\Pages\ListAppeals;
use App\Filament\Resources\Appeals\Pages\ViewAppeal;
use App\Filament\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Filament\Resources\ModerationActions\Pages\ListModerationActions;
use App\Filament\Resources\ProfileReviews\Pages\ListProfileReviews;
use App\Models\Appeal;
use App\Models\AuditLog;
use App\Models\ModerationAction;
use App\Models\Profile;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

class ReviewAndAppealTest extends AdminTestCase
{
    public function test_review_queue_lists_held_first_then_oldest_and_approves_or_rejects(): void
    {
        $pendingOld = $this->member([], ['moderation_status' => 'pending', 'display_name' => 'Pendingold', 'bio' => 'Old pending bio'])->profile;
        $pendingNew = $this->member([], ['moderation_status' => 'pending'])->profile;
        $held = $this->member([], ['moderation_status' => 'held'])->profile;
        $approved = $this->member()->profile;
        $rejected = $this->member([], ['moderation_status' => 'rejected'])->profile;
        Profile::query()->whereKey($pendingOld->id)->update(['updated_at' => now()->subDays(2)]);
        Profile::query()->whereKey($pendingNew->id)->update(['updated_at' => now()->subHour()]);
        Profile::query()->whereKey($held->id)->update(['updated_at' => now()->subMinute()]);
        $admin = $this->signIn('moderator');

        $this->get('/admin/profile-review')->assertOk()->assertSee('Pendingold')->assertSee('Old pending bio')
            ->assertSee('/admin/photos/'.$pendingOld->photos->first()->id);

        Livewire::test(ListProfileReviews::class)
            ->assertCanSeeTableRecords([$held, $pendingOld, $pendingNew], inOrder: true)
            ->assertCanNotSeeTableRecords([$approved, $rejected])
            ->callAction(TestAction::make('approveProfile')->table($held))->assertHasNoActionErrors()
            ->callAction(TestAction::make('rejectProfile')->table($pendingOld), data: ['reason' => ''])->assertHasActionErrors(['reason' => 'required'])
            ->unmountAction()
            ->callAction(TestAction::make('rejectProfile')->table($pendingOld), data: ['reason' => 'Offensive bio.'])->assertHasNoActionErrors()
            ->assertCanNotSeeTableRecords([$held, $pendingOld])
            ->assertCanSeeTableRecords([$pendingNew]);

        $this->assertSame(ModerationStatus::Approved, $held->fresh()->moderation_status);
        $this->assertSame(ModerationStatus::Rejected, $pendingOld->fresh()->moderation_status);
        $this->assertDatabaseHas('moderation_actions', ['user_id' => $held->user_id, 'admin_user_id' => $admin->id, 'action' => 'profile_approve']);
        $this->assertDatabaseHas('moderation_actions', ['user_id' => $pendingOld->user_id, 'admin_user_id' => $admin->id, 'action' => 'profile_reject', 'reason' => 'Offensive bio.']);
        $this->assertAudited('moderation.profile_reject', $admin->id, $pendingOld->user_id);
    }

    public function test_appeals_list_pending_first_and_accepting_restores_the_member(): void
    {
        $banned = $this->member(['status' => UserStatus::Banned]);
        ModerationAction::query()->create(['user_id' => $banned->id, 'action' => 'ban', 'reason' => 'Original ban reason', 'created_at' => now()->subDay()]);
        $suspended = $this->member(['status' => UserStatus::Suspended, 'suspended_until' => now()->addDays(5)]);
        $old = $this->member(['status' => UserStatus::Banned]);
        $decided = Appeal::query()->create(['user_id' => $old->id, 'message' => 'Old appeal', 'status' => 'rejected', 'created_at' => now()->subDays(9)]);
        $first = Appeal::query()->create(['user_id' => $banned->id, 'message' => 'Please unban me', 'created_at' => now()->subDay()]);
        $second = Appeal::query()->create(['user_id' => $suspended->id, 'message' => 'I did nothing']);
        $admin = $this->signIn('moderator');

        Livewire::test(ListAppeals::class)
            ->assertCanSeeTableRecords([$first, $second, $decided], inOrder: true)
            ->assertActionHidden(TestAction::make('accept')->table($decided));

        $this->get('/admin/appeals/'.$first->id)->assertOk()->assertSee('Please unban me')->assertSee('Original ban reason')
            ->assertSee('/admin/members/'.$banned->id);

        Livewire::test(ViewAppeal::class, ['record' => $first->id])
            ->callAction('accept', data: ['note' => 'Ban was a mistake.'])->assertHasNoActionErrors()
            ->assertActionHidden('accept')->assertActionHidden('reject');

        $first->refresh();
        $this->assertSame(AppealStatus::Accepted, $first->status);
        $this->assertSame($admin->id, $first->reviewed_by_id);
        $this->assertSame('Ban was a mistake.', $first->decision_note);
        $this->assertSame(UserStatus::Active, $banned->fresh()->status);
        $this->assertAudited('appeal.accept', $admin->id, $first->id);
        $this->assertDatabaseHas('moderation_actions', ['user_id' => $banned->id, 'admin_user_id' => $admin->id, 'action' => 'restore']);

        Livewire::test(ListAppeals::class)
            ->callAction(TestAction::make('reject')->table($second), data: ['note' => ''])->assertHasActionErrors(['note' => 'required'])
            ->unmountAction()
            ->callAction(TestAction::make('reject')->table($second), data: ['note' => 'Suspension stands.'])->assertHasNoActionErrors();

        $this->assertSame(AppealStatus::Rejected, $second->fresh()->status);
        $this->assertSame(UserStatus::Suspended, $suspended->fresh()->status);
        $this->assertAudited('appeal.reject', $admin->id, $second->id);
    }

    public function test_moderation_history_and_audit_log_are_read_only_lists_with_filters(): void
    {
        $member = $this->member();
        $moderator = $this->admin('moderator');
        $admin = $this->signIn('super_admin');
        $ban = ModerationAction::query()->create(['user_id' => $member->id, 'admin_user_id' => $moderator->id, 'action' => 'ban', 'reason' => 'Ban reason text', 'created_at' => now()->subMinute()]);
        $note = ModerationAction::query()->create(['user_id' => $member->id, 'admin_user_id' => $admin->id, 'action' => 'note', 'reason' => 'Note text', 'created_at' => now()]);
        $older = AuditLog::query()->create(['admin_user_id' => $moderator->id, 'action' => 'moderation.ban', 'metadata' => ['action_id' => $ban->id], 'created_at' => now()->subHour()]);
        $newer = AuditLog::query()->create(['admin_user_id' => $admin->id, 'action' => 'settings.update', 'metadata' => [], 'created_at' => now()]);

        Livewire::test(ListModerationActions::class)
            ->assertCanSeeTableRecords([$note, $ban], inOrder: true)
            ->filterTable('action', 'ban')->assertCanSeeTableRecords([$ban])->assertCanNotSeeTableRecords([$note])
            ->resetTableFilters()
            ->filterTable('admin_user_id', $admin->id)->assertCanSeeTableRecords([$note])->assertCanNotSeeTableRecords([$ban])
            ->assertActionDoesNotExist(TestAction::make('delete')->table($ban))
            ->assertActionDoesNotExist(TestAction::make('edit')->table($ban));

        Livewire::test(ListAuditLogs::class)
            ->assertCanSeeTableRecords([$newer, $older], inOrder: true)
            ->filterTable('action', 'moderation.ban')->assertCanSeeTableRecords([$older])->assertCanNotSeeTableRecords([$newer])
            ->resetTableFilters()
            ->filterTable('admin_user_id', $admin->id)->assertCanSeeTableRecords([$newer])->assertCanNotSeeTableRecords([$older])
            ->assertActionDoesNotExist(TestAction::make('delete')->table($older))
            ->assertActionDoesNotExist(TestAction::make('edit')->table($older));

        $this->get('/admin/audit-log/'.$older->id)->assertNotFound();
        $this->get('/admin/audit-log/'.$older->id.'/edit')->assertNotFound();
        $this->get('/admin/audit-log/create')->assertNotFound();
        $this->assertContains($this->delete('/admin/audit-log/'.$older->id)->getStatusCode(), [404, 405]);
        $this->assertDatabaseHas('audit_logs', ['id' => $older->id]);
    }
}
