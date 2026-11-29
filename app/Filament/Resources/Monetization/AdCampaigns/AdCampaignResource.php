<?php

namespace App\Filament\Resources\Monetization\AdCampaigns;

use App\Filament\Resources\Monetization\AdCampaigns\Pages\CreateAdCampaign;
use App\Filament\Resources\Monetization\AdCampaigns\Pages\EditAdCampaign;
use App\Filament\Resources\Monetization\AdCampaigns\Pages\ListAdCampaigns;
use App\Filament\Resources\Monetization\AdCampaigns\Pages\ViewAdCampaign;
use App\Filament\Support\MonetizationStats;
use App\Models\AdCampaign;
use App\Models\AdminUser;
use App\Models\City;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Lovmi's own sponsored placements. ads.manage creates, edits, submits, pauses and ends; ads.review approves
 * or rejects. Only aggregate impression and click counts are shown: never which members saw or clicked.
 * Campaigns are never deleted.
 */
class AdCampaignResource extends Resource
{
    protected static ?string $model = AdCampaign::class;

    protected static ?string $slug = 'ad-campaigns';

    protected static ?string $modelLabel = 'ad campaign';

    protected static ?string $pluralModelLabel = 'ad campaigns';

    protected static ?string $navigationLabel = 'Advertising';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static string|\UnitEnum|null $navigationGroup = 'Monetization';

    protected static ?int $navigationSort = 7;

    protected static bool $isGloballySearchable = false;

    public const STATUSES = [
        'draft' => 'Draft', 'pending' => 'Waiting for review', 'approved' => 'Approved (live)',
        'rejected' => 'Rejected', 'paused' => 'Paused', 'ended' => 'Ended',
    ];

    /** Fields an administrator may set; everything else (status, counters, review) is set by the workflow only. */
    public const FIELDS = [
        'name', 'advertiser', 'kind', 'text', 'image_path', 'button_label', 'url', 'starts_at', 'ends_at',
        'country_code', 'city_id', 'max_impressions', 'max_per_user_per_day',
    ];

    /** Changing any of these on an approved or paused campaign sends it back to review. */
    public const CONTENT_FIELDS = [
        'advertiser', 'kind', 'text', 'image_path', 'button_label', 'url', 'starts_at', 'ends_at',
        'country_code', 'city_id', 'max_impressions', 'max_per_user_per_day',
    ];

    public const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public static function statusColor(?string $status): string
    {
        return match ($status) {
            'approved' => 'success',
            'pending' => 'warning',
            'rejected' => 'danger',
            'paused' => 'info',
            default => 'gray',
        };
    }

    /** @return array<string, string> */
    public static function countryOptions(): array
    {
        return collect((array) config('lovmi.countries'))->mapWithKeys(fn (string $code): array => [$code => $code])->all();
    }

