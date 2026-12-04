<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\CmtCylinderType;
use App\Models\CmtDiscrepancy;
use App\Models\CmtDiscrepancyResolution;
use App\Models\AuditLog;
use App\Models\CmtLocation;
use App\Models\CmtMovementEvent;
use App\Models\CmtMovementLine;
use App\Models\CmtPanelxLink;
use App\Models\CmtPhysicalCount;
use App\Models\CmtShipment;
use App\Models\CmtShipmentStage;
use App\Models\DeliveryOrder;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CmtOperationsController extends Controller
{
    use ApiResponse;

    /** Paginated CMT event history; access remains branch-scoped. */
    public function movements(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.movements.view')) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'event_type' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'until' => ['nullable', 'date', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        if (! empty($data['branch_id']) && ! $user->canAccessBranch((int) $data['branch_id'])) {
            return $this->forbidden();
        }

        $query = CmtMovementEvent::query()->with(['lines.cylinderType', 'documentReference', 'actor']);
        if (! $user->canAccessAllBranches()) {
            $branchIds = $user->accessibleBranchIds();
            $query->where(function ($scope) use ($branchIds): void {
                $scope->whereNull('branch_id');
                if ($branchIds !== []) {
                    $scope->orWhereIn('branch_id', $branchIds);
                }
            });
        }
        if (! empty($data['branch_id'])) $query->where('branch_id', $data['branch_id']);
        if (! empty($data['event_type'])) $query->where('event_type', $data['event_type']);
        if (! empty($data['from'])) $query->whereDate('event_date', '>=', $data['from']);
        if (! empty($data['until'])) $query->whereDate('event_date', '<=', $data['until']);

        $events = $query->latest('event_date')->latest('id')->paginate((int) ($data['per_page'] ?? 30));
        $events->getCollection()->transform(fn (CmtMovementEvent $event) => [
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
            ] : null,
            'reason' => $event->reason,
            'warning' => $event->warning,
            'actor' => $event->actor?->name,
            'lines' => $event->lines->map(fn (CmtMovementLine $line) => [
                'cylinder_type_id' => $line->cylinder_type_id,
                'cylinder_type' => $line->cylinderType?->code,
                'status' => $line->status,
                'condition_subtype' => $line->condition_subtype,
                'quantity' => $line->quantity,
            ])->values(),
        ]);

        return $this->success($events);
    }

    /** Paginated shipments with append-only stage history. */
    public function shipments(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.shipments.transition')) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'stage' => ['nullable', 'in:draft,dispatched,arrived,closed,cancelled'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        if (! empty($data['branch_id']) && ! $user->canAccessBranch((int) $data['branch_id'])) {
            return $this->forbidden();
        }

        $query = CmtShipment::query()->with([
            'movementEvent.lines.cylinderType',
            'movementEvent.documentReference',
            'movementEvent.actor',
            'stages',
        ]);
        if (! $user->canAccessAllBranches()) {
            $branchIds = $user->accessibleBranchIds();
            $query->whereHas('movementEvent', function ($scope) use ($branchIds): void {
                $scope->whereNull('branch_id');
                if ($branchIds !== []) $scope->orWhereIn('branch_id', $branchIds);
            });
        }
        if (! empty($data['branch_id'])) {
            $query->whereHas('movementEvent', fn ($event) => $event->where('branch_id', $data['branch_id']));
        }
        if (! empty($data['stage'])) $query->where('stage', $data['stage']);

        $shipments = $query->latest('id')->paginate((int) ($data['per_page'] ?? 30));
        $shipments->getCollection()->transform(function (CmtShipment $shipment): array {
            $event = $shipment->movementEvent;
            return [
                'id' => $shipment->id,
                'stage' => $shipment->stage,
                'branch_id' => $event?->branch_id,
                'event' => $event ? [
                    'id' => $event->id,
                    'event_date' => $event->event_date?->toDateString(),
                    'entry_timestamp' => $event->entry_timestamp?->toDateTimeString(),
                    'document_reference' => $event->documentReference?->display_document_id,
                    'lines' => $event->lines->map(fn (CmtMovementLine $line) => [
                        'cylinder_type_id' => $line->cylinder_type_id,
                        'cylinder_type' => $line->cylinderType?->code,
                        'quantity' => $line->quantity,
                        'status' => $line->status,
                    ])->values(),
                ] : null,
                'stages' => $shipment->stages->sortBy('id')->values()->map(fn (CmtShipmentStage $stage) => [
                    'id' => $stage->id,
                    'stage' => $stage->stage,
                    'event_timestamp' => $stage->event_timestamp?->toDateTimeString(),
                    'created_by' => $stage->created_by,
                    'reason' => $stage->reason,
                    'corrects_stage_id' => $stage->corrects_stage_id,
                ]),
            ];
        });

        return $this->success($shipments);
    }

    /** CMT-only append-only audit trail, branch scoped for movement subjects. */
    public function audit(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.audit.view')) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'event' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        if (! empty($data['branch_id']) && ! $user->canAccessBranch((int) $data['branch_id'])) {
            return $this->forbidden();
        }

        $movementType = (new CmtMovementEvent())->getMorphClass();
        $query = AuditLog::query()->with(['user', 'impersonator'])
            ->where('event', 'like', 'cmt.%');
        if (! $user->canAccessAllBranches()) {
            $branchIds = $user->accessibleBranchIds();
            $visibleEventIds = CmtMovementEvent::query()
                ->where(function ($scope) use ($branchIds): void {
                    $scope->whereNull('branch_id');
                    if ($branchIds !== []) $scope->orWhereIn('branch_id', $branchIds);
                })->select('id');
            // The current audit schema does not carry a branch_id for every
            // CMT subject type. Until those relations are resolvable here,
            // branch-scoped readers only see logs attached to visible movement
            // events; global CMT super-admins may see all CMT audit records.
            $query->where('subject_type', $movementType)
                ->whereIn('subject_id', $visibleEventIds);
        }
        if (! empty($data['branch_id'])) {
            $eventIds = CmtMovementEvent::query()->where('branch_id', $data['branch_id'])->select('id');
            $query->where('subject_type', $movementType)->whereIn('subject_id', $eventIds);
        }
        if (! empty($data['event'])) $query->where('event', $data['event']);

        $logs = $query->latest('id')->paginate((int) ($data['per_page'] ?? 50));
        $logs->getCollection()->transform(fn (AuditLog $log) => [
            'id' => $log->id,
            'event' => $log->event,
            'description' => $log->description,
            'actor' => $log->actor_name,
            'subject_type' => $log->subject_type,
            'subject_id' => $log->subject_id,
            'properties' => $log->properties,
            'created_at' => $log->created_at?->toDateTimeString(),
        ]);

        return $this->success($logs);
    }

    public function createShipment(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->hasCmtPermission('cmt.shipments.transition'), 403);
        $data = $request->validate([
            'event_date' => ['required', 'date'],
            'document_reference_id' => ['nullable', 'integer', 'exists:cmt_document_references,id'],
            'document_id' => ['nullable', 'string', 'max:255'],
            'source_location_id' => ['required', 'integer', 'exists:cmt_locations,id'],
            'destination_location_id' => ['required', 'integer', 'exists:cmt_locations,id'],
            'carrier_id' => ['nullable', 'integer', 'exists:cmt_carriers,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.cylinder_type_id' => ['required', 'integer', 'exists:cmt_cylinder_types,id'],
            'lines.*.quantity' => ['required', 'integer', 'min:1'],
        ]);
        if (($data['branch_id'] ?? null) !== null && ! $user->canAccessBranch((int) $data['branch_id'])) {
            return $this->forbidden();
        }

        $event = DB::transaction(function () use ($user, $data): CmtMovementEvent {
            $event = CmtMovementEvent::create([
                'event_key' => 'CMT-shipment-'.Str::upper(Str::random(16)),
                'event_type' => 'deployment',
                'event_date' => $data['event_date'],
                'entry_timestamp' => now(),
                'document_reference_id' => $data['document_reference_id'] ?? null,
                'source_location_id' => $data['source_location_id'],
                'destination_location_id' => $data['destination_location_id'],
                'carrier_id' => $data['carrier_id'] ?? null,
                'branch_id' => $data['branch_id'] ?? null,
                'created_by' => $user->id,
                'metadata' => ['document_id' => $data['document_id'] ?? null],
            ]);
            foreach ($data['lines'] as $line) {
                CmtMovementLine::create([
                    'movement_event_id' => $event->id,
                    'cylinder_type_id' => $line['cylinder_type_id'],
                    'status' => 'full',
                    'condition_subtype' => 'none',
                    'quantity' => $line['quantity'],
                ]);
            }
            $shipment = CmtShipment::create([
                'movement_event_id' => $event->id,
                'document_reference_id' => $data['document_reference_id'] ?? null,
                'carrier_id' => $data['carrier_id'] ?? null,
                'source_location_id' => $data['source_location_id'],
                'destination_location_id' => $data['destination_location_id'],
                'stage' => 'draft',
            ]);
            CmtShipmentStage::create([
                'shipment_id' => $shipment->id,
                'stage' => 'draft',
                'event_timestamp' => now(),
                'created_by' => $user->id,
            ]);
            app(AuditLogger::class)->record('cmt.shipment.created', 'Created CMT shipment.', $event);

            return $event;
        });

        return $this->created([
            'event_id' => $event->id,
            'shipment_id' => CmtShipment::query()->where('movement_event_id', $event->id)->value('id'),
            'stage' => 'draft',
        ]);
    }

    public function transitionShipment(Request $request, CmtShipment $shipment): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->hasCmtPermission('cmt.shipments.transition'), 403);
        $data = $request->validate([
            'stage' => ['required', 'in:dispatched,arrived,closed,cancelled'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'corrects_stage_id' => ['nullable', 'integer', 'exists:cmt_shipment_stages,id'],
            'reported_lines' => ['nullable', 'array'],
            'reported_lines.*.cylinder_type_id' => ['required', 'integer', 'exists:cmt_cylinder_types,id'],
            'reported_lines.*.quantity' => ['required', 'integer', 'min:0'],
        ]);
        $event = $shipment->movementEvent;
        if ($event->branch_id !== null && ! $user->canAccessBranch((int) $event->branch_id)) {
            return $this->forbidden();
        }

        $allowed = match ($shipment->stage) {
            'draft' => ['dispatched', 'cancelled'],
            'dispatched' => ['arrived', 'cancelled'],
            'arrived' => ['closed', 'cancelled'],
            default => [],
        };
        if (! in_array($data['stage'], $allowed, true) && empty($data['corrects_stage_id'] ?? null)) {
            throw ValidationException::withMessages([
                'stage' => ["Cannot transition shipment from {$shipment->stage} to {$data['stage']}."],
            ]);
        }

        DB::transaction(function () use ($shipment, $user, $data): void {
            $stage = CmtShipmentStage::create([
                'shipment_id' => $shipment->id,
                'stage' => $data['stage'],
                'event_timestamp' => now(),
                'created_by' => $user->id,
                'reason' => $data['reason'] ?? null,
                'corrects_stage_id' => $data['corrects_stage_id'] ?? null,
            ]);
            $updates = ['stage' => $stage->stage];
            if ($stage->stage === 'dispatched') {
                $updates['dispatched_at'] = now();
            } elseif ($stage->stage === 'arrived') {
                $updates['arrived_at'] = now();
            } elseif ($stage->stage === 'closed') {
                $updates['closed_at'] = now();
            }
            $shipment->update($updates);

            app(AuditLogger::class)->record(
                'cmt.shipment.transitioned',
                "Changed CMT shipment stage to {$stage->stage}.",
                $shipment->movementEvent,
                ['stage' => $stage->stage, 'reason' => $data['reason'] ?? null],
            );
        });

        return $this->success([
            'shipment_id' => $shipment->id,
            'stage' => $shipment->fresh()->stage,
        ]);
    }

    public function transfer(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.movements.create')) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'event_type' => ['required', 'in:inter_branch_transfer,status_location_transfer,float_reduction,write_off'],
            'event_date' => ['required', 'date'],
            'source_location_id' => ['nullable', 'integer', 'exists:cmt_locations,id'],
            'destination_location_id' => ['nullable', 'integer', 'exists:cmt_locations,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'document_reference_id' => ['nullable', 'integer', 'exists:cmt_document_references,id'],
            'reason' => ['required', 'string', 'max:2000'],
            'corrects_event_id' => ['nullable', 'integer', 'exists:cmt_movement_events,id'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.cylinder_type_id' => ['required', 'integer', 'exists:cmt_cylinder_types,id'],
            'lines.*.status' => ['required', 'in:full,empty,other'],
            'lines.*.condition_subtype' => ['nullable', 'in:none,reject,repair,quarantine'],
            'lines.*.quantity' => ['required', 'integer', 'min:1'],
        ]);
        if (($data['branch_id'] ?? null) !== null && ! $user->canAccessBranch((int) $data['branch_id'])) {
            return $this->forbidden();
        }
        if (($data['corrects_event_id'] ?? null) !== null) {
            $corrected = CmtMovementEvent::query()->findOrFail($data['corrects_event_id']);
            if ($corrected->branch_id !== null && ! $user->canAccessBranch((int) $corrected->branch_id)) {
                return $this->forbidden();
            }
        }

        $event = DB::transaction(function () use ($user, $data): CmtMovementEvent {
            $event = CmtMovementEvent::create([
                'event_key' => 'CMT-'.Str::upper(Str::replace('-', '-', $data['event_type']).'-'.Str::random(16)),
                'event_type' => $data['event_type'],
                'event_date' => $data['event_date'],
                'entry_timestamp' => now(),
                'document_reference_id' => $data['document_reference_id'] ?? null,
                'source_location_id' => $data['source_location_id'] ?? null,
                'destination_location_id' => $data['destination_location_id'] ?? null,
                'branch_id' => $data['branch_id'] ?? null,
                'created_by' => $user->id,
                'corrects_event_id' => $data['corrects_event_id'] ?? null,
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'reason' => $data['reason'],
            ]);
            foreach ($data['lines'] as $line) {
                CmtMovementLine::create([
                    'movement_event_id' => $event->id,
                    'cylinder_type_id' => $line['cylinder_type_id'],
                    'status' => $line['status'],
                    'condition_subtype' => $line['condition_subtype'] ?? 'none',
                    'quantity' => $line['quantity'],
                ]);
            }
            app(AuditLogger::class)->record(
                'cmt.movement.created',
                "Created CMT {$data['event_type']} movement.",
                $event,
                ['corrects_event_id' => $data['corrects_event_id'] ?? null],
            );

            return $event;
        });

        return $this->created(['id' => $event->id, 'event_type' => $event->event_type]);
    }

    public function discrepancies(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.discrepancies.view')) {
            return $this->forbidden();
        }
        $query = CmtDiscrepancy::query()->with('resolutions');
        if (! $user->canAccessAllBranches()) {
            $query->where(function ($q) use ($user): void {
                $q->whereNull('branch_id');
                $branchIds = $user->accessibleBranchIds();
                if ($branchIds !== []) {
                    $q->orWhereIn('branch_id', $branchIds);
                }
            });
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        return $this->success($query->latest()->paginate(30));
    }

    public function resolveDiscrepancy(Request $request, CmtDiscrepancy $discrepancy): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.discrepancies.manage')) {
            return $this->forbidden();
        }
        if ($discrepancy->branch_id !== null && ! $user->canAccessBranch((int) $discrepancy->branch_id)) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'resolved_quantity' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:2000'],
            'movement_event_id' => ['nullable', 'integer', 'exists:cmt_movement_events,id'],
        ]);

        $target = abs((int) ($discrepancy->reported_quantity ?? 0) - (int) ($discrepancy->expected_quantity ?? 0));
        $remaining = max(0, $target - (int) $discrepancy->resolved_quantity);
        if ($data['resolved_quantity'] > max(0, $remaining)) {
            throw ValidationException::withMessages([
                'resolved_quantity' => ['The resolution exceeds the remaining discrepancy quantity.'],
            ]);
        }

        DB::transaction(function () use ($user, $discrepancy, $data): void {
            CmtDiscrepancyResolution::create([
                'discrepancy_id' => $discrepancy->id,
                'movement_event_id' => $data['movement_event_id'] ?? null,
                'resolved_quantity' => $data['resolved_quantity'],
                'reason' => $data['reason'],
                'created_by' => $user->id,
            ]);
            $resolved = (int) $discrepancy->resolved_quantity + (int) $data['resolved_quantity'];
            $target = abs((int) ($discrepancy->reported_quantity ?? 0) - (int) ($discrepancy->expected_quantity ?? 0));
            $discrepancy->update([
                'resolved_quantity' => $resolved,
                'status' => $resolved >= $target ? 'resolved' : 'partially_resolved',
            ]);
            app(AuditLogger::class)->record(
                'cmt.discrepancy.resolved',
                'Recorded a CMT discrepancy resolution.',
                $discrepancy,
                ['resolved_quantity' => $data['resolved_quantity']],
            );
        });

        return $this->success($discrepancy->fresh()->load('resolutions'));
    }

    public function recordCount(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.counts.record')) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'location_id' => ['required', 'integer', 'exists:cmt_locations,id'],
            'cylinder_type_id' => ['required', 'integer', 'exists:cmt_cylinder_types,id'],
            'status' => ['required', 'in:full,empty,other'],
            'condition_subtype' => ['nullable', 'in:none,reject,repair,quarantine'],
            'counted_at' => ['required', 'date'],
            'counted_quantity' => ['required', 'integer', 'min:0'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);
        $location = CmtLocation::query()->findOrFail($data['location_id']);
        if ($location->branch_id !== null && ! $user->canAccessBranch((int) $location->branch_id)) {
            return $this->forbidden();
        }

        $derived = CmtMovementLine::query()
            ->where('cylinder_type_id', $data['cylinder_type_id'])
            ->where('status', $data['status'])
            ->where('condition_subtype', $data['condition_subtype'] ?? 'none')
            ->whereHas('event', function ($query) use ($location, $data): void {
                $query->where(function ($scope) use ($location): void {
                    $scope->where('source_location_id', $location->id)
                        ->orWhere('destination_location_id', $location->id);
                })->whereDate('event_date', '<=', $data['counted_at']);
            })
            ->with('event')
            ->get()
            ->reduce(function (int $total, CmtMovementLine $line) use ($location): int {
                $event = $line->event;
                $change = 0;

                if ((int) $event->destination_location_id === (int) $location->id) {
                    $change += $line->quantity;
                }
                if ((int) $event->source_location_id === (int) $location->id) {
                    $change -= $line->quantity;
                }

                return $total + $change;
            }, 0);

        $count = CmtPhysicalCount::create([
            ...$data,
            'derived_quantity' => $derived,
            'variance' => $data['counted_quantity'] - $derived,
            'created_by' => $user->id,
        ]);
        app(AuditLogger::class)->record('cmt.physical_count.recorded', 'Recorded a CMT physical count.', $count, [
            'derived_quantity' => $derived,
            'variance' => $count->variance,
        ]);

        return $this->created([
            'id' => $count->id,
            'counted_quantity' => $count->counted_quantity,
            'derived_quantity' => $count->derived_quantity,
            'variance' => $count->variance,
        ]);
    }

    public function linkPanelx(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.movements.create')) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'movement_line_id' => ['required', 'integer', 'exists:cmt_movement_lines,id'],
            'target_type' => ['required', 'in:purchase_receipt,delivery_order,purchase_order'],
            'target_id' => ['required', 'integer'],
            'allocated_quantity' => ['required', 'integer', 'min:1'],
        ]);
        $line = CmtMovementLine::query()->with('event')->findOrFail($data['movement_line_id']);
        if ($line->event->branch_id !== null && ! $user->canAccessBranch((int) $line->event->branch_id)) {
            return $this->forbidden();
        }
        $allocatedTarget = CmtPanelxLink::query()
            ->where('movement_line_id', $line->id)
            ->where('target_type', $data['target_type'])
            ->where('target_id', $data['target_id'])
            ->exists();
        if ($allocatedTarget) {
            throw ValidationException::withMessages([
                'target_id' => ['This CMT movement line is already linked to the selected PanelX record.'],
            ]);
        }
        $allocated = (int) CmtPanelxLink::query()
            ->where('movement_line_id', $line->id)
            ->sum('allocated_quantity');
        if ($allocated + $data['allocated_quantity'] > $line->quantity) {
            throw ValidationException::withMessages([
                'allocated_quantity' => ['The allocation exceeds the remaining movement-line quantity.'],
            ]);
        }

        $target = DeliveryOrder::query()->whereKey($data['target_id'])->first();
        if ($data['target_type'] === 'purchase_receipt') {
            if (! $target
                || $target->document_type !== 'do'
                || $target->order_type !== 'supplier') {
                throw ValidationException::withMessages([
                    'target_id' => ['The target is not an existing supplier purchase/receipt record.'],
                ]);
            }
        } elseif ($data['target_type'] === 'purchase_order') {
            if (! $target || $target->document_type !== 'po') {
                throw ValidationException::withMessages([
                    'target_id' => ['The target is not an existing active Purchase Order.'],
                ]);
            }
        } elseif (! $target || $target->document_type !== 'do') {
            throw ValidationException::withMessages([
                'target_id' => ['The target is not an existing legacy delivery record.'],
            ]);
        }

        $cylinderType = CmtCylinderType::query()->findOrFail($line->cylinder_type_id);
        $panelxType = $cylinderType->code === '5.5KG'
            ? '5.5kg'
            : ($cylinderType->code === '12KG' ? '12kg' : ($cylinderType->code === '50KG' ? '50kg' : null));
        if ($panelxType !== null && $target->cylinder_type !== $panelxType) {
            throw ValidationException::withMessages([
                'movement_line_id' => ['The CMT cylinder type does not match the PanelX record.'],
            ]);
        }

        $targetQuantity = (int) ($target->quantity_received ?? $target->quantity_ordered);
        $targetAllocated = (int) CmtPanelxLink::query()
            ->where('target_type', $data['target_type'])
            ->where('target_id', $target->id)
            ->sum('allocated_quantity');
        if ($targetAllocated + $data['allocated_quantity'] > $targetQuantity) {
            throw ValidationException::withMessages([
                'allocated_quantity' => ['The allocation exceeds the remaining quantity on the PanelX record.'],
            ]);
        }

        $link = CmtPanelxLink::create([
            ...$data,
            'created_by' => $user->id,
        ]);
        app(AuditLogger::class)->record(
            'cmt.panelx_link.created',
            'Linked a CMT movement line to a PanelX commercial record.',
            $link,
            ['target_type' => $data['target_type'], 'target_id' => $data['target_id']],
        );

        return $this->created([
            'id' => $link->id,
            'movement_line_id' => $link->movement_line_id,
            'target_type' => $link->target_type,
            'target_id' => $link->target_id,
            'allocated_quantity' => $link->allocated_quantity,
        ]);
    }
}
