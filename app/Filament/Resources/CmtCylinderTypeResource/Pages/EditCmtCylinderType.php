<?php

namespace App\Filament\Resources\CmtCylinderTypeResource\Pages;

use App\Filament\Resources\CmtCylinderTypeResource;
use App\Filament\Resources\Pages\EditRecord;
use App\Services\AuditLogger;

class EditCmtCylinderType extends EditRecord
{
    protected static string $resource = CmtCylinderTypeResource::class;

    protected function afterSave(): void
    {
        abort_unless(CmtCylinderTypeResource::canAccess(), 403);
        app(AuditLogger::class)->record(
            'cmt.cylinder_type.updated',
            'Updated a CMT cylinder type.',
            $this->record,
            ['code' => $this->record->code],
        );
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
