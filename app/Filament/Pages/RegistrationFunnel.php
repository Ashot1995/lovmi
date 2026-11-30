<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Members\MemberResource;
use App\Filament\Support\Access;
use App\Filament\Support\RegistrationFunnelStats;
use App\Models\RegistrationJourney;
use App\Services\RegistrationTracker;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Where people stop during registration. Per-step figures come only from tracked journeys (each question
 * is recorded when it is shown). Older registrations have no step history and are counted separately.
 * Aggregates need dashboard.view; the list of registrations (member public ids) also needs users.view.
 */
class RegistrationFunnel extends Page implements HasTable
{
    use InteractsWithTable {
        handleTableFilterUpdates as private filamentHandleTableFilterUpdates;
    }

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedFunnel;

    protected static string|\UnitEnum|null $navigationGroup = 'Records';

    protected static ?string $navigationLabel = 'Registration funnel';

    protected static ?string $slug = 'registration-funnel';

    protected static ?string $title = 'Registration funnel';

    public const STEP_LABELS = [
        'welcome' => 'Welcome message', 'language' => 'Language', 'consent' => 'Terms & 18+ confirmation', 'name' => 'Name',
        'age' => 'Age', 'gender' => 'Gender', 'interest' => 'Who to meet', 'location' => 'Location', 'photos' => 'Photos',
        'bio' => 'About me', 'intention' => 'Looking for', 'contact' => 'Telegram contact', 'preview' => 'Preview & publish',
    ];

    public static function canAccess(): bool
    {
        return Access::can('dashboard.view');
    }

    /** Date, language and country filters: a page form (dashboard.view), applied to the figures and the list. */
    /** @var array<string, mixed>|null untyped on purpose: crafted Livewire state of another type must not cause a 500 */
    public $funnel = ['from' => null, 'until' => null, 'locale' => null, 'country' => null];

    /** Below this many matching registrations, roles without users.view see no filtered figures (no single-person cells). */
    public const MIN_CELL = 5;

    private ?RegistrationFunnelStats $stats = null;

    private ?string $statsKey = null;

    public function mount(): void
    {
        $this->getSchema('filtersForm')?->fill();
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->statePath('funnel')->columns(4)->components([
            DatePicker::make('from')->label('Started from')->live(),
            DatePicker::make('until')->label('Started until')->live(),
            Select::make('locale')->label('Language')->options(fn (): array => RegistrationFunnelStats::localeOptions())->live(),
            Select::make('country')->label('Country')->options(fn (): array => RegistrationFunnelStats::countryOptions())->live()
                ->helperText('Known from the location step on, so earlier steps show only registrations that later reached it.'),
        ]);
    }

    /** Crafted non-string select values would make Filament's filter indicators fail (500): reset them. */
    protected function handleTableFilterUpdates(): void
    {
        foreach (['status', 'step'] as $name) {
            foreach (['tableFilters', 'tableDeferredFilters'] as $property) {
                $value = $this->{$property}[$name]['value'] ?? null;
                if ($value !== null && ! is_string($value)) {
                    $this->{$property}[$name]['value'] = null;
                }
            }
        }
        $this->filamentHandleTableFilterUpdates();
    }

    public function updatedFunnel(): void
    {
        $this->resetPage($this->getTablePaginationPageName());
    }

    /** One stats object (and one summary query) per set of filters and request. */
    private function stats(): RegistrationFunnelStats
    {
        $filters = array_intersect_key(is_array($this->funnel) ? $this->funnel : [], array_flip(['from', 'until', 'locale', 'country']));
        $key = json_encode($filters);
        if ($this->stats === null || $this->statsKey !== $key) {
            $this->stats = new RegistrationFunnelStats($filters);
            $this->statsKey = $key;
        }

        return $this->stats;
    }

