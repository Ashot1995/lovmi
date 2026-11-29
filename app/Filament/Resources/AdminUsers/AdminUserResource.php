<?php

namespace App\Filament\Resources\AdminUsers;

use App\Filament\Resources\AdminUsers\Pages\CreateAdminUser;
use App\Filament\Resources\AdminUsers\Pages\EditAdminUser;
use App\Filament\Resources\AdminUsers\Pages\ListAdminUsers;
use App\Filament\Support\Access;
use App\Models\AdminUser;
use App\Models\Role;
use App\Services\AuditLogger;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;

/**
 * Administrator accounts (admins.manage only). Accounts are deactivated, never deleted, so the audit trail keeps its author.
 * The password hash, the two-factor secret and the recovery codes are never loaded into a form or a table.
 */
class AdminUserResource extends Resource
{
    protected static ?string $model = AdminUser::class;

    protected static ?string $slug = 'admin-users';

    protected static ?string $modelLabel = 'administrator';

    protected static ?string $pluralModelLabel = 'administrators';

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected static ?int $navigationSort = 1;

    protected static bool $isGloballySearchable = false;

    public static function isSelf(?AdminUser $record): bool
    {
        return $record !== null && $record->is(Access::admin());
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Account')->columns(2)->schema([
                TextInput::make('name')->required()->maxLength(80),
                TextInput::make('email')->email()->required()->maxLength(255)->unique(ignoreRecord: true),
                Select::make('role_ids')->label('Roles')->multiple()->required()->native(false)
                    ->options(fn (): array => Role::query()->orderBy('id')->pluck('label', 'id')->all())
                    ->rule('array')
                    ->disabled(fn (?AdminUser $record): bool => static::isSelf($record))
                    ->helperText(fn (?AdminUser $record): ?string => static::isSelf($record) ? 'You cannot change your own roles.' : null),
                Toggle::make('is_active')->label('Active')->default(true)
                    ->disabled(fn (?AdminUser $record): bool => static::isSelf($record))
                    ->helperText(fn (?AdminUser $record): ?string => static::isSelf($record) ? 'You cannot deactivate your own account.' : 'Inactive administrators cannot sign in.'),
            ]),
            // Changing your own password needs your current password: use the profile page for that.
            Section::make('Password')->columns(2)
                ->hidden(fn (?AdminUser $record): bool => static::isSelf($record))
                ->description(fn (string $operation): string => $operation === 'create'
                    ? 'At least 12 characters with upper and lower case letters, a number and a symbol. Two-factor authentication is optional (Profile → enable).'
                    : 'Leave empty to keep the current password.')
                ->schema([
                    TextInput::make('password')->password()->autocomplete('new-password')
                        ->required(fn (string $operation): bool => $operation === 'create')
                        ->rule(Password::defaults())
                        ->maxLength(255)
                        ->same('password_confirmation')
                        ->dehydrated(fn (?string $state): bool => filled($state)),
                    TextInput::make('password_confirmation')->label('Repeat password')->password()->autocomplete('new-password')
                        ->required(fn (string $operation): bool => $operation === 'create')
                        ->dehydrated(false),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('roles'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('email')->searchable(),
                TextColumn::make('roles.label')->label('Roles')->badge(),
                IconColumn::make('is_active')->label('Active')->boolean(),
                IconColumn::make('two_factor')->label('2FA')->boolean()
                    ->state(fn (AdminUser $record): bool => filled($record->getAppAuthenticationSecret())),
                TextColumn::make('last_login_at')->label('Last sign-in')->since()->placeholder('Never'),
            ])
            ->recordActions([static::resetTwoFactorAction()])
            ->toolbarActions([]);
    }

    public static function resetTwoFactorAction(): Action
    {
        $allowed = fn (AdminUser $record): bool => Access::can('admins.manage') && ! static::isSelf($record)
            && filled($record->getAppAuthenticationSecret());

        return Action::make('resetTwoFactor')
            ->label('Reset two-factor')
            ->icon(Heroicon::OutlinedShieldExclamation)
            ->color('warning')
            ->visible($allowed)
            ->authorize($allowed)
            ->requiresConfirmation()
            ->modalDescription('Removes the authenticator app and recovery codes. The administrator then signs in with the password only and can enable two-factor again under Profile.')
            ->action(function (AdminUser $record): void {
                Access::require('admins.manage');
                abort_if(static::isSelf($record), 403);
                $record->saveAppAuthenticationSecret(null);
                $record->saveAppAuthenticationRecoveryCodes(null);
                static::endSessions($record);
                app(AuditLogger::class)->log('admin.reset_2fa', $record);
                Notification::make()->title('Two-factor authentication reset.')->success()->send();
            });
    }

    /** Signs the administrator out everywhere (database session driver). */
    public static function endSessions(AdminUser $admin): void
    {
        DB::table('sessions')->where('user_id', $admin->id)->delete();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAdminUsers::route('/'),
            'create' => CreateAdminUser::route('/create'),
            'edit' => EditAdminUser::route('/{record}/edit'),
        ];
    }
}
