<?php

namespace App\Filament\Resources\CmtLocationResource\Pages;

use App\Filament\Resources\CmtLocationResource;
use App\Filament\Resources\Pages\EditRecord;
use App\Models\CmtLocation;
use App\Services\AuditLogger;
use Illuminate\Validation\ValidationException;

class EditCmtLocation extends EditRecord
{
    protected static string $resource = CmtLocationResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        abort_unless(CmtLocationResource::canAccess(), 403);
        /** @var CmtLocation $location */
        $location = $this->record;
        if ($location->kind === 'branch') {
            throw ValidationException::withMessages([
                'kind' => 'Branch-backed location identity is managed by PanelX branch data.',
            ]);
        }

        $data['branch_id'] = null;

        return $data;
    }

    protected function afterSave(): void
    {
        app(AuditLogger::class)->record(
            'cmt.location.updated',
            'Updated a CMT-only location.',
            $this->record,
            ['code' => $this->record->code, 'kind' => $this->record->kind],
        );
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
