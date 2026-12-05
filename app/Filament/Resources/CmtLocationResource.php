<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CmtLocationResource\Pages;
use App\Models\Branch;
use App\Models\CmtLocation;
use App\Services\AuditLogger;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CmtLocationResource extends Resource
{
    protected static ?string $model = CmtLocation::class;

    protected static ?string $navigationGroup = 'Cylinder Movement Tracking';

    protected static ?string $navigationLabel = 'CMT Locations';

    protected static ?string $navigationIcon = 'heroicon-o-map-pin';

    protected static ?int $navigationSort = 2;

    public static function canAccess(): bool
    {
        return auth()->user()?->hasCmtPermission('cmt.master_data.manage') ?? false;
    }

    public static function canViewAny(): bool
    {
        return static::canAccess();
    }

    public static function canView(Model $record): bool
    {
        return static::canAccess();
    }

    public static function canCreate(): bool
    {
        return static::canAccess();
    }

    public static function canEdit(Model $record): bool
    {
        return static::canAccess();
    }

    public static function getEloquentQuery(): Builder
    {
        abort_unless(static::canAccess(), 403);

        return parent::getEloquentQuery()->with('branch');
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('code')
                ->required()
                ->maxLength(30)
                ->unique(ignoreRecord: true)
                ->disabled(fn (?CmtLocation $record): bool => $record?->kind === 'branch'),
            Forms\Components\TextInput::make('name')
                ->required()
                ->maxLength(100)
                ->disabled(fn (?CmtLocation $record): bool => $record?->kind === 'branch'),
            Forms\Components\Select::make('kind')
                ->required()
                ->options([
                    'sum' => 'SUM / HQ',
                    'branch' => 'Branch (managed from PanelX branches)',
                    'pertamina' => 'Pertamina',
                    'repair' => 'Repair',
                    'quarantine' => 'Quarantine',
                    'transit' => 'Transit',
                    'other' => 'Other',
                ])
                ->disabled(fn (?CmtLocation $record): bool => $record?->kind === 'branch')
                ->live(),
            Forms\Components\Select::make('branch_id')
                ->label('PanelX branch')
                ->options(fn (): array => Branch::query()->orderBy('name')->pluck('name', 'id')->all())
                ->searchable()
                ->nullable()
                ->disabled(fn (?CmtLocation $record): bool => $record?->kind === 'branch')
                ->visible(fn (Forms\Get $get, ?CmtLocation $record): bool => $record?->kind === 'branch' || $get('kind') === 'branch')
                ->helperText('Branch master data is owned by PanelX. Branch locations are generated automatically.'),
            Forms\Components\Toggle::make('is_active')
                ->label('Active')
                ->default(true)
                ->required(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('code')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('kind')->badge(),
                Tables\Columns\TextColumn::make('branch.name')->label('PanelX Branch')->placeholder('—'),
                Tables\Columns\IconColumn::make('is_active')->boolean()->label('Active'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('kind')->options([
                    'sum' => 'SUM / HQ', 'branch' => 'Branch', 'pertamina' => 'Pertamina',
                    'repair' => 'Repair', 'quarantine' => 'Quarantine', 'transit' => 'Transit', 'other' => 'Other',
                ]),
                Tables\Filters\TernaryFilter::make('is_active')->label('Active'),
            ])
            ->actions([
                Tables\Actions\EditAction::make()
                    ->visible(fn (CmtLocation $record): bool => static::canAccess() && $record->kind !== 'branch'),
                Tables\Actions\Action::make('toggle_active')
                    ->label(fn (CmtLocation $record): string => $record->is_active ? 'Deactivate' : 'Activate')
                    ->requiresConfirmation()
                    ->visible(fn (CmtLocation $record): bool => static::canAccess() && $record->kind !== 'branch')
                    ->action(function (CmtLocation $record): void {
                        abort_unless(static::canAccess() && $record->kind !== 'branch', 403);
                        $old = $record->is_active;
                        $record->update(['is_active' => ! $old]);
                        app(AuditLogger::class)->record(
                            'cmt.location.status_changed',
                            'Changed a CMT location active state.',
                            $record,
                            ['from' => $old, 'to' => $record->is_active],
                        );
                    }),
            ])
            ->defaultSort('name');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCmtLocations::route('/'),
            'create' => Pages\CreateCmtLocation::route('/create'),
            'edit' => Pages\EditCmtLocation::route('/{record}/edit'),
        ];
    }
}
