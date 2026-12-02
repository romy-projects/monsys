<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\CmtMovementEvent;
use App\Services\CmtExchangeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CmtExchangeController extends Controller
{
    use ApiResponse;

    public function emptyReturn(Request $request, CmtExchangeService $service): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.movements.create')) {
            return $this->forbidden();
        }

        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'event_date' => ['required', 'date'],
            'document_reference_id' => ['nullable', 'integer', 'exists:cmt_document_references,id'],
            'document_id' => ['nullable', 'string', 'max:255'],
            'verification_state' => ['nullable', Rule::in(['unverified', 'verified'])],
            'carrier_id' => ['nullable', 'integer', 'exists:cmt_carriers,id'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'duplicate_reason' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.cylinder_type_id' => ['required', 'integer', 'exists:cmt_cylinder_types,id'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:999999'],
        ]);

        if (! $user->canAccessBranch((int) $data['branch_id'])) {
            return $this->forbidden();
        }

        $event = $service->recordEmptyReturn($user, (int) $data['branch_id'], $data);

        return $this->created($this->payload($event), 'CMT empty return recorded.');
    }

    public function dispatchFulls(Request $request, CmtExchangeService $service): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.movements.create')) {
            return $this->forbidden();
        }

        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'event_date' => ['required', 'date'],
            'document_reference_id' => ['nullable', 'integer', 'exists:cmt_document_references,id'],
            'document_id' => ['nullable', 'string', 'max:255'],
            'verification_state' => ['nullable', Rule::in(['unverified', 'verified'])],
            'carrier_id' => ['nullable', 'integer', 'exists:cmt_carriers,id'],
            'override_reason' => ['nullable', 'string', 'max:2000'],
            'duplicate_reason' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.cylinder_type_id' => ['required', 'integer', 'exists:cmt_cylinder_types,id'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:999999'],
        ]);

        if (! $user->canAccessBranch((int) $data['branch_id'])) {
            return $this->forbidden();
        }

        $event = $service->dispatchFulls($user, (int) $data['branch_id'], $data);

        return $this->created($this->payload($event), 'CMT full dispatch recorded.');
    }

    private function payload(CmtMovementEvent $event): array
    {
        $event->loadMissing('lines.cylinderType', 'documentReference');

        return [
            'id' => $event->id,
            'event_key' => $event->event_key,
            'event_type' => $event->event_type,
            'event_date' => $event->event_date?->toDateString(),
            'branch_id' => $event->branch_id,
            'warnings' => $event->warning,
            'override_reason' => $event->reason,
            'idempotent_replay' => (bool) ($event->metadata['idempotent_replay'] ?? false),
            'lines' => $event->lines->map(fn ($line) => [
                'cylinder_type_id' => $line->cylinder_type_id,
                'cylinder_type' => $line->cylinderType?->code,
                'status' => $line->status,
                'quantity' => $line->quantity,
            ])->values(),
        ];
    }
}
