<?php

namespace Tests\Feature\Admin;

use App\Enums\ReportCategory;
use App\Enums\ReportStatus;
use App\Enums\UserStatus;
use App\Filament\Resources\Reports\Pages\ListReports;
use App\Filament\Resources\Reports\Pages\ViewReport;
use App\Models\Report;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

class ReportManagementTest extends AdminTestCase
{
    private function report(array $attributes = []): Report
    {
        return Report::factory()->create($attributes + [
            'reported_user_id' => $this->member()->id,
            'reporter_id' => $this->member()->id,
        ]);
    }

    public function test_queue_defaults_to_pending_sorted_by_priority_then_age(): void
    {
        $spamOld = $this->report(['created_at' => now()->subDays(3)]);
        $threat = $this->report(['category' => ReportCategory::Threat, 'priority' => ReportCategory::Threat->priority(), 'created_at' => now()->subDay()]);
        $spamNew = $this->report(['created_at' => now()->subHour()]);
        $underage = $this->report(['category' => ReportCategory::Underage, 'priority' => ReportCategory::Underage->priority()]);
        $resolved = $this->report(['status' => 'resolved']);
        $inReview = $this->report(['status' => 'in_review']);
        $this->signIn('support');

        Livewire::test(ListReports::class)
            ->assertSet('activeTab', 'pending')
            ->assertCanSeeTableRecords([$underage, $threat, $spamOld, $spamNew], inOrder: true)
            ->assertCanNotSeeTableRecords([$resolved, $inReview])
            ->set('activeTab', 'in_review')->assertCanSeeTableRecords([$inReview])->assertCanNotSeeTableRecords([$spamOld])
            ->set('activeTab', 'resolved')->assertCanSeeTableRecords([$resolved])
            ->set('activeTab', 'dismissed')->assertCanNotSeeTableRecords([$resolved, $spamOld])
            ->set('activeTab', 'all')->assertCanSeeTableRecords([$resolved, $inReview, $spamOld])
            // reports.view alone cannot act.
            ->assertActionHidden(TestAction::make('assign')->table($spamOld))
            ->assertActionHidden(TestAction::make('resolve')->table($spamOld))
            ->assertActionHidden(TestAction::make('ban')->table($spamOld));
    }

    public function test_assign_resolve_and_dismiss(): void
    {
        $first = $this->report();
        $second = $this->report();
        $admin = $this->signIn('moderator');

        Livewire::test(ListReports::class)
            ->callAction(TestAction::make('assign')->table($first))->assertHasNoActionErrors();
        $first->refresh();
        $this->assertSame(ReportStatus::InReview, $first->status);
        $this->assertSame($admin->id, $first->assigned_admin_id);
        $this->assertAudited('report.assign', $admin->id, $first->id);

        Livewire::test(ViewReport::class, ['record' => $first->id])
            ->assertActionHidden('assign')
            ->callAction('resolve', data: ['note' => 'Handled by warning.'])->assertHasNoActionErrors()
            ->assertActionHidden('resolve')->assertActionHidden('dismiss');
        $first->refresh();
        $this->assertSame(ReportStatus::Resolved, $first->status);
        $this->assertSame($admin->id, $first->resolved_by_id);
        $this->assertSame('Handled by warning.', $first->resolution_note);
        $this->assertNotNull($first->resolved_at);
        $this->assertAudited('report.resolved', $admin->id, $first->id);

        Livewire::test(ListReports::class)
            ->callAction(TestAction::make('dismiss')->table($second))->assertHasNoActionErrors();
        $second->refresh();
        $this->assertSame(ReportStatus::Dismissed, $second->status);
        $this->assertNull($second->resolution_note);
        $this->assertAudited('report.dismissed', $admin->id, $second->id);
    }

    public function test_support_cannot_manage_reports(): void
    {
        $report = $this->report();
        $this->signIn('support');

        $page = Livewire::test(ViewReport::class, ['record' => $report->id])->assertActionHidden('resolve')->assertActionHidden('ban');
        foreach (['assign' => [], 'resolve' => ['note' => 'x'], 'dismiss' => [], 'ban' => ['reason' => 'x']] as $action => $data) {
            try {
                $page->callAction($action, data: $data);
            } catch (\Throwable) {
            }
        }

        $report->refresh();
        $this->assertSame(ReportStatus::Pending, $report->status);
        $this->assertNull($report->assigned_admin_id);
        $this->assertSame(UserStatus::Active, $report->reportedUser->status);
    }

    public function test_acting_on_the_member_from_a_report_links_and_resolves_it(): void
    {
        $warned = $this->report();
        $suspended = $this->report();
        $banned = $this->report();
        $admin = $this->signIn('moderator');

        Livewire::test(ListReports::class)
            ->callAction(TestAction::make('warn')->table($warned), data: ['reason' => 'First warning.'])->assertHasNoActionErrors()
            ->callAction(TestAction::make('suspend')->table($suspended), data: ['days' => 7, 'reason' => 'Harassment.'])->assertHasNoActionErrors();
        Livewire::test(ViewReport::class, ['record' => $banned->id])
            ->callAction('ban', data: ['reason' => 'Scammer.'])->assertHasNoActionErrors();

        $this->assertSame(1, $warned->reportedUser->fresh()->warnings_count);
        $this->assertSame(UserStatus::Suspended, $suspended->reportedUser->fresh()->status);
        $this->assertSame(UserStatus::Banned, $banned->reportedUser->fresh()->status);
        $this->assertDatabaseHas('banned_identities', ['identity_hash' => $banned->reportedUser->identity_hash]);

        foreach ([[$warned, 'warning'], [$suspended, 'suspend'], [$banned, 'ban']] as [$report, $type]) {
            $this->assertDatabaseHas('moderation_actions', ['report_id' => $report->id, 'user_id' => $report->reported_user_id, 'admin_user_id' => $admin->id, 'action' => $type]);
            $this->assertSame(ReportStatus::Resolved, $report->fresh()->status);
            $this->assertSame($admin->id, $report->fresh()->resolved_by_id);
            $this->assertAudited('report.resolved', $admin->id, $report->id);
        }
    }

    public function test_view_shows_the_description_member_summary_and_other_reports(): void
    {
        $member = $this->member([], ['display_name' => 'Reportedina', 'bio' => 'Bio under review']);
        $report = $this->report(['reported_user_id' => $member->id, 'description' => 'Sends threats']);
        $this->report(['reported_user_id' => $member->id, 'description' => 'Earlier complaint']);
        $this->report(['description' => 'Unrelated complaint']);
        $this->signIn('moderator');

        $this->get('/admin/reports/'.$report->id)->assertOk()
            ->assertSee('Sends threats')->assertSee('Reportedina')->assertSee('Bio under review')
            ->assertSee('Earlier complaint')->assertDontSee('Unrelated complaint')
            ->assertSee('/admin/members/'.$member->id)
            ->assertDontSee($member->identity_hash)->assertDontSee((string) $member->telegram_id);
    }
}
