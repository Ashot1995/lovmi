<?php

namespace App\Filament\Resources\Members\Pages;

use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Monetization\Subscriptions\SubscriptionActions;
use App\Filament\Support\ModerationActions;
use App\Services\AuditLogger;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\ViewRecord;

class ViewMember extends ViewRecord
{
    protected static string $resource = MemberResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        // Opening a member's record is sensitive access and is always recorded (after authorization passed).
        app(AuditLogger::class)->log('member.view', $this->getRecord());
    }

    public function getTitle(): string
    {
        return $this->getRecord()->profile?->display_name ?? 'Member '.$this->getRecord()->public_id;
    }

    protected function getHeaderActions(): array
    {
        return [
            ModerationActions::note(),
            ModerationActions::warn(),
            ModerationActions::suspend(),
            ModerationActions::ban(),
            ModerationActions::restore(),
            ActionGroup::make([
                ModerationActions::liftUnderageLock(),
                ModerationActions::approveProfile(),
                ModerationActions::rejectProfile(),
                ModerationActions::removePhoto(),
            ])->label('Profile')->button()->color('gray'),
            SubscriptionActions::grant(),
            ModerationActions::deleteMember(),
        ];
    }
}
