<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CmtUserResource\Pages;
use App\Models\CmtRole;
use App\Models\User;
use App\Services\CmtRoleAssignmentService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

class CmtUserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $navigationIcon = 'heroicon-o-user-group';

    protected static ?string $navigationGroup = 'Cylinder Movement Tracking';

    protected static ?string $navigationLabel = 'CMT Users';

    protected static ?int $navigationSort = 1;

    public static function getEloquentQuery(): Builder
    {
        abort_unless(static::canAccess(), 403);

        return parent::getEloquentQuery()
            ->excludingSuperAdmins()
            ->with(['accessRole', 'branch', 'cmtRoles']);
    }

    public static function form(Form $form): Form
    {
        return $form->schema([]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('Name')
                    ->searchable()
                    ->sortable()
                    ->weight('semibold'),

                Tables\Columns\TextColumn::make('email')
                    ->label('Email')
                    ->searchable()
                    ->copyable(),

                Tables\Columns\TextColumn::make('accessRole.label')
                    ->label('PanelX Role')
                    ->badge()
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('branch.name')
                    ->label('Branch')
                    ->placeholder('—'),

                Tables\Columns\TextColumn::make('status')
                    ->label('Account Status')
                    ->badge()
                    ->color(fn (string $state): string => $state === 'active' ? 'success' : 'danger'),

                Tables\Columns\TextColumn::make('cmt_role')
                    ->label('CMT Role')
                    ->state(fn (User $record): ?string => $record->cmtRoles
                        ->first(fn (CmtRole $role): bool => $role->is_active)
                        ?->label)
                    ->badge()
                    ->placeholder('No CMT access'),
            ])
            ->actions([
                Tables\Actions\Action::make('assign_cmt_role')
                    ->label('Manage CMT access')
                    ->icon('heroicon-o-shield-check')
                    ->modalHeading(fn (User $record): string => "Manage CMT access for {$record->name}")
                    ->modalSubmitActionLabel('Save CMT access')
                    ->form([
                        Forms\Components\Select::make('cmt_role_id')
                            ->label('CMT Role')
                            ->options(fn (): array => CmtRole::query()
                                ->active()
                                ->orderBy('label')
                                ->pluck('label', 'id')
                                ->all())
                            ->default(fn (User $record): ?int => $record->cmtRoles
                                ->first(fn (CmtRole $role): bool => $role->is_active)
                                ?->id)
                            ->searchable()
                            ->nullable()
                            ->placeholder('No CMT access')
                            ->helperText('Choose a CMT role, or leave this empty to remove CMT access.')
                            ->rules([
                                Rule::exists('cmt_roles', 'id')->where('is_active', true),
                            ]),
                    ])
                    ->action(function (User $record, array $data): void {
                        abort_unless(static::canAccess(), 403);

                        $roleId = $data['cmt_role_id'] ?? null;
                        $role = $roleId === null
                            ? null
                            : CmtRole::query()->active()->findOrFail((int) $roleId);

                        app(CmtRoleAssignmentService::class)->assign($record, $role);

                        Notification::make()
                            ->title('CMT access updated')
                            ->success()
                            ->send();
                    })
                    ->requiresConfirmation(),
            ])
            ->defaultSort('name');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCmtUsers::route('/'),
        ];
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->isSuperAdmin();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public static function canViewAny(): bool
    {
        return static::canAccess();
    }

    public static function canView(Model $record): bool
    {
        return static::canAccess();
    }
}
