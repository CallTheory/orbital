<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\UsersResource\Pages;
use App\Filament\Support\RoleBadge;
use App\Models\Team;
use App\Models\User;
use App\Services\Telephony\PlatformExtensionAllocator;
use BackedEnum;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\HtmlString;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use UnitEnum;

/**
 * Platform staff only — super_admin, operator, supervisor.
 *
 * Client contacts (customer-side users with the per-client `client_user` role)
 * are managed inside their client via ClientResource → Contacts. They never
 * appear in this list.
 */
class UsersResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static string|UnitEnum|null $navigationGroup = 'Platform';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Staff';

    protected static ?string $modelLabel = 'Staff Member';

    protected static ?string $pluralModelLabel = 'Staff';

    protected static ?string $slug = 'staff';

    public static function canViewAny(): bool
    {
        return auth()->user()?->canManagePlatform() ?? false;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->canManagePlatform() ?? false;
    }

    public static function canEdit($record): bool
    {
        return self::actorCanManage($record);
    }

    public static function canDelete($record): bool
    {
        return self::actorCanManage($record) && $record?->getKey() !== auth()->id();
    }

    /**
     * Managers see every staff member but can only change those below
     * them (see User::canManageUser).
     */
    public static function actorCanManage(mixed $record): bool
    {
        $actor = auth()->user();
        if (! $actor instanceof User || ! $actor->canManagePlatform()) {
            return false;
        }

        return ! $record instanceof User || $actor->canManageUser($record);
    }

    /**
     * Platform role names the signed-in user may assign, as select
     * options.
     *
     * @return array<string, string>
     */
    public static function assignableRoleOptions(): array
    {
        $names = Role::query()
            ->whereNull('team_id')
            ->orderBy('name')
            ->pluck('name')
            ->all();

        $actor = auth()->user();
        $allowed = $actor instanceof User ? $actor->assignablePlatformRoles($names) : [];

        return array_combine($allowed, $allowed) ?: [];
    }

    /**
     * Server-side check behind the role select: a manager who crafts a
     * request for super_admin or manager gets a 403, not a promotion.
     */
    public static function authorizeRoleAssignment(string $roleName): void
    {
        abort_unless(array_key_exists($roleName, self::assignableRoleOptions()), 403, 'You can\'t assign that role.');
    }

    /**
     * Only users who hold any team-less platform role. Client contacts
     * (team-scoped client_user role) are excluded — they live under their
     * client in ClientResource → Contacts.
     *
     * Uses a raw whereExists against model_has_roles instead of going
     * through Spatie's `roles` relationship, because that relationship
     * is runtime team-scoped via PermissionRegistrar — and inside the
     * admin panel the team context is set to the super-admin's personal
     * team, which would erroneously filter out team-less role assignments.
     */
    public static function getEloquentQuery(): Builder
    {
        $modelHasRoles = config('permission.table_names.model_has_roles', 'model_has_roles');

        return parent::getEloquentQuery()
            ->whereExists(function ($query) use ($modelHasRoles) {
                $query->select(\DB::raw(1))
                    ->from($modelHasRoles)
                    ->whereColumn($modelHasRoles.'.model_id', 'users.id')
                    ->where($modelHasRoles.'.model_type', User::class)
                    ->whereNull($modelHasRoles.'.team_id');
            });
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                // Three-column grid mirrors AllUsersResource: Account
                // and Softphone stack in the left two-thirds, Client
                // memberships sits in the right third and grows
                // independently as staff get attached to more
                // customers (account managers, impersonation testing).
                Grid::make(3)
                    ->columnSpanFull()
                    ->schema([
                        Group::make([
                            Section::make('Account')
                                ->icon('heroicon-o-user')
                                ->schema([
                                    Forms\Components\TextInput::make('name')
                                        ->required()
                                        ->maxLength(255),
                                    Forms\Components\TextInput::make('email')
                                        ->email()
                                        ->required()
                                        ->unique(ignoreRecord: true)
                                        ->maxLength(255),
                                    Forms\Components\Select::make('role')
                                        ->label('Role')
                                        ->options(fn () => self::assignableRoleOptions())
                                        ->required()
                                        ->searchable()
                                        ->helperText('Manage available roles in Platform → Roles.')
                                        ->dehydrated(false),
                                    Forms\Components\Checkbox::make('send_welcome_email')
                                        ->label('Send welcome email')
                                        ->helperText('Emails them a link to choose their own password (good for 7 days). Untick to set a password yourself.')
                                        ->default(true)
                                        ->live()
                                        ->dehydrated(false)
                                        ->visibleOn('create')
                                        ->columnSpanFull(),
                                    Forms\Components\TextInput::make('password')
                                        ->password()
                                        ->notALogin()
                                        ->visible(fn (string $operation, Get $get): bool => $operation !== 'create' || ! $get('send_welcome_email'))
                                        ->helperText('Leave blank to generate a random password.')
                                        ->dehydrated(fn ($state) => filled($state))
                                        ->revealable(),
                                ])
                                ->columns(2),

                            Section::make('Softphone')
                                ->icon('heroicon-o-phone')
                                ->description('SIP credentials for this staff member\'s browser softphone. Auto-allocated on user creation.')
                                ->schema([
                                    Forms\Components\TextInput::make('softphone_extension')
                                        ->label('Extension Number')
                                        ->disabled()
                                        ->dehydrated(false)
                                        ->afterStateHydrated(function (Forms\Components\TextInput $component, ?User $record) {
                                            if ($record) {
                                                $ext = app(PlatformExtensionAllocator::class)
                                                    ->extensionFor($record);
                                                $component->state($ext?->number ?? '(not yet allocated)');
                                            }
                                        }),
                                    Forms\Components\TextInput::make('softphone_username')
                                        ->label('SIP Username')
                                        ->disabled()
                                        ->dehydrated(false)
                                        ->afterStateHydrated(function (Forms\Components\TextInput $component, ?User $record) {
                                            if ($record) {
                                                $ext = app(PlatformExtensionAllocator::class)
                                                    ->extensionFor($record);
                                                $component->state($ext?->sip_username ?? '—');
                                            }
                                        }),
                                    Forms\Components\TextInput::make('softphone_password')
                                        ->label('SIP Password')
                                        ->password()
                                        ->notALogin()
                                        ->revealable()
                                        ->disabled()
                                        ->dehydrated(false)
                                        ->afterStateHydrated(function (Forms\Components\TextInput $component, ?User $record) {
                                            if ($record) {
                                                $ext = app(PlatformExtensionAllocator::class)
                                                    ->extensionFor($record);
                                                $component->state($ext?->sip_password ?? '—');
                                            }
                                        }),
                                ])
                                ->columns(2)
                                ->visibleOn('edit'),
                        ])
                            ->columnSpan(2),

                        Section::make('Client memberships')
                            ->description('Clients this staff member is attached to.')
                            ->schema([
                                Forms\Components\Placeholder::make('clients')
                                    ->hiddenLabel()
                                    ->content(function (?User $record) {
                                        if (! $record) {
                                            return new HtmlString(
                                                '<span class="text-sm text-gray-500 dark:text-gray-400">Client memberships appear after the account is created.</span>'
                                            );
                                        }

                                        // Exclude Jetstream personal teams — the Platform
                                        // and user-specific personal teams aren't real
                                        // customers and would just be noise on this list.
                                        $clients = Team::query()
                                            ->where('personal_team', false)
                                            ->whereIn('id', \DB::table('team_user')
                                                ->where('user_id', $record->id)
                                                ->pluck('team_id'))
                                            ->orderBy('name')
                                            ->get(['id', 'name', 'account_number']);

                                        if ($clients->isEmpty()) {
                                            return new HtmlString(
                                                '<span class="text-sm text-gray-500 dark:text-gray-400">Not attached to any client.</span>'
                                            );
                                        }

                                        $rows = $clients->map(function ($t) {
                                            $name = e($t->name);
                                            $acct = $t->account_number
                                                ? ' <span class="text-gray-500 dark:text-gray-400">· #'.e($t->account_number).'</span>'
                                                : '';
                                            $url = ClientResource::getUrl('users', ['record' => $t->id]);

                                            return '<li style="display: list-item; list-style-type: disc;"><a href="'.$url.'" class="text-primary-600 hover:underline dark:text-primary-400">'.$name.'</a>'.$acct.'</li>';
                                        })->implode('');

                                        return new HtmlString(
                                            '<ul style="list-style: disc; padding-left: 1.25rem;" class="space-y-4 text-sm">'.$rows.'</ul>'
                                        );
                                    }),
                            ])
                            ->columnSpan(1)
                            ->visibleOn('edit'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('email')
                    ->searchable()
                    ->copyable(),
                Tables\Columns\TextColumn::make('platform_role')
                    ->label('Role')
                    ->html()
                    ->getStateUsing(fn (User $record) => RoleBadge::forName(
                        self::platformRoleFor($record),
                    )->toHtml()),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->timezone(fn () => auth()->user()?->displayTimezone() ?? config('app.timezone'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->checkIfRecordIsSelectableUsing(fn (User $record): bool => self::actorCanManage($record) && $record->getKey() !== auth()->id())
            ->actions([
                EditAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    BulkAction::make('sendPasswordReset')
                        ->label('Send password reset')
                        ->icon('heroicon-o-envelope')
                        ->color('gray')
                        ->requiresConfirmation()
                        ->modalHeading('Send password reset to selected users?')
                        ->modalDescription('Each user will get a reset-link email that expires in 60 minutes.')
                        ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records) {
                            $sent = 0;
                            $failed = 0;
                            foreach ($records->filter(fn (User $u) => self::actorCanManage($u)) as $user) {
                                $status = Password::broker()->sendResetLink(['email' => $user->email]);
                                $status === Password::RESET_LINK_SENT ? $sent++ : $failed++;
                            }

                            Notification::make()
                                ->title("Password reset: {$sent} sent".($failed ? ", {$failed} failed" : ''))
                                ->{$failed > 0 ? 'warning' : 'success'}()
                                ->send();
                        }),
                    BulkAction::make('resetTwoFactor')
                        ->label('Reset 2FA')
                        ->icon('heroicon-o-shield-exclamation')
                        ->color('warning')
                        ->requiresConfirmation()
                        ->modalHeading('Reset two-factor authentication for selected users?')
                        ->modalDescription('This disables 2FA on every selected account. Users with 2FA configured will be able to sign in with just their password until they re-enroll from their Security page. Users who never enrolled are unaffected.')
                        ->modalSubmitActionLabel('Reset 2FA')
                        ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records) {
                            $disabler = app(DisableTwoFactorAuthentication::class);
                            $reset = 0;
                            foreach ($records->filter(fn (User $u) => self::actorCanManage($u)) as $user) {
                                if (! is_null($user->two_factor_secret)) {
                                    $disabler($user);
                                    $reset++;
                                }
                            }

                            Notification::make()
                                ->title("Two-factor authentication reset on {$reset} user(s)")
                                ->success()
                                ->send();
                        }),
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }

    /**
     * Return the user's team-less platform role name, if any.
     */
    public static function platformRoleFor(User $user): ?string
    {
        $registrar = app(PermissionRegistrar::class);
        $original = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId(null);

        try {
            $user->unsetRelation('roles');

            return $user->roles->pluck('name')->first();
        } finally {
            $registrar->setPermissionsTeamId($original);
        }
    }

    /**
     * Assign a team-less platform role. Replaces any existing platform role.
     */
    public static function assignPlatformRole(User $user, string $roleName): void
    {
        $registrar = app(PermissionRegistrar::class);
        $original = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId(null);

        try {
            $user->unsetRelation('roles');
            foreach ($user->roles as $existing) {
                $user->removeRole($existing);
            }
            $role = Role::whereNull('team_id')->where('name', $roleName)->firstOrFail();
            $user->assignRole($role);
        } finally {
            $registrar->setPermissionsTeamId($original);
            $registrar->forgetCachedPermissions();
        }
    }
}
