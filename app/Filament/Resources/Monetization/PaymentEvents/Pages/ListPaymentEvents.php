<?php

namespace App\Filament\Resources\Monetization\PaymentEvents\Pages;

use App\Filament\Resources\Monetization\PaymentEvents\PaymentEventResource;
use App\Filament\Resources\Monetization\Payments\PaymentActions;
use Filament\Resources\Pages\ListRecords;

class ListPaymentEvents extends ListRecords
{
    protected static string $resource = PaymentEventResource::class;

    protected static ?string $title = 'Payment events needing attention';

    protected function getHeaderActions(): array
    {
        return [PaymentActions::reconcile()];
    }
}
