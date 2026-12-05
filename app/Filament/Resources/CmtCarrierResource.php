<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CmtCarrierResource\Pages;
use App\Models\CmtCarrier;
use App\Services\AuditLogger;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CmtCarrierResource extends Resource
{
    protected static ?string $model = CmtCarrier::class;

    protected static ?string $navigationGroup = 'Cylinder Movement Tracking';

    protected static ?string $navigationLabel = 'CMT Carriers';

    protected static ?string $navigationIcon = 'heroicon-o-truck';

    protected static ?int $navigationSort = 3;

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
            Forms\Components\TextInput::make('code')->required()->maxLength(30)->unique(ignoreRecord: true),
            Forms\Components\TextInput::make('name')->required()->maxLength(100),
            Forms\Components\Toggle::make('is_active')->label('Active')->default(true)->required(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('code')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('name')->searchable()->sortable(),
                Tables\Columns\IconColumn::make('is_active')->boolean()->label('Active'),
            ])
            ->filters([Tables\Filters\TernaryFilter::make('is_active')->label('Active')])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\Action::make('toggle_active')
                    ->label(fn (CmtCarrier $record): string => $record->is_active ? 'Deactivate' : 'Activate')
                    ->requiresConfirmation()
                    ->action(function (CmtCarrier $record): void {
                        abort_unless(static::canAccess(), 403);
                        $old = $record->is_active;
                        $record->update(['is_active' => ! $old]);
                        app(AuditLogger::class)->record(
                            'cmt.carrier.status_changed',
                            'Changed a CMT carrier active state.',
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
            'index' => Pages\ListCmtCarriers::route('/'),
            'create' => Pages\CreateCmtCarrier::route('/create'),
            'edit' => Pages\EditCmtCarrier::route('/{record}/edit'),
        ];
    }
}
