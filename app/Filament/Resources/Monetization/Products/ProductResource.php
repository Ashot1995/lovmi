<?php

namespace App\Filament\Resources\Monetization\Products;

use App\Filament\Resources\Monetization\Products\Pages\ListProducts;
use App\Filament\Resources\Monetization\Products\Pages\ViewProduct;
use App\Models\AdminUser;
use App\Models\Product;
use App\Models\ProductPrice;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The fixed product catalogue (seeded). Read with monetization.view; activation, quantity/sort and price
 * changes need monetization.manage. Products are never created or deleted here; prices are versioned.
 */
class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static ?string $slug = 'products';

    protected static ?string $navigationLabel = 'Products & pricing';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static string|\UnitEnum|null $navigationGroup = 'Monetization';

    protected static ?int $navigationSort = 2;

    protected static bool $isGloballySearchable = false;

    public const KIND_LABELS = [
        'subscription' => 'Premium subscription',
        'boost' => 'Boost',
        'super_likes' => 'Super Likes',
        'extra_likes' => 'Additional likes',
    ];

    public const QUANTITY_HELP = [
        'subscription' => 'days per period (fixed at 30 by Telegram Stars subscriptions)',
        'boost' => 'boost minutes',
        'super_likes' => 'Super Likes in the pack',
        'extra_likes' => 'likes in the pack',
    ];

    /** Highest price accepted for a kind (Telegram allows at most 10,000 Stars per subscription period). */
    public static function maxStars(string $kind): int
    {
        return $kind === 'subscription' ? 10_000 : 100_000;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->addSelect(['current_stars' => ProductPrice::query()->select('stars')->whereColumn('product_prices.product_id', 'products.id')->orderByDesc('id')->limit(1)])
                ->withCount('prices'))
            ->defaultSort('sort')
            ->columns([
                TextColumn::make('code')->fontFamily('mono'),
                TextColumn::make('kind')->formatStateUsing(fn (string $state): string => self::KIND_LABELS[$state] ?? $state),
                TextColumn::make('quantity')->numeric()
                    ->description(fn (Product $record): string => self::QUANTITY_HELP[$record->kind] ?? ''),
                IconColumn::make('is_active')->label('Active')->boolean(),
                TextColumn::make('current_stars')->label('Current price')->suffix(' ⭐')->placeholder('No price'),
                TextColumn::make('prices_count')->label('Price versions')->numeric(),
                TextColumn::make('sort')->numeric(),
            ])
            ->filters([
                SelectFilter::make('kind')->options(self::KIND_LABELS),
            ])
            ->recordActions(ProductActions::all())
            ->toolbarActions([]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Product')->columns(4)->schema([
                TextEntry::make('code')->fontFamily('mono'),
                TextEntry::make('kind')->formatStateUsing(fn (string $state): string => self::KIND_LABELS[$state] ?? $state),
                TextEntry::make('quantity')->helperText(fn (Product $record): string => self::QUANTITY_HELP[$record->kind] ?? ''),
                IconEntry::make('is_active')->label('Active')->boolean(),
                TextEntry::make('current_price')->label('Current price')->suffix(' ⭐')->placeholder('No price')
                    ->state(fn (Product $record): ?int => $record->currentPrice()?->stars),
                TextEntry::make('sort'),
                TextEntry::make('updated_at')->label('Updated')->dateTime('Y-m-d H:i'),
            ]),
            Section::make('Price history')
                ->description('Newest first. Orders keep the price version they were created with.')
                ->schema([
                    RepeatableEntry::make('price_history')->hiddenLabel()->placeholder('No prices')
                        ->state(function (Product $record) {
                            $prices = $record->prices()->limit(100)->get();
                            $names = AdminUser::query()->whereKey($prices->pluck('created_by_id')->filter()->unique())->pluck('name', 'id');

                            return $prices->map(fn (ProductPrice $price): array => [
                                'id' => $price->id, 'stars' => $price->stars, 'created_at' => $price->created_at,
                                'by' => $names[$price->created_by_id] ?? null,
                            ])->all();
                        })
                        ->table([TableColumn::make('Version'), TableColumn::make('Stars'), TableColumn::make('Set at'), TableColumn::make('By')])
                        ->schema([
                            TextEntry::make('id')->prefix('#'),
                            TextEntry::make('stars')->suffix(' ⭐'),
                            TextEntry::make('created_at')->dateTime('Y-m-d H:i'),
                            TextEntry::make('by')->placeholder('Initial / system'),
                        ]),
                ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProducts::route('/'),
            'view' => ViewProduct::route('/{record}'),
        ];
    }
}