    /**
     * Narrow filters could single out one person (e.g. one day and a rare country, where "ended at Age"
     * means an under-18 declaration). Roles that cannot see the member list get no figures for fewer
     * than MIN_CELL matching registrations; the unfiltered totals are always shown.
     */
    private function suppressed(): bool
    {
        if (Access::can('users.view')) {
            return false;
        }
        $filters = array_filter(is_array($this->funnel) ? $this->funnel : [], fn ($v) => is_string($v) && $v !== '');

        // People, not attempts: restarts or cancelled-and-resumed attempts of one person must not pad the count.
        return $filters !== [] && $this->stats()->summary()['started'] < self::MIN_CELL;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Filters')->schema([EmbeddedSchema::make('filtersForm')]),
            Section::make('Too few registrations')->visible(fn (): bool => $this->suppressed())
                ->description('Fewer than '.self::MIN_CELL.' people started registration within these filters. Widen the filters to see the figures.'),
            Section::make('Summary')->visible(fn (): bool => ! $this->suppressed())->columns(4)->schema([
                TextEntry::make('started')->label('Started registration')->state(fn (): int => $this->stats()->summary()['started'])
                    ->helperText(fn (): string => 'Reached the first question (language). Not counted: '.$this->stats()->summary()['welcome_only']
                        .' who only saw the welcome message. Each person counts once, by their latest attempt '
                        .'(restarting, or cancelling and beginning again, starts a new attempt).'),
                TextEntry::make('completed')->label('Completed')->state(fn (): string => ($s = $this->stats()->summary())['completed'].' — '.$s['completion_rate'].'% conversion')
                    ->helperText('Conversion, abandonment and ended rates are of tracked registrations only.'),
                TextEntry::make('ongoing')->label('Ongoing')->state(fn (): int => $this->stats()->summary()['ongoing'])
                    ->helperText(fn (): string => 'Active within the last '.RegistrationFunnelStats::abandonAfterHours().' h (Settings → Registration abandoned after).'),
                TextEntry::make('abandoned')->label('Abandoned')->state(fn (): string => ($s = $this->stats()->summary())['abandoned'].' — '.$s['abandonment_rate'].'% abandonment')
                    ->helperText('No activity for longer than the threshold; may still come back until the unfinished registration is deleted after 30 days.'),
                TextEntry::make('ended')->label('Ended')->state(fn (): string => ($s = $this->stats()->summary())['ended'].' — '.$s['ended_rate'].'%')
                    ->helperText('Cancelled, under 18 or account deleted; or restarted when the new attempt falls outside the filters.'),
                TextEntry::make('history')->label('Before tracking (2026-12-01)')->columnSpan(3)
                    ->state(fn (): string => $this->stats()->summary()['backfilled'].' registrations recovered from existing data')
                    ->helperText('Only what was stored is used: start and completion times, and the current step of unfinished ones. '
                        .'Their earlier steps and the time spent per step were never recorded, so they are not part of the per-step table or the rates. '
                        .'Abandoned registrations older than 30 days had already been deleted and cannot be recovered.'),
            ]),
            Section::make('Steps')->visible(fn (): bool => ! $this->suppressed())->description('Tracked registration attempts only (a restart begins a new attempt at Language). '
                .'"Reached" counts the question being shown, even if never answered. Time at a step runs from showing the question '
                .'until the next step is shown: the first visit to the step only, when the member moved on from it (going back, revisits '
                .'and edits from the preview are left out).')
                ->schema([
                    View::make('filament.registration-funnel')->viewData(fn (): array => [
                        'rows' => $this->stats()->steps(),
                        'labels' => self::STEP_LABELS,
                    ]),
                ]),
            Section::make('Registrations')->schema([EmbeddedTable::make()])
                ->visible(fn (): bool => Access::can('users.view')),
        ]);
    }

    public function table(Table $table): Table
    {
        $hours = RegistrationFunnelStats::abandonAfterHours();

        return $table
            // The list identifies members (public ids): users.view only, also for direct Livewire calls.
            ->query(function (): Builder {
                $query = RegistrationJourney::query()->with('user:id,public_id')
                    ->when(! Access::can('users.view'), fn (Builder $q) => $q->whereRaw('false'));
                RegistrationFunnelStats::whereFilters($query, is_array($this->funnel) ? $this->funnel : [], 'registration_journeys');

                return $query;
            })
            ->defaultSort('last_activity_at', 'desc')
            ->columns([
                TextColumn::make('user.public_id')->label('Member')->placeholder('deleted')->fontFamily('mono')
                    ->url(fn (RegistrationJourney $r): ?string => $r->user && Access::can('users.view')
                        ? MemberResource::getUrl('view', ['record' => $r->user_id]) : null),
                TextColumn::make('status')->badge()->state(fn (RegistrationJourney $r): string => $r->status($hours))
                    ->color(fn (string $state): string => match ($state) {
                        'completed' => 'success', 'abandoned' => 'danger', 'ended' => 'gray', default => 'warning',
                    }),
                TextColumn::make('current_step')->label('Current step')->placeholder('unknown')
                    ->formatStateUsing(fn (?string $state): ?string => $state ? (self::STEP_LABELS[$state] ?? $state) : null),
                TextColumn::make('current_step_presented_at')->label('Step shown')->dateTime('Y-m-d H:i')->placeholder('—'),
                TextColumn::make('last_activity_at')->label('Last activity')->dateTime('Y-m-d H:i')->sortable(),
                TextColumn::make('started_at')->label('Started')->dateTime('Y-m-d H:i')->sortable(),
                TextColumn::make('locale')->label('Language')->placeholder('—'),
                TextColumn::make('country_code')->label('Country')->placeholder('—'),
                TextColumn::make('ended_reason')->label('Ended because')->placeholder('—'),
                TextColumn::make('source')->label('Recorded')->formatStateUsing(fn (string $state): string => $state === 'backfill' ? 'before tracking' : 'tracked'),
            ])
            ->filters([
                SelectFilter::make('status')->options(['incomplete' => 'Incomplete (ongoing or abandoned)'] + RegistrationFunnelStats::STATUSES)
                    ->default('incomplete')
                    // Filament injects the table query only into a parameter named $query.
                    ->query(function (Builder $query, array $data): Builder {
                        $status = $data['value'] ?? null;
                        if ($status === 'incomplete') {
                            return $query->whereNull('completed_at')->whereNull('ended_at');
                        }
                        if (is_string($status) && $status !== '') {
                            RegistrationFunnelStats::whereStatus($query, (string) $status, 'registration_journeys');
                        }

                        return $query;
                    }),
                SelectFilter::make('step')->label('Current step')->attribute('current_step')
                    ->options(array_intersect_key(self::STEP_LABELS, array_flip(RegistrationTracker::steps()))),
            ])
            ->recordUrl(null)
            ->paginated([25, 50]);
    }
}
