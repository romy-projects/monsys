<?php

namespace App\Filament\Resources\CmtCylinderTypeResource\Pages;

use App\Filament\Resources\CmtCylinderTypeResource;
use App\Filament\Resources\Pages\CreateRecord;
use App\Services\AuditLogger;

class CreateCmtCylinderType extends CreateRecord
{
    protected static string $resource = CmtCylinderTypeResource::class;

    protected function afterCreate(): void
    {
        abort_unless(CmtCylinderTypeResource::canAccess(), 403);
        app(AuditLogger::class)->record(
            'cmt.cylinder_type.created',
            'Created a CMT cylinder type.',
            $this->record,
            ['code' => $this->record->code, 'weight_kg' => $this->record->weight_kg],
        );
    }
}
