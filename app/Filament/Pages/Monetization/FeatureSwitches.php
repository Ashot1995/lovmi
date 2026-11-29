<?php

namespace App\Filament\Pages\Monetization;

use App\Filament\Support\Access;
use App\Filament\Support\MonetizationStats;
use App\Monetization\Features;
use App\Monetization\FinancialAudit;
use App\Services\AuditLogger;
use App\Services\Settings as SettingsService;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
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
use InvalidArgumentException;

/**
 * Runtime feature switches (Features::CATALOG) and the monetisation numbers from Settings::EDITABLE.
 * monetization.manage only. The two payment master switches are separate, confirmed header actions.
 */
class FeatureSwitches extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|\UnitEnum|null $navigationGroup = 'Monetization';

    protected static ?string $navigationLabel = 'Feature switches';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'feature-switches';

    protected static ?string $title = 'Feature switches & allowances';

    /** Switches with their own confirmed actions; never part of the bulk form. */
    public const MASTER = ['payments', 'emergency_stop'];

    public const MODE_LABELS = [
        'disabled' => 'Disabled (nobody)',
        'everyone' => 'Everyone, free',
        'premium' => 'Premium members only',
        'purchase' => 'Individual purchase',
        'premium_purchase' => 'Included with Premium, purchasable by others',
        'enabled' => 'Enabled',
    ];

    /** The monetisation keys of Settings::EDITABLE edited here: [label, help]. */
    public const SETTINGS = [
        'premium.daily_super_likes' => ['Premium: Super Likes per day', 'Free Super Likes included with Premium each day.'],
        'premium.monthly_boost_credits' => ['Premium: Boost credits per paid period', 'Granted once per paid subscription period.'],
        'premium.daily_like_safety_cap' => ['Premium: daily like safety cap', 'Anti-spam ceiling on Premium\'s unlimited likes. The free limit (max 20) is separate and unaffected.'],
        'boost.credit_minutes' => ['Boost credit length (minutes)', 'How long a boost started from a credit lasts.'],
        'undo.daily_limit' => ['Undo skip: uses per day', null],
        'undo.window_minutes' => ['Undo skip: window (minutes)', 'How long after a skip it can still be undone.'],
        'priority.premium_weight' => ['Ranking weight: Premium', null],
        'priority.boost_weight' => ['Ranking weight: active Boost', null],
        'ads.interval' => ['Sponsored placement every N profiles', 'Never shown to Premium members.'],
        'orders.ttl_minutes' => ['Unpaid order lifetime (minutes)', 'An invoice not paid within this time expires.'],
    ];

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return Access::can('monetization.manage');
    }

    /** @var array<string, mixed> Values as loaded: only fields this administrator changed are saved. */
    public array $loaded = [];

    public function mount(): void
    {
        $features = app(Features::class);
        $settings = app(SettingsService::class);
        $state = [];
        foreach (array_keys(Features::CATALOG) as $key) {
            if (! in_array($key, self::MASTER, true)) {
                $state[$key] = $features->mode($key);
            }
        }
        foreach (array_keys(self::SETTINGS) as $key) {
            $state[static::field($key)] = $settings->int($key);
        }

        $this->loaded = $state;
        $this->form->fill($state);
    }

    /** Form state keys cannot contain dots. */
    public static function field(string $key): string
    {
        return 'setting__'.str_replace('.', '__', $key);
    }

    /** @return array<string, string> */
    public static function modeOptions(string $key): array
    {
        return collect(Features::CATALOG[$key][0])->mapWithKeys(fn (string $mode): array => [$mode => self::MODE_LABELS[$mode] ?? $mode])->all();
    }

    public function form(Schema $schema): Schema
    {
        $switches = [];
        foreach (Features::CATALOG as $key => [$modes, $label]) {
            if (in_array($key, self::MASTER, true)) {
                continue;
            }
            $switches[] = Select::make($key)->label($label)->options(static::modeOptions($key))
                ->required()->native(false)->selectablePlaceholder(false)->in($modes);
        }

        $numbers = [];
        foreach (self::SETTINGS as $key => [$label, $help]) {
            [, $min, $max] = SettingsService::EDITABLE[$key];
            $numbers[] = TextInput::make(static::field($key))->label($label)
                ->helperText(($help ? $help.' ' : '')."Allowed: {$min}–{$max}.")
                ->required()->integer()->minValue($min)->maxValue($max);
        }

        return $schema->statePath('data')->components([
            Section::make('Features')->description('Who can use each feature. "Individual purchase" only sells while payments are enabled and the emergency stop is off.')
                ->columns(2)->schema($switches),
            Section::make('Allowances & tuning')->columns(2)->schema($numbers),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Payments — master switches')
                ->description('Changed only with the buttons at the top of this page, each with its own confirmation.')
                ->columns(2)
                ->schema([
                    TextEntry::make('payments_state')->label('New purchases (payments switch)')->badge()
                        ->state(fn (): string => app(Features::class)->mode('payments') === 'enabled' ? 'Enabled' : 'Disabled')
                        ->color(fn (string $state): string => $state === 'Enabled' ? 'success' : 'gray'),
                    TextEntry::make('emergency_state')->label('Emergency stop')->badge()
                        ->state(fn (): string => app(Features::class)->mode('emergency_stop') === 'enabled' ? 'ACTIVE — all checkouts refused' : 'Off')
                        ->color(fn (string $state): string => $state === 'Off' ? 'gray' : 'danger'),
                ]),
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                // Pressing Enter must not skip the confirmation: the form submit only points to the button.
                ->livewireSubmitHandler('submitViaButton')
                ->footer([
                    Actions::make([
                        Action::make('saveSwitches')->label('Save switches and allowances')
                            ->requiresConfirmation()
                            ->modalHeading('Save monetisation configuration?')
                            ->modalDescription('Changes take effect for members immediately (within about 30 seconds). Every change is recorded in the audit logs.')
                            ->action(fn () => $this->save()),
                    ]),
                ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->masterAction(
                'togglePayments', 'payments',
                on: ['Enable payments', 'Members will be able to start new purchases (Premium, Boost, Super Likes, additional likes) for every product that is active and whose feature allows purchase. Real Telegram Stars will be charged.'],
                off: ['Disable payments', 'No new purchase can be started. Invoices already sent can still be paid until they expire unless the emergency stop is also activated. Existing Premium and balances are not affected.'],
            ),
            $this->masterAction(
                'toggleEmergencyStop', 'emergency_stop',
                on: ['Activate emergency stop', 'Every payment checkout is refused immediately, including invoices that were already sent. Use this when something is wrong with payments. Existing Premium and balances are not affected.'],
                off: ['Release emergency stop', 'Checkouts of open invoices are accepted again. New purchases are possible only if the payments switch is also enabled.'],
            ),
        ];
    }

    /** @param  array{string, string}  $on  @param  array{string, string}  $off */
    private function masterAction(string $name, string $key, array $on, array $off): Action
    {
        $isOn = fn (): bool => app(Features::class)->mode($key) === 'enabled';

        return Action::make($name)
            ->label(fn (): string => $isOn() ? $off[0] : $on[0])
            ->color(fn (): string => $key === 'emergency_stop' ? ($isOn() ? 'gray' : 'danger') : ($isOn() ? 'gray' : 'success'))
            ->icon($key === 'emergency_stop' ? Heroicon::OutlinedHandRaised : Heroicon::OutlinedCreditCard)
            ->visible(fn (): bool => Access::can('monetization.manage'))
            ->authorize(fn (): bool => Access::can('monetization.manage'))
            ->requiresConfirmation()
            ->modalHeading(fn (): string => ($isOn() ? $off[0] : $on[0]).'?')
            ->modalDescription(fn (): string => $isOn() ? $off[1] : $on[1])
            ->modalSubmitActionLabel(fn (): string => $isOn() ? $off[0] : $on[0])
            // The target is fixed when the confirmation opens: confirming applies exactly what was shown,
            // never the negation of a state another administrator changed in the meantime.
            ->schema([Hidden::make('target')])
            ->fillForm(fn (): array => ['target' => $isOn() ? 'disabled' : 'enabled'])
            ->action(function (array $data) use ($key): void {
                $admin = Access::require('monetization.manage');
                $target = (string) ($data['target'] ?? '');
                abort_unless(in_array($target, ['enabled', 'disabled'], true), 422);
                // Telegram requires working payment support: /paysupport must name a contact before sales open.
                if ($key === 'payments' && $target === 'enabled' && blank(config('lovmi.monetization.support_contact'))) {
                    Notification::make()->title('Set LOVMI_PAYMENT_SUPPORT_CONTACT in the server .env first (shown by /paysupport). Payments stay disabled.')
                        ->danger()->persistent()->send();

                    return;
                }
                if (app(Features::class)->mode($key) === $target) {
                    Notification::make()->title('Another administrator changed this switch in the meantime. Nothing was changed.')->warning()->send();

                    return;
                }
                // Features::set writes both audit trails.
                app(Features::class)->set($key, $target, $admin->id);
                Notification::make()->title(Features::CATALOG[$key][1].': '.app(Features::class)->mode($key))->success()->send();
            });
    }

    public function submitViaButton(): void
    {
        Notification::make()->title('Use the “Save switches and allowances” button to save (it asks for confirmation).')->info()->send();
    }

    public function save(): void
    {
        $admin = Access::require('monetization.manage');
        $state = $this->form->getState();
        $features = app(Features::class);
        $settings = app(SettingsService::class);
        $featureChanges = $settingChanges = $conflicts = [];

        foreach (array_keys(Features::CATALOG) as $key) {
            if (in_array($key, self::MASTER, true) || ! array_key_exists($key, $state)) {
                continue;
            }
            $mode = (string) $state[$key];
            abort_unless(in_array($mode, Features::CATALOG[$key][0], true), 422);
            $loaded = (string) ($this->loaded[$key] ?? $features->mode($key));
            if ($mode === $loaded) {
                continue; // Not changed here: never overwrite what another administrator set meanwhile.
            }
            if ($features->mode($key) !== $loaded) {
                $conflicts[] = $key;
            } elseif ($mode !== $features->mode($key)) {
                $featureChanges[$key] = $mode;
            }
        }

        foreach (array_keys(self::SETTINGS) as $key) {
            [, $min, $max] = SettingsService::EDITABLE[$key];
            $value = (int) $state[static::field($key)];
            abort_if($value < $min || $value > $max, 422);
            $before = $settings->int($key);
            $loaded = (int) ($this->loaded[static::field($key)] ?? $before);
            if ($value === $loaded) {
                continue;
            }
            if ($before !== $loaded) {
                $conflicts[] = $key;
            } elseif ($value !== $before) {
                $settingChanges[$key] = ['from' => $before, 'to' => $value];
            }
        }

        if ($conflicts !== []) {
            Notification::make()->title('Another administrator changed '.implode(', ', $conflicts).' in the meantime. Nothing was saved; reload the page.')
                ->warning()->persistent()->send();

            return;
        }

        if ($featureChanges === [] && $settingChanges === []) {
            Notification::make()->title('Nothing changed.')->info()->send();

            return;
        }

        foreach ($featureChanges as $key => $mode) {
            try {
                // Validates the mode and writes both audit trails.
                $features->set($key, $mode, $admin->id);
            } catch (InvalidArgumentException) {
                abort(422);
            }
        }

        foreach ($settingChanges as $key => $change) {
            $settings->set($key, $change['to'], $admin->id);
        }
        if ($settingChanges !== []) {
            app(AuditLogger::class)->log('settings.update', null, ['changes' => $settingChanges], $admin->id);
            app(FinancialAudit::class)->log('settings.update', null, ['changes' => $settingChanges], $admin->id);
        }
        MonetizationStats::forget();

        $this->mount();
        Notification::make()->title('Monetisation configuration saved.')->success()->send();
    }
}
