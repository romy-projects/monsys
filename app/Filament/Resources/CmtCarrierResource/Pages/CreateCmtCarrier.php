<?php

namespace App\Filament\Resources\CmtCarrierResource\Pages;

use App\Filament\Resources\CmtCarrierResource;
use App\Filament\Resources\Pages\CreateRecord;
use App\Services\AuditLogger;

class CreateCmtCarrier extends CreateRecord
{
    protected static string $resource = CmtCarrierResource::class;

    protected function afterCreate(): void
    {
        abort_unless(CmtCarrierResource::canAccess(), 403);
        app(AuditLogger::class)->record(
            'cmt.carrier.created',
            'Created a CMT carrier master.',
            $this->record,
            ['code' => $this->record->code],
        );
    }
}
