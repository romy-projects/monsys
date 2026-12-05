<?php

namespace App\Filament\Resources\CmtCarrierResource\Pages;

use App\Filament\Resources\CmtCarrierResource;
use App\Filament\Resources\Pages\EditRecord;
use App\Services\AuditLogger;

class EditCmtCarrier extends EditRecord
{
    protected static string $resource = CmtCarrierResource::class;

    protected function afterSave(): void
    {
        abort_unless(CmtCarrierResource::canAccess(), 403);
        app(AuditLogger::class)->record(
            'cmt.carrier.updated',
            'Updated a CMT carrier master.',
            $this->record,
            ['code' => $this->record->code],
        );
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
