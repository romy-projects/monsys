<?php

namespace App\Filament\Resources\CmtCylinderTypeResource\Pages;

use App\Filament\Resources\CmtCylinderTypeResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListCmtCylinderTypes extends ListRecords
{
    protected static string $resource = CmtCylinderTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
