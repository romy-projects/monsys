<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CmtCylinderTypeResource\Pages;
use App\Models\CmtCylinderType;
use App\Services\AuditLogger;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CmtCylinderTypeResource extends Resource
{
    protected static ?string $model = CmtCylinderType::class;

    protected static ?string $navigationGroup = 'Cylinder Movement Tracking';

    protected static ?string $navigationLabel = 'CMT Cylinder Types';

    protected static ?string $navigationIcon = 'heroicon-o-cube';

    protected static ?int $navigationSort = 4;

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

        return parent::getEloquentQuery();
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('code')->required()->maxLength(20)->unique(ignoreRecord: true),
            Forms\Components\TextInput::make('name')->required()->maxLength(100),
            Forms\Components\TextInput::make('weight_kg')->numeric()->minValue(0.01)->nullable(),
            Forms\Components\Toggle::make('is_active')->label('Active')->default(true)->required(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('code')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('weight_kg')->suffix(' kg')->placeholder('—'),
                Tables\Columns\TextColumn::make('movement_lines_count')->counts('movementLines')->label('Historical lines')->badge(),
                Tables\Columns\IconColumn::make('is_active')->boolean()->label('Active'),
            ])
            ->filters([Tables\Filters\TernaryFilter::make('is_active')->label('Active')])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\Action::make('toggle_active')
                    ->label(fn (CmtCylinderType $record): string => $record->is_active ? 'Deactivate' : 'Activate')
                    ->requiresConfirmation()
                    ->action(function (CmtCylinderType $record): void {
                        abort_unless(static::canAccess(), 403);
                        $old = $record->is_active;
                        $record->update(['is_active' => ! $old]);
                        app(AuditLogger::class)->record(
                            'cmt.cylinder_type.status_changed',
                            'Changed a CMT cylinder type active state.',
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
            'index' => Pages\ListCmtCylinderTypes::route('/'),
            'create' => Pages\CreateCmtCylinderType::route('/create'),
            'edit' => Pages\EditCmtCylinderType::route('/{record}/edit'),
        ];
    }
}
