<?php

namespace App\Filament\Resources\CmtLocationResource\Pages;

use App\Filament\Resources\CmtLocationResource;
use App\Filament\Resources\Pages\CreateRecord;
use App\Services\AuditLogger;
use Illuminate\Validation\ValidationException;

class CreateCmtLocation extends CreateRecord
{
    protected static string $resource = CmtLocationResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        abort_unless(CmtLocationResource::canAccess(), 403);

        if (($data['kind'] ?? null) === 'branch') {
            throw ValidationException::withMessages([
                'kind' => 'Branch locations are created automatically from the PanelX branch master.',
            ]);
        }

        $data['branch_id'] = null;

        return $data;
    }

    protected function afterCreate(): void
    {
        app(AuditLogger::class)->record(
            'cmt.location.created',
            'Created a CMT-only location.',
            $this->record,
            ['code' => $this->record->code, 'kind' => $this->record->kind],
        );
    }
}