    /** @return array<int, string> */
    public static function cityOptions(?string $country): array
    {
        return City::query()->when($country, fn (Builder $query, string $code) => $query->where('country_code', $code))
            ->whereIn('country_code', (array) config('lovmi.countries'))
            ->orderBy('country_code')->orderBy('name_en')->get(['id', 'name_en', 'country_code'])
            ->mapWithKeys(fn (City $city): array => [$city->id => $city->name_en.' ('.$city->country_code.')'])->all();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Campaign')->columns(2)->schema([
                TextInput::make('name')->label('Internal name')->required()->maxLength(120),
                TextInput::make('advertiser')->maxLength(120),
            ]),
            Section::make('Content')
                ->description('Editing the content, targeting or limits of an approved or paused campaign sends it back to review.')
                ->columns(2)->schema([
                    Select::make('kind')->options(['text' => 'Text', 'image' => 'Image with caption'])->default('text')
                        ->required()->native(false)->selectablePlaceholder(false)->live()->in(['text', 'image']),
                    TextInput::make('button_label')->label('Button label')->maxLength(40)->requiredWith('url'),
                    Textarea::make('text')->required()->maxLength(900)->rows(5)->columnSpanFull()
                        ->helperText('Shown in the bot. At most 900 characters (a photo caption must stay under Telegram\'s limit).'),
                    FileUpload::make('image_path')->label('Image')
                        ->disk('local')->directory('ads')->visibility('private')
                        ->image()->acceptedFileTypes(self::IMAGE_TYPES)->maxSize(2048)
                        ->helperText('JPEG, PNG or WebP, at most 2 MB.')
                        ->visible(fn (Get $get): bool => $get('kind') === 'image')
                        ->required(fn (Get $get): bool => $get('kind') === 'image')
                        ->columnSpanFull(),
                    TextInput::make('url')->label('Button link')->maxLength(500)->url()
                        ->rules(['url:https', 'starts_with:https://'])
                        ->requiredWith('button_label')
                        ->placeholder('https://')
                        ->helperText('https:// links only.')
                        ->columnSpanFull(),
                ]),
            Section::make('Schedule, targeting and limits')->columns(2)->schema([
                DateTimePicker::make('starts_at')->label('Starts (UTC)')->seconds(false),
                DateTimePicker::make('ends_at')->label('Ends (UTC)')->seconds(false)
                    ->after(fn (Get $get): ?string => filled($get('starts_at')) ? 'starts_at' : null),
                Select::make('country_code')->label('Country')->options(fn (): array => static::countryOptions())
                    ->placeholder('Any country')->native(false)->live(),
                Select::make('city_id')->label('City')->placeholder('Any city')->native(false)->searchable()
                    ->options(fn (Get $get): array => static::cityOptions($get('country_code'))),
                TextInput::make('max_impressions')->label('Maximum impressions')->integer()->minValue(1)->maxValue(100_000_000)
                    ->helperText('Leave empty for no limit.'),
                TextInput::make('max_per_user_per_day')->label('Maximum per member per day')->required()->integer()
                    ->minValue(1)->maxValue(20)->default(1),
            ]),
        ]);
    }

    public static function ctr(AdCampaign $record): string
    {
        return number_format(MonetizationStats::rate((int) $record->clicks_count, (int) $record->impressions_count, 2), 2).'%';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('city'))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('created_at')->orderByDesc('id'))
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('advertiser')->placeholder('—'),
                TextColumn::make('status')->badge()->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => static::statusColor($state)),
                TextColumn::make('kind'),
                TextColumn::make('targeting')->placeholder('Everywhere')
                    ->state(fn (AdCampaign $record): ?string => collect([$record->country_code, $record->city?->name_en])->filter()->implode(' · ') ?: null),
                TextColumn::make('starts_at')->label('Starts')->dateTime('Y-m-d H:i')->placeholder('Immediately'),
                TextColumn::make('ends_at')->label('Ends')->dateTime('Y-m-d H:i')->placeholder('Open-ended'),
                TextColumn::make('impressions_count')->label('Impressions')->numeric(),
                TextColumn::make('clicks_count')->label('Clicks')->numeric(),
                TextColumn::make('ctr')->label('CTR')->state(fn (AdCampaign $record): string => static::ctr($record)),
            ])
            ->filters([
                SelectFilter::make('status')->options(self::STATUSES),
            ])
            ->recordActions([])
            ->toolbarActions([]);
    }

    public static function infolist(Schema $schema): Schema
    {
        $admin = fn (?int $id): ?string => $id ? AdminUser::query()->whereKey($id)->value('name') : null;

        return $schema->columns(1)->components([
            Section::make('Campaign')->columns(4)->schema([
                TextEntry::make('name'),
                TextEntry::make('advertiser')->placeholder('—'),
                TextEntry::make('status')->badge()->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => static::statusColor($state)),
                TextEntry::make('created_by')->label('Created by')->placeholder('—')->state(fn (AdCampaign $record): ?string => $admin($record->created_by_id)),
                TextEntry::make('reviewed_by')->label('Reviewed by')->placeholder('—')->state(fn (AdCampaign $record): ?string => $admin($record->reviewed_by_id)),
                TextEntry::make('reviewed_at')->label('Reviewed at')->dateTime('Y-m-d H:i')->placeholder('—'),
                TextEntry::make('review_note')->label('Review note')->placeholder('—')->columnSpan(2),
            ]),
            Section::make('Performance')->description('Aggregate counts only.')->columns(3)->schema([
                TextEntry::make('impressions_count')->label('Impressions')->numeric(),
                TextEntry::make('clicks_count')->label('Clicks')->numeric(),
                TextEntry::make('ctr')->label('Click-through rate')->state(fn (AdCampaign $record): string => static::ctr($record)),
            ]),
            Section::make('Content')->columns(3)->schema([
                TextEntry::make('kind'),
                TextEntry::make('button_label')->label('Button label')->placeholder('—'),
                TextEntry::make('url')->label('Button link')->placeholder('—'),
                TextEntry::make('text')->columnSpanFull(),
                ImageEntry::make('image_path')->label('Image')->disk('local')->visibility('private')->imageHeight(200)
                    ->visible(fn (AdCampaign $record): bool => $record->kind === 'image' && filled($record->image_path))->columnSpanFull(),
            ]),
            Section::make('Schedule, targeting and limits')->columns(3)->schema([
                TextEntry::make('starts_at')->label('Starts')->dateTime('Y-m-d H:i T')->placeholder('Immediately'),
                TextEntry::make('ends_at')->label('Ends')->dateTime('Y-m-d H:i T')->placeholder('Open-ended'),
                TextEntry::make('country_code')->label('Country')->placeholder('Any country'),
                TextEntry::make('city.name_en')->label('City')->placeholder('Any city'),
                TextEntry::make('max_impressions')->label('Maximum impressions')->placeholder('No limit'),
                TextEntry::make('max_per_user_per_day')->label('Maximum per member per day'),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAdCampaigns::route('/'),
            'create' => CreateAdCampaign::route('/create'),
            'view' => ViewAdCampaign::route('/{record}'),
            'edit' => EditAdCampaign::route('/{record}/edit'),
        ];
    }
}
