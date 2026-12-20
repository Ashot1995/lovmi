<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Monetization\FeatureSwitches;
use App\Filament\Support\Access;
use App\Filament\Support\DashboardStats;
use App\Monetization\Features;
use App\Services\AuditLogger;
use App\Services\Settings as SettingsService;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;

/**
 * Edits only the whitelisted integer settings in Settings::EDITABLE. Secrets (bot token, webhook secret)
 * are not part of that whitelist and are never read by this page. The monetisation numbers are edited on
 * the Monetization → Feature switches page (monetization.manage) and are not shown here.
 */
class Settings extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'settings';

    protected static ?string $title = 'Settings';

    private const LABELS = [
        'likes.daily_limit' => ['Daily like limit', 'Unique profile likes one person may send per calendar day.'],
        'discovery.skip_cooldown_days' => ['Skip cooldown (days)', 'Days before a skipped profile may be shown again.'],
        'moderation.auto_hide_reports' => ['Auto-hide after reports', 'Open reports from different people after which a profile is hidden for review.'],
        'registration.abandon_after_hours' => ['Registration abandoned after (hours)', 'An unfinished registration with no activity for this long counts as abandoned in the Registration funnel (at most 720 h: unfinished registrations are deleted after 30 days).'],
    ];

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return Access::can('settings.manage');
    }

    public function mount(): void
    {
        $settings = app(SettingsService::class);
        $state = [];
        foreach (array_keys(static::editable()) as $key) {
            $state[static::field($key)] = $settings->int($key);
        }

        $this->form->fill($state);
    }

    /** @return array<string, array{string, int, int}> The general (non-monetisation) editable settings. */
    public static function editable(): array
    {
        // Re-engagement settings are edited on their own page (Administration → Re-engagement).
        return array_filter(array_diff_key(SettingsService::EDITABLE, FeatureSwitches::SETTINGS), fn (string $key) => ! str_starts_with($key, 'reengagement.'), ARRAY_FILTER_USE_KEY);
    }

    /** Form state keys cannot contain dots. */
    public static function field(string $key): string
    {
        return str_replace('.', '__', $key);
    }

    public function form(Schema $schema): Schema
    {
        $fields = [];
        foreach (static::editable() as $key => [, $min, $max]) {
            [$label, $help] = self::LABELS[$key] ?? [Str::headline($key), null];
            $fields[] = TextInput::make(static::field($key))->label($label)->helperText($help ? "{$help} Allowed: {$min}–{$max}." : "Allowed: {$min}–{$max}.")
                ->required()->integer()->minValue($min)->maxValue($max);
        }

        return $schema->statePath('data')->components([
            Section::make('Limits')->columns(2)->schema($fields),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Current values')->columns(2)->schema([
                TextEntry::make('current_like_limit')->label('Daily like limit in force')
                    ->state(fn (): int => app(SettingsService::class)->dailyLikeLimit()),
                TextEntry::make('monetisation')->label('Monetisation switches')->badge()
                    ->state(fn (): array => collect(['payments' => 'Payments', 'emergency_stop' => 'Emergency stop', 'premium' => 'Premium'])
                        ->map(fn (string $label, string $key): string => $label.': '.(app(Features::class)->isOn($key) ? 'on' : 'off'))->values()->all())
                    ->color(fn (string $state): string => str_ends_with($state, ': off') ? 'gray' : 'danger')
                    ->helperText(fn (): string => app(Features::class)->paymentsOpen()
                        ? 'Payments are enabled: members can buy. Switches are managed under Monetization → Feature switches.'
                        : 'All monetisation features are off for purchase (payments are disabled or stopped). Switches are managed under Monetization → Feature switches.'),
            ]),
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')->label('Save settings')->submit('save'),
                    ]),
                ]),
        ]);
    }

    public function save(): void
    {
        $admin = Access::require('settings.manage');
        $state = $this->form->getState();
        $settings = app(SettingsService::class);
        $changes = [];

        foreach (static::editable() as $key => [, $min, $max]) {
            $value = (int) $state[static::field($key)];
            abort_if($value < $min || $value > $max, 422);
            $before = $settings->int($key);
            if ($value !== $before) {
                $settings->set($key, $value, $admin->id);
                $changes[$key] = ['from' => $before, 'to' => $value];
            }
        }

        if ($changes === []) {
            Notification::make()->title('Nothing changed.')->info()->send();

            return;
        }

        app(AuditLogger::class)->log('settings.update', null, ['changes' => $changes], $admin->id);
        cache()->forget(DashboardStats::CACHE_KEY);
        Notification::make()->title('Settings saved.')->success()->send();
    }
}
