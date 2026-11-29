<?php

namespace App\Filament\Resources\Members;

use App\Enums\ModerationActionType;
use App\Enums\UserStatus;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Filament\Resources\Reports\ReportResource;
use App\Filament\Support\Access;
use App\Filament\Support\Labels;
use App\Models\Report;
use App\Models\Subscription;
use App\Models\User;
use App\Monetization\Balances;
use App\Monetization\Membership;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Members are read-only here: no create, no edit, no delete (UserPolicy denies them).
 * Every change goes through a moderation action on the view page.
 */
class MemberResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $slug = 'members';

    protected static ?string $modelLabel = 'member';

    protected static ?string $pluralModelLabel = 'members';

    protected static ?string $navigationLabel = 'Members';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|\UnitEnum|null $navigationGroup = 'Moderation';

    protected static ?int $navigationSort = 1;

    protected static bool $isGloballySearchable = false;

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['profile.city'])
                ->withCount(['reportsAgainst as open_reports_count' => fn (Builder $reports) => $reports->whereIn('status', ['pending', 'in_review'])]))
            ->defaultSort('created_at', 'desc')
            ->searchPlaceholder('Public ID, @username, name or Telegram ID')
            ->columns([
                TextColumn::make('profile.display_name')->label('Name')->placeholder('—'),
                // One search box: public id, username and display name by substring, Telegram id by exact match.
                TextColumn::make('public_id')->label('Public ID')->fontFamily('mono')
                    ->searchable(query: fn (Builder $query, string $search): Builder => static::applySearch($query, $search)),
                TextColumn::make('age')->state(fn (User $record): ?int => $record->profile?->age())->placeholder('—'),
                TextColumn::make('city')->state(fn (User $record): ?string => $record->profile?->cityLabel('en'))->placeholder('—'),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (UserStatus $state): string => Labels::of($state))
                    ->color(fn (UserStatus $state): string => Labels::color($state)),
                TextColumn::make('profile.moderation_status')->label('Moderation')->badge()->placeholder('—')
                    ->formatStateUsing(fn ($state): ?string => Labels::of($state))
                    ->color(fn ($state): string => Labels::color($state)),
                TextColumn::make('warnings_count')->label('Warnings')->numeric()->sortable(),
                TextColumn::make('open_reports_count')->label('Open reports')->numeric()->sortable()
                    ->color(fn (int $state): string => $state > 0 ? 'danger' : 'gray'),
                TextColumn::make('last_active_at')->label('Last active')->since()->sortable()->placeholder('—'),
                TextColumn::make('created_at')->label('Created')->dateTime('Y-m-d H:i')->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->options(Labels::options(UserStatus::class)),
                Filter::make('created_at')
                    ->schema([
                        DatePicker::make('created_from')->label('Registered from'),
                        DatePicker::make('created_until')->label('Registered until'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['created_from'] ?? null, fn (Builder $q, string $date) => $q->whereDate('created_at', '>=', $date))
                        ->when($data['created_until'] ?? null, fn (Builder $q, string $date) => $q->whereDate('created_at', '<=', $date))),
            ])
            ->recordActions([])
            ->toolbarActions([]);
    }

    public static function applySearch(Builder $query, string $search): Builder
    {
        $search = trim($search);
        $like = '%'.addcslashes(ltrim($search, '@'), '%_\\').'%';

        return $query->where(function (Builder $query) use ($search, $like): void {
            $query->where('public_id', 'ilike', $like)
                ->orWhere('telegram_username', 'ilike', $like)
                ->orWhereHas('profile', fn (Builder $profile) => $profile->where('display_name', 'ilike', $like));

            if (ctype_digit($search) && strlen($search) <= 18) {
                $query->orWhere('telegram_id', (int) $search);
            }
        });
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Account')->columns(3)->schema([
                TextEntry::make('public_id')->label('Public ID')->fontFamily('mono'),
                TextEntry::make('status')->badge()
                    ->formatStateUsing(fn (UserStatus $state): string => Labels::of($state))
                    ->color(fn (UserStatus $state): string => Labels::color($state)),
                TextEntry::make('suspended_until')->label('Suspended until')->dateTime('Y-m-d H:i T')->placeholder('—'),
                // Telegram identifiers are shown only here, only with users.view. The identity hash is never shown.
                TextEntry::make('telegram_id')->label('Telegram ID')->fontFamily('mono')->placeholder('Removed')
                    ->visible(fn (): bool => Access::can('users.view')),
                TextEntry::make('telegram_username')->label('Telegram username')->placeholder('—')
                    ->formatStateUsing(fn (string $state): string => '@'.$state)
                    ->visible(fn (): bool => Access::can('users.view')),
                TextEntry::make('locale')->label('Language')->placeholder('—'),
                TextEntry::make('warnings_count')->label('Warnings'),
                TextEntry::make('last_active_at')->label('Last active')->since()->placeholder('—'),
                TextEntry::make('registered_at')->label('Registration completed')->dateTime('Y-m-d H:i')->placeholder('Not completed'),
                TextEntry::make('created_at')->label('Created')->dateTime('Y-m-d H:i'),
                TextEntry::make('bot_blocked_at')->label('Blocked the bot')->dateTime('Y-m-d H:i')->placeholder('No'),
            ]),
            Section::make('Profile')->columns(3)->schema([
                TextEntry::make('profile.display_name')->label('Name')->placeholder('—'),
                TextEntry::make('age')->state(fn (User $record): ?int => $record->profile?->age())->placeholder('—'),
                TextEntry::make('profile.gender')->label('Gender')->formatStateUsing(fn ($state): ?string => Labels::of($state))->placeholder('—'),
                TextEntry::make('city')->state(fn (User $record): ?string => $record->profile?->cityLabel('en'))->placeholder('—'),
                TextEntry::make('profile.country_code')->label('Country')->placeholder('—'),
                TextEntry::make('profile.moderation_status')->label('Moderation')->badge()->placeholder('—')
                    ->formatStateUsing(fn ($state): ?string => Labels::of($state))
                    ->color(fn ($state): string => Labels::color($state)),
                TextEntry::make('profile.is_complete')->label('Complete')->formatStateUsing(fn ($state): string => $state ? 'Yes' : 'No')->placeholder('No'),
                TextEntry::make('profile.published_at')->label('Published')->dateTime('Y-m-d H:i')->placeholder('—'),
                TextEntry::make('profile.moderation_note')->label('Moderation note')->placeholder('—'),
                TextEntry::make('profile.bio')->label('Bio')->placeholder('—')->columnSpanFull(),
                ViewEntry::make('photos')->label('Photos')->view('filament.photos')->columnSpanFull()
                    ->state(fn (User $record) => $record->profile?->photos ?? collect()),
            ]),
            Section::make('Preferences')->columns(4)->schema([
                TextEntry::make('preferences.interested_in')->label('Interested in')->formatStateUsing(fn ($state): ?string => Labels::of($state))->placeholder('—'),
                TextEntry::make('age_range')->label('Age range')->placeholder('—')
                    ->state(fn (User $record): ?string => $record->preferences ? $record->preferences->min_age.'–'.$record->preferences->max_age : null),
                TextEntry::make('preferences.max_distance_km')->label('Max distance')->suffix(' km')->placeholder('Whole country'),
                TextEntry::make('preferences.show_distance')->label('Shows distance')->formatStateUsing(fn ($state): string => $state ? 'Yes' : 'No')->placeholder('—'),
            ]),
            Section::make('Premium')
                ->visible(fn (): bool => Access::can('users.view'))
                ->columns(4)
                ->schema([
                    TextEntry::make('premium_status')->label('Premium')->badge()
                        ->state(fn (User $record): string => ($current = static::premium($record)) === null ? 'No'
                            : ($current->source === 'complimentary' ? 'Yes (complimentary)' : ($current->status === 'cancelled' ? 'Yes (renewal cancelled)' : 'Yes (Stars)')))
                        ->color(fn (string $state): string => $state === 'No' ? 'gray' : 'success'),
                    TextEntry::make('premium_until')->label('Current period ends')->placeholder('—')
                        ->state(fn (User $record): ?string => ($end = static::premium($record)?->current_period_end) === null
                            ? null : $end->copy()->utc()->format('Y-m-d H:i').' UTC'),
                    TextEntry::make('balance_extra_likes')->label('Additional likes')
                        ->state(fn (User $record): int => app(Balances::class)->get($record->identity_hash, 'extra_likes')),
                    TextEntry::make('balance_super_likes')->label('Super Likes')
                        ->state(fn (User $record): int => app(Balances::class)->get($record->identity_hash, 'super_likes')),
                    TextEntry::make('balance_boost_credits')->label('Boost credits')
                        ->state(fn (User $record): int => app(Balances::class)->get($record->identity_hash, 'boost_credits')),
                ]),
            Section::make('Reports against this member')
                ->visible(fn (): bool => Access::can('reports.view'))
                ->schema([
                    RepeatableEntry::make('reports')->hiddenLabel()->placeholder('No reports')
                        ->state(fn (User $record) => $record->reportsAgainst()->with('reporter:id,public_id')->latest()->limit(50)->get())
                        ->table([TableColumn::make('Created'), TableColumn::make('Category'), TableColumn::make('Status'), TableColumn::make('Reporter'), TableColumn::make('Description')])
                        ->schema([
                            TextEntry::make('created_at')->dateTime('Y-m-d H:i'),
                            TextEntry::make('category')->formatStateUsing(fn ($state): ?string => Labels::of($state)),
                            TextEntry::make('status')->badge()->formatStateUsing(fn ($state): ?string => Labels::of($state))->color(fn ($state): string => Labels::color($state)),
                            TextEntry::make('reporter.public_id')->placeholder('—')->fontFamily('mono'),
                            TextEntry::make('description')->placeholder('—')->limit(200)
                                ->url(fn (Report $record): string => ReportResource::getUrl('view', ['record' => $record])),
                        ]),
                ]),
            Section::make('Moderation history')
                ->visible(fn (): bool => Access::canAny('moderation.history', 'users.note'))
                ->schema([
                    static::actionsEntry('history', 'No moderation actions', false),
                ]),
            Section::make('Notes')
                ->visible(fn (): bool => Access::canAny('moderation.history', 'users.note'))
                ->schema([
                    static::actionsEntry('notes', 'No notes', true),
                ]),
        ]);
    }

    private static function actionsEntry(string $name, string $placeholder, bool $notes): RepeatableEntry
    {
        return RepeatableEntry::make($name)->hiddenLabel()->placeholder($placeholder)
            ->state(fn (User $record) => $record->moderationActions()->with('admin:id,name')
                ->where('action', $notes ? '=' : '<>', ModerationActionType::Note->value)
                ->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get())
            ->table([TableColumn::make('When'), TableColumn::make($notes ? 'Type' : 'Action'), TableColumn::make('By'), TableColumn::make($notes ? 'Note' : 'Reason'), TableColumn::make('Expires')])
            ->schema([
                TextEntry::make('created_at')->dateTime('Y-m-d H:i'),
                TextEntry::make('action')->badge()
                    ->formatStateUsing(fn (ModerationActionType $state): string => Labels::of($state))
                    ->color(fn (ModerationActionType $state): string => Labels::color($state)),
                TextEntry::make('admin.name')->placeholder('System'),
                TextEntry::make('reason')->placeholder('—'),
                TextEntry::make('expires_at')->dateTime('Y-m-d H:i')->placeholder('—'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMembers::route('/'),
            'view' => ViewMember::route('/{record}'),
        ];
    }

    /** The member's current Premium, computed once per record instance (per render). */
    private static function premium(User $record): ?Subscription
    {
        static $cache = null;
        $cache ??= new \WeakMap;

        return $cache->offsetExists($record) ? $cache[$record] : ($cache[$record] = app(Membership::class)->current($record));
    }
}
