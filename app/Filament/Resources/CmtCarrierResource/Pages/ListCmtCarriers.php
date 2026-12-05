<?php

namespace App\Filament\Resources\CmtCarrierResource\Pages;

use App\Filament\Resources\CmtCarrierResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListCmtCarriers extends ListRecords
{
    protected static string $resource = CmtCarrierResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
