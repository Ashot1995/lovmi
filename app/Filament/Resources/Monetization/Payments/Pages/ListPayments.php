<?php

namespace App\Filament\Resources\Monetization\Payments\Pages;

use App\Filament\Resources\Monetization\Payments\PaymentActions;
use App\Filament\Resources\Monetization\Payments\PaymentResource;
use Filament\Resources\Pages\ListRecords;

class ListPayments extends ListRecords
{
    protected static string $resource = PaymentResource::class;

    protected function getHeaderActions(): array
    {
        return [PaymentActions::export(), PaymentActions::reconcile()];
    }
}
