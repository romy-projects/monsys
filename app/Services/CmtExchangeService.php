<?php

namespace App\Services;

use App\Models\CmtDocumentReference;
use App\Models\CmtExchangeCycle;
use App\Models\CmtLocation;
use App\Models\CmtMovementEvent;
use App\Models\CmtMovementLine;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CmtExchangeService
{
    public function recordEmptyReturn(User $actor, int $branchId, array $data): CmtMovementEvent
    {
        $existing = $this->replay($data['idempotency_key'] ?? null);
        if ($existing !== null) {
            return $existing;
        }

        $documentReference = $this->resolveDocumentReference($actor, $data);
        $branchLocation = $this->branchLocation($branchId);
        $sumLocation = CmtLocation::query()->where('kind', 'sum')->where('is_active', true)->firstOrFail();

        $this->rejectLikelyDuplicate(
            'exchange_empty_return',
            $branchId,
            $documentReference,
            $data['lines'],
            $data['duplicate_reason'] ?? null,
        );

        return DB::transaction(function () use ($actor, $branchId, $data, $documentReference, $branchLocation, $sumLocation): CmtMovementEvent {
            $event = CmtMovementEvent::create([
                'event_key' => 'CMT-exchange-empty-'.Str::upper(Str::random(16)),
                'event_type' => 'exchange_empty_return',
                'event_date' => $data['event_date'],
                'entry_timestamp' => now(),
                'document_reference_id' => $documentReference?->id,
                'source_location_id' => $branchLocation->id,
                'destination_location_id' => $sumLocation->id,
                'carrier_id' => $data['carrier_id'] ?? null,
                'branch_id' => $branchId,
                'created_by' => $actor->id,
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'reason' => $data['reason'] ?? null,
                'metadata' => [
                    'duplicate_reason' => $data['duplicate_reason'] ?? null,
                ],
            ]);

            foreach ($data['lines'] as $line) {
                CmtMovementLine::create([
                    'movement_event_id' => $event->id,
                    'cylinder_type_id' => $line['cylinder_type_id'],
                    'status' => 'empty',
                    'condition_subtype' => 'none',
                    'quantity' => $line['quantity'],
                ]);

                CmtExchangeCycle::create([
                    'branch_id' => $branchId,
                    'cylinder_type_id' => $line['cylinder_type_id'],
                    'empty_return_event_id' => $event->id,
                    'cycle_type' => 'exchange',
                    'empties_quantity' => $line['quantity'],
                    'fulls_quantity' => 0,
                    'created_by' => $actor->id,
                ]);
            }

            app(AuditLogger::class)->record(
                'cmt.exchange.empty_returned',
                'Recorded empty cylinders returned to SUM.',
                $event,
                ['branch_id' => $branchId, 'document_reference_id' => $documentReference?->id],
            );

            return $event;
        });
    }

    public function dispatchFulls(User $actor, int $branchId, array $data): CmtMovementEvent
    {
        $existing = $this->replay($data['idempotency_key'] ?? null);
        if ($existing !== null) {
            return $existing;
        }

        $documentReference = $this->resolveDocumentReference($actor, $data);
        $branchLocation = $this->branchLocation($branchId);
        $sumLocation = CmtLocation::query()->where('kind', 'sum')->where('is_active', true)->firstOrFail();

        $warnings = [];
        foreach ($data['lines'] as $line) {
            $empties = $this->recordedEmpties($branchId, (int) $line['cylinder_type_id']);
            $matchedFulls = $this->recordedExchangeFulls($branchId, (int) $line['cylinder_type_id']);

            if ((int) $line['quantity'] > max(0, $empties - $matchedFulls)) {
                $warnings[] = [
                    'class' => 'empties_not_yet_received',
                    'severity' => 'warning',
                    'cylinder_type_id' => (int) $line['cylinder_type_id'],
                    'requested_quantity' => (int) $line['quantity'],
                    'available_empties' => max(0, $empties - $matchedFulls),
                ];
            }

            $available = $this->sumSourceFullStock((int) $line['cylinder_type_id']);
            if ((int) $line['quantity'] > $available) {
                $warnings[] = [
                    'class' => 'no_recorded_source',
                    'severity' => 'critical',
                    'cylinder_type_id' => (int) $line['cylinder_type_id'],
                    'requested_quantity' => (int) $line['quantity'],
                    'available_full_stock' => $available,
                ];
            }
        }

        if ($warnings !== [] && blank($data['override_reason'] ?? null)) {
            throw ValidationException::withMessages([
                'override_reason' => ['An Admin reason is required to dispatch full cylinders while exchange warnings apply.'],
            ]);
        }

        $this->rejectLikelyDuplicate(
            $warnings === [] ? 'exchange_full_dispatch' : 'deployment',
            $branchId,
            $documentReference,
            $data['lines'],
            $data['duplicate_reason'] ?? null,
        );

        $eventType = $warnings === [] ? 'exchange_full_dispatch' : 'deployment';

        return DB::transaction(function () use (
            $actor,
            $branchId,
            $data,
            $documentReference,
            $branchLocation,
            $sumLocation,
            $warnings,
            $eventType,
        ): CmtMovementEvent {
            $event = CmtMovementEvent::create([
                'event_key' => 'CMT-full-dispatch-'.Str::upper(Str::random(16)),
                'event_type' => $eventType,
                'event_date' => $data['event_date'],
                'entry_timestamp' => now(),
                'document_reference_id' => $documentReference?->id,
                'source_location_id' => $sumLocation->id,
                'destination_location_id' => $branchLocation->id,
                'carrier_id' => $data['carrier_id'] ?? null,
                'branch_id' => $branchId,
                'created_by' => $actor->id,
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'reason' => $data['override_reason'] ?? null,
                'warning' => $warnings === [] ? null : $warnings,
                'metadata' => [
                    'warning_override' => $warnings !== [],
                    'duplicate_reason' => $data['duplicate_reason'] ?? null,
                ],
            ]);

            foreach ($data['lines'] as $line) {
                CmtMovementLine::create([
                    'movement_event_id' => $event->id,
                    'cylinder_type_id' => $line['cylinder_type_id'],
                    'status' => 'full',
                    'condition_subtype' => 'none',
                    'quantity' => $line['quantity'],
                ]);

                $cycle = CmtExchangeCycle::query()
                    ->where('branch_id', $branchId)
                    ->where('cylinder_type_id', $line['cylinder_type_id'])
                    ->whereNull('full_dispatch_event_id')
                    ->latest('id')
                    ->first();

                if ($warnings === [] && $cycle !== null) {
                    $cycle->update([
                        'full_dispatch_event_id' => $event->id,
                        'fulls_quantity' => $line['quantity'],
                    ]);
                } else {
                    CmtExchangeCycle::create([
                        'branch_id' => $branchId,
                        'cylinder_type_id' => $line['cylinder_type_id'],
                        'full_dispatch_event_id' => $warnings === [] ? $event->id : null,
                        'cycle_type' => $warnings === [] ? 'exchange' : 'deployment_override',
                        'empties_quantity' => 0,
                        'fulls_quantity' => $line['quantity'],
                        'warning' => $warnings === [] ? null : $warnings,
                        'override_reason' => $warnings === [] ? null : ($data['override_reason'] ?? null),
                        'created_by' => $actor->id,
                    ]);
                }
            }

            app(AuditLogger::class)->record(
                $warnings === [] ? 'cmt.exchange.full_dispatched' : 'cmt.exchange.full_dispatched_override',
                $warnings === [] ? 'Dispatched full cylinders through an exchange cycle.' : 'Dispatched full cylinders as a deployment override.',
                $event,
                [
                    'branch_id' => $branchId,
                    'document_reference_id' => $documentReference?->id,
                    'warnings' => $warnings,
                    'override_reason' => $data['override_reason'] ?? null,
                ],
            );

            return $event;
        });
    }

    private function replay(?string $idempotencyKey): ?CmtMovementEvent
    {
        if ($idempotencyKey === null) {
            return null;
        }

        $existing = CmtMovementEvent::query()
            ->where('idempotency_key', $idempotencyKey)
            ->with('lines')
            ->first();
        if ($existing !== null) {
            $existing->setAttribute('metadata', array_merge(
                $existing->metadata ?? [],
                ['idempotent_replay' => true],
            ));
        }

        return $existing;
    }

    private function resolveDocumentReference(User $actor, array $data): ?CmtDocumentReference
    {
        if (! empty($data['document_reference_id'])) {
            return CmtDocumentReference::query()->findOrFail((int) $data['document_reference_id']);
        }
        if (empty($data['document_id'])) {
            return null;
        }

        $normalized = preg_replace('/[^A-Z0-9]/', '', Str::upper(trim((string) $data['document_id']))) ?? '';

        return CmtDocumentReference::query()->firstOrCreate(
            ['normalized_document_id' => $normalized],
            [
                'display_document_id' => trim((string) $data['document_id']),
                'verification_state' => $data['verification_state'] ?? 'unverified',
                'source_system' => $data['source_system'] ?? null,
                'created_by' => $actor->id,
            ],
        );
    }

    private function branchLocation(int $branchId): CmtLocation
    {
        return CmtLocation::query()->firstOrCreate(
            ['branch_id' => $branchId, 'kind' => 'branch'],
            [
                'code' => 'CMT-B-'.$branchId,
                'name' => 'CMT Branch '.$branchId,
                'is_active' => true,
            ],
        );
    }

    private function recordedEmpties(int $branchId, int $cylinderTypeId): int
    {
        return (int) CmtMovementLine::query()
            ->where('status', 'empty')
            ->where('cylinder_type_id', $cylinderTypeId)
            ->whereHas('event', fn ($query) => $query
                ->where('event_type', 'exchange_empty_return')
                ->where('branch_id', $branchId))
            ->sum('quantity');
    }

    private function recordedExchangeFulls(int $branchId, int $cylinderTypeId): int
    {
        return (int) CmtMovementLine::query()
            ->where('status', 'full')
            ->where('cylinder_type_id', $cylinderTypeId)
            ->whereHas('event', fn ($query) => $query
                ->whereIn('event_type', ['exchange_full_dispatch'])
                ->where('branch_id', $branchId))
            ->sum('quantity');
    }

    private function sumSourceFullStock(int $cylinderTypeId): int
    {
        $origin = (int) CmtMovementLine::query()
            ->where('status', 'full')
            ->where('cylinder_type_id', $cylinderTypeId)
            ->whereHas('event', fn ($query) => $query
                ->whereIn('event_type', ['purchase_receipt', 'pertamina_full_return']))
            ->sum('quantity');

        $outgoing = (int) CmtMovementLine::query()
            ->where('status', 'full')
            ->where('cylinder_type_id', $cylinderTypeId)
            ->whereHas('event', fn ($query) => $query
                ->whereIn('event_type', ['deployment', 'exchange_full_dispatch']))
            ->sum('quantity');

        return max(0, $origin - $outgoing);
    }

    private function rejectLikelyDuplicate(
        string $eventType,
        int $branchId,
        ?CmtDocumentReference $documentReference,
        array $lines,
        ?string $duplicateReason,
    ): void {
        if ($documentReference === null) {
            return;
        }

        $duplicate = CmtMovementEvent::query()
            ->where('document_reference_id', $documentReference->id)
            ->where('event_type', $eventType)
            ->where('branch_id', $branchId)
            ->whereHas('lines', function ($query) use ($lines): void {
                foreach ($lines as $line) {
                    $query->orWhere(function ($lineQuery) use ($line): void {
                        $lineQuery
                            ->where('cylinder_type_id', $line['cylinder_type_id'])
                            ->where('quantity', $line['quantity'])
                            ->whereIn('status', ['full', 'empty']);
                    });
                }
            })
            ->exists();

        if ($duplicate && blank($duplicateReason)) {
            throw ValidationException::withMessages([
                'duplicate_reason' => ['A likely duplicate exchange movement matches this Document ID and line details.'],
            ]);
        }
    }
}
