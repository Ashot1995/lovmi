<?php

namespace App\Filament\Resources\Monetization\Products;

use App\Filament\Support\Access;
use App\Filament\Support\MonetizationAudit;
use App\Models\Product;
use App\Monetization\Catalog;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/** Product changes (monetization.manage, re-checked in every handler). Each one is confirmed and audited. */
class ProductActions
{
    /** @return list<Action> */
    public static function all(): array
    {
        return [static::toggleActive(), static::edit(), static::changePrice()];
    }

    public static function toggleActive(): Action
    {
        return static::make('toggleActive')
            ->label(fn (Product $record): string => $record->is_active ? 'Deactivate' : 'Activate')
            ->icon(fn (Product $record): Heroicon => $record->is_active ? Heroicon::OutlinedPauseCircle : Heroicon::OutlinedPlayCircle)
            ->color(fn (Product $record): string => $record->is_active ? 'gray' : 'success')
            ->requiresConfirmation()
            ->modalHeading(fn (Product $record): string => ($record->is_active ? 'Deactivate ' : 'Activate ').$record->code.'?')
            ->modalDescription(fn (Product $record): string => $record->is_active
                ? 'The product can no longer be bought. Orders already created can still be paid until they expire; what members already bought is not affected.'
                : 'The product becomes purchasable as soon as its feature allows purchase and payments are enabled.')
            ->action(function (Product $record): void {
                $admin = Access::require('monetization.manage');
                $record = Product::query()->findOrFail($record->id);
                $record->update(['is_active' => ! $record->is_active]);
                MonetizationAudit::both('product.'.($record->is_active ? 'activate' : 'deactivate'), $record, ['code' => $record->code], $admin->id);
                Notification::make()->title($record->code.($record->is_active ? ' activated.' : ' deactivated.'))->success()->send();
            });
    }

    public static function edit(): Action
    {
        return static::make('editProduct')
            ->label('Edit quantity / sort')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->fillForm(fn (Product $record): array => ['quantity' => $record->quantity, 'sort' => $record->sort])
            ->modalHeading(fn (Product $record): string => 'Edit '.$record->code)
            ->modalDescription('Quantity is boost minutes or the pack size. It applies to orders created from now on; earlier orders keep the quantity they were created with. A subscription always lasts 30 days.')
            ->schema(fn (Product $record): array => [
                // A Stars subscription period is always 30 days: no quantity field for it.
                TextInput::make('quantity')->label('Quantity: '.(ProductResource::QUANTITY_HELP[$record->kind] ?? ''))
                    ->required()->integer()->minValue(1)->maxValue($record->kind === 'boost' ? 10_080 : 10_000)
                    ->hidden($record->kind === 'subscription'),
                TextInput::make('sort')->required()->integer()->minValue(0)->maxValue(1000),
            ])
            ->action(function (Product $record, array $data): void {
                $admin = Access::require('monetization.manage');
                $record = Product::query()->findOrFail($record->id);
                $quantity = $record->kind === 'subscription' ? 30 : (int) ($data['quantity'] ?? 0);
                $max = $record->kind === 'boost' ? 10_080 : 10_000;
                $sort = (int) ($data['sort'] ?? 0);
                abort_if($quantity < 1 || $quantity > $max || $sort < 0 || $sort > 1000, 422);
                $before = ['quantity' => $record->quantity, 'sort' => $record->sort];
                $record->update(['quantity' => $quantity, 'sort' => $sort]);
                if ($record->wasChanged()) {
                    MonetizationAudit::both('product.update', $record, ['code' => $record->code, 'from' => $before, 'to' => ['quantity' => $quantity, 'sort' => $sort]], $admin->id);
                }
                Notification::make()->title('Product saved.')->success()->send();
            });
    }

    public static function changePrice(): Action
    {
        return static::make('changePrice')
            ->label('Change price')
            ->icon(Heroicon::OutlinedCurrencyDollar)
            ->color('warning')
            ->modalHeading(fn (Product $record): string => 'Change the price of '.$record->code)
            ->modalDescription(fn (Product $record): string => 'Current price: '.($record->currentPrice()?->stars ?? '—').' Stars. '
                .'A new price version is created and used for orders created from now on. Existing subscriptions keep renewing at the price they were bought at, '
                .'and invoices already sent (pending orders) keep their price.')
            ->modalSubmitActionLabel('Set new price')
            ->schema(fn (Product $record): array => [
                TextInput::make('stars')->label('New price (Telegram Stars)')->required()->integer()
                    ->minValue(1)->maxValue(ProductResource::maxStars($record->kind))
                    ->helperText('Whole Stars, 1–'.number_format(ProductResource::maxStars($record->kind)).'.'),
            ])
            ->action(function (Product $record, array $data): void {
                $admin = Access::require('monetization.manage');
                $record = Product::query()->findOrFail($record->id);
                $stars = filter_var($data['stars'] ?? null, FILTER_VALIDATE_INT);
                abort_if($stars === false || $stars < 1 || $stars > ProductResource::maxStars($record->kind), 422);
                $before = $record->currentPrice()?->stars;
                if ($before === $stars) {
                    Notification::make()->title('That is already the current price.')->info()->send();

                    return;
                }
                // Catalog::setPrice writes the financial audit entry.
                $price = app(Catalog::class)->setPrice($record, $stars, $admin->id);
                MonetizationAudit::general('price.set', $record, ['code' => $record->code, 'from' => $before, 'to' => $stars, 'price_id' => $price->id], $admin->id);
                Notification::make()->title('Price of '.$record->code.' set to '.$stars.' Stars.')->success()->send();
            });
    }

    private static function make(string $name): Action
    {
        return Action::make($name)
            ->visible(fn (): bool => Access::can('monetization.manage'))
            ->authorize(fn (): bool => Access::can('monetization.manage'));
    }
}
