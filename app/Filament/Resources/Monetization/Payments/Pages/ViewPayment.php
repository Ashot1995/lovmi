<?php

namespace App\Filament\Resources\Monetization\Payments\Pages;

use App\Filament\Resources\Monetization\Payments\PaymentActions;
use App\Filament\Resources\Monetization\Payments\PaymentResource;
use App\Services\AuditLogger;
use Filament\Resources\Pages\ViewRecord;

class ViewPayment extends ViewRecord
{
    protected static string $resource = PaymentResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        // Financial record access is recorded (after authorization passed).
        app(AuditLogger::class)->log('payment.view', $this->getRecord());
    }

    public function getTitle(): string
    {
        return 'Payment '.$this->getRecord()->public_id;
    }

    protected function getHeaderActions(): array
    {
        return [PaymentActions::refund()];
    }
}
