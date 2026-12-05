<?php

namespace App\Filament\Pages;

use App\Filament\Support\Access;
use App\Services\AuditLogger;
use App\Services\Reengagement;
use App\Services\Settings as SettingsService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;

/**
 * Automatic re-engagement messages: what was sent and what it led to (dashboard.view), and their switches,
 * thresholds and texts (settings.manage). The figures are daily counters without member identifiers.
 */
class ReengagementPage extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBellAlert;

    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected static ?string $navigationLabel = 'Re-engagement';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 're-engagement';

    protected static ?string $title = 'Re-engagement notifications';

    public const LABELS = [
        Reengagement::INACTIVE_5 => ['First inactivity message', 'Sent after this many days without activity, if there is someone to discover.'],
        Reengagement::LIKE => ['New like received', 'Sent when someone likes the member (at most one per 30 minutes; never says who).'],
        Reengagement::NEW_PROFILES => ['New matching profiles', 'Sent after this many days without activity, only if a matching profile was published since the member\'s last visit.'],
        Reengagement::REGISTRATION => ['Incomplete registration', 'Sent once per registration attempt, this many hours after the member stopped.'],
        Reengagement::INACTIVE_10 => ['Second inactivity message', 'Sent after this many days without activity, if there is someone to discover.'],
    ];

    private const LOCALES = ['en' => 'English', 'ru' => 'Russian', 'hy' => 'Armenian'];

    public const TEXT_MAX = 500;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @var array<string, mixed>|null untyped on purpose: crafted Livewire state must not cause a 500 */
    public $results = ['period' => 30];

    public static function canAccess(): bool
    {
        return Access::canAny('dashboard.view', 'settings.manage');
    }

    public static function canEdit(): bool
    {
        return Access::can('settings.manage');
    }

    public function mount(): void
    {
        $this->getSchema('periodForm')?->fill(['period' => 30]);
        if (! static::canEdit()) {
            return;
        }
        $engage = app(Reengagement::class);
        $engage->forget();
        $state = ['min_interval_days' => app(SettingsService::class)->int('reengagement.min_interval_days')];
        foreach ($engage->campaigns() as $kind => $campaign) {
            $state[$kind] = ['enabled' => $campaign['enabled'], 'threshold' => $campaign['threshold']]
                + array_map(fn () => null, self::LOCALES);
            foreach (array_keys(self::LOCALES) as $locale) {
                $state[$kind][$locale] = $campaign['texts'][$locale] ?? null;
            }
        }
        $this->getSchema('form')?->fill($state);
    }

    /** [min, max] of a threshold. */
    public static function range(string $kind): array
    {
        return Reengagement::KINDS[$kind][0] === 'hours' ? [1, 720] : [1, 90];
    }

    public function form(Schema $schema): Schema
    {
        $sections = [
            Section::make('General')->schema([
                TextInput::make('min_interval_days')->label('Minimum days between two automatic messages to one member')
                    ->helperText('Applies to the inactivity and new-profile messages. Allowed: 1–30.')
                    ->required()->integer()->minValue(1)->maxValue(30),
            ]),
        ];
        foreach (Reengagement::KINDS as $kind => [$unit]) {
            [$label, $help] = self::LABELS[$kind];
            $fields = [Toggle::make("{$kind}.enabled")->label('Enabled')];
            if ($unit !== null) {
                [$min, $max] = self::range($kind);
                $fields[] = TextInput::make("{$kind}.threshold")->label($unit === 'hours' ? 'Hours without activity' : 'Days without activity')
                    ->helperText("Allowed: {$min}–{$max}.")->required()->integer()->minValue($min)->maxValue($max);
            }
            foreach (self::LOCALES as $locale => $language) {
                $fields[] = Textarea::make("{$kind}.{$locale}")->label("Text ({$language})")->rows(2)->maxLength(self::TEXT_MAX)
                    ->placeholder((string) __('bot.reengage.'.$kind, [], $locale))
                    ->helperText('Empty = the default shown here. Plain text; the button is added automatically.');
            }
            $sections[] = Section::make($label)->description($help)->columns(2)->schema($fields)->collapsible();
        }

        return $schema->statePath('data')->components($sections);
    }

    public function periodForm(Schema $schema): Schema
    {
        return $schema->statePath('results')->components([
            Select::make('period')->label('Period')->options([7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days', 365 => 'Last 365 days'])
                ->selectablePlaceholder(false)->live(),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Results')->description('Sent = delivered. Clicked = tapped the message\'s button. Returned = used the bot within '
                .Reengagement::RETURN_WINDOW_DAYS.' days after the message. Registrations = completed within '.Reengagement::RETURN_WINDOW_DAYS
                .' days after an incomplete-registration message. Counted on the day each happened.')
                ->schema([
                    EmbeddedSchema::make('periodForm'),
                    View::make('filament.reengagement-stats')->viewData(fn (): array => ['rows' => $this->stats(), 'labels' => self::LABELS]),
                ]),
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->visible(fn (): bool => static::canEdit())
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')->label('Save re-engagement settings')->submit('save'),
                    ]),
                ]),
        ]);
    }

    /** @return array<string, array{sent: int, clicked: int, returned: int, registered: int}> */
    public function stats(): array
    {
        $period = is_array($this->results) ? (int) ($this->results['period'] ?? 30) : 30;
        $days = in_array($period, [7, 30, 90, 365], true) ? $period : 30;
        $counts = DB::table('metric_counters')->where('day', '>', now()->subDays($days)->toDateString())
            ->where('metric', 'like', 'reengage\_%')->groupBy('metric')->selectRaw('metric, SUM(value) AS total')->pluck('total', 'metric');
        $rows = [];
        foreach (array_keys(Reengagement::KINDS) as $kind) {
            $rows[$kind] = [];
            foreach (['sent', 'clicked', 'returned', 'registered'] as $what) {
                $rows[$kind][$what] = (int) ($counts["reengage_{$what}:{$kind}"] ?? 0);
            }
        }

        return $rows;
    }

    public function save(): void
    {
        $admin = Access::require('settings.manage');
        $state = $this->getSchema('form')?->getState() ?? [];
        $engage = app(Reengagement::class);
        $engage->forget();
        $before = $engage->campaigns();
        $changes = [];

        $settings = app(SettingsService::class);
        $interval = (int) ($state['min_interval_days'] ?? 0);
        abort_if($interval < 1 || $interval > 30, 422);
        if ($interval !== $settings->int('reengagement.min_interval_days')) {
            $changes['min_interval_days'] = ['from' => $settings->int('reengagement.min_interval_days'), 'to' => $interval];
            $settings->set('reengagement.min_interval_days', $interval, $admin->id);
        }

        DB::transaction(function () use ($state, $before, $admin, &$changes) {
            foreach (Reengagement::KINDS as $kind => [$unit]) {
                $input = (array) ($state[$kind] ?? []);
                $threshold = null;
                if ($unit !== null) {
                    [$min, $max] = self::range($kind);
                    $threshold = (int) ($input['threshold'] ?? 0);
                    abort_if($threshold < $min || $threshold > $max, 422);
                }
                $texts = [];
                foreach (array_keys(self::LOCALES) as $locale) {
                    $text = trim((string) ($input[$locale] ?? ''));
                    abort_if(mb_strlen($text) > self::TEXT_MAX, 422);
                    if ($text !== '') {
                        $texts[$locale] = $text;
                    }
                }
                ksort($texts); // compared with the stored texts, whose key order PostgreSQL's jsonb does not keep
                $after = ['enabled' => (bool) ($input['enabled'] ?? false), 'threshold' => $threshold, 'texts' => $texts];
                if ($after !== $before[$kind]) {
                    $changes[$kind] = ['from' => $before[$kind], 'to' => $after];
                    DB::table('reengagement_campaigns')->updateOrInsert(['key' => $kind], [
                        'enabled' => $after['enabled'], 'threshold' => $threshold, 'texts' => json_encode($texts, JSON_UNESCAPED_UNICODE),
                        'updated_by_id' => $admin->id, 'updated_at' => now(), 'created_at' => now(),
                    ]);
                }
            }
        });
        $engage->forget();

        if ($changes === []) {
            Notification::make()->title('Nothing changed.')->info()->send();

            return;
        }
        app(AuditLogger::class)->log('reengagement.update', null, ['changes' => $changes], $admin->id);
        Notification::make()->title('Re-engagement settings saved.')->success()->send();
    }
}
