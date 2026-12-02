<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\CmtLocation;
use App\Models\CmtMovementEvent;
use App\Services\CmtMovementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CmtMovementController extends Controller
{
    use ApiResponse;

    public function purchaseReceipt(Request $request, CmtMovementService $service): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.movements.create')) {
            return $this->forbidden();
        }

        $data = $request->validate([
            'event_date' => ['required', 'date'],
            'document_reference_id' => ['nullable', 'integer', 'exists:cmt_document_references,id'],
            'document_id' => ['nullable', 'string', 'max:255'],
            'verification_state' => ['nullable', Rule::in(['unverified', 'verified'])],
            'source_system' => ['nullable', 'string', 'max:50'],
            'receiving_location_id' => ['nullable', 'integer', 'exists:cmt_locations,id'],
            'carrier_id' => ['nullable', 'integer', 'exists:cmt_carriers,id'],
            'supplier_name' => ['nullable', 'string', 'max:255'],
            'panelx_purchase_receipt_id' => ['nullable', 'integer'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'duplicate_reason' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.cylinder_type_id' => ['required', 'integer', 'exists:cmt_cylinder_types,id'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:999999'],
        ]);

        if (! empty($data['receiving_location_id'])) {
            $location = CmtLocation::query()->findOrFail($data['receiving_location_id']);
            if (! $location->is_active || $location->kind === 'branch') {
                throw ValidationException::withMessages([
                    'receiving_location_id' => ['A purchase receipt must be received at a SUM, repair, quarantine, transit, Pertamina, or other valid location.'],
                ]);
            }
        }

        $event = $service->createPurchaseReceipt($user, $data);

        return $this->created($this->movementPayload($event), 'CMT purchase receipt created.');
    }

    public function deployment(Request $request, CmtMovementService $service): JsonResponse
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
            'source_system' => ['nullable', 'string', 'max:50'],
            'destination_location_id' => ['nullable', 'integer', 'exists:cmt_locations,id'],
            'carrier_id' => ['nullable', 'integer', 'exists:cmt_carriers,id'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'duplicate_reason' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'warning_override' => ['nullable', 'array'],
            'warning_override.class' => ['nullable', 'string', 'max:100'],
            'warning_override.reason' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.cylinder_type_id' => ['required', 'integer', 'exists:cmt_cylinder_types,id'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:999999'],
        ]);

        if (! $user->canAccessBranch((int) $data['branch_id'])) {
            return $this->forbidden();
        }

        if (! empty($data['destination_location_id'])) {
            $location = CmtLocation::query()->findOrFail($data['destination_location_id']);
            if (! $location->is_active) {
                throw ValidationException::withMessages([
                    'destination_location_id' => ['The destination location must be active.'],
                ]);
            }
            if ($location->branch_id !== null && (int) $location->branch_id !== (int) $data['branch_id']) {
                throw ValidationException::withMessages([
                    'destination_location_id' => ['The destination location must belong to the selected branch.'],
                ]);
            }
        }

        $event = $service->createDeployment($user, (int) $data['branch_id'], $data);

        return $this->created($this->movementPayload($event), 'CMT branch deployment created.');
    }

    private function movementPayload(CmtMovementEvent $event): array
    {
        $event->loadMissing('lines.cylinderType', 'documentReference');

        return [
            'id' => $event->id,
            'event_key' => $event->event_key,
            'event_type' => $event->event_type,
            'event_date' => $event->event_date?->toDateString(),
            'entry_timestamp' => $event->entry_timestamp?->toDateTimeString(),
            'branch_id' => $event->branch_id,
            'source_location_id' => $event->source_location_id,
            'destination_location_id' => $event->destination_location_id,
            'document_reference' => $event->documentReference ? [
                'id' => $event->documentReference->id,
                'document_id' => $event->documentReference->display_document_id,
                'verification_state' => $event->documentReference->verification_state,
            ] : null,
            'lines' => $event->lines->map(fn ($line) => [
                'cylinder_type_id' => $line->cylinder_type_id,
                'cylinder_type' => $line->cylinderType?->code,
                'status' => $line->status,
                'condition_subtype' => $line->condition_subtype,
                'quantity' => $line->quantity,
            ])->values(),
            'idempotent_replay' => (bool) ($event->metadata['idempotent_replay'] ?? false),
        ];
    }
}
