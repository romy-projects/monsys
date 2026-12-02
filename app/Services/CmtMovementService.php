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

class CmtMovementService
{
    public function createPurchaseReceipt(User $actor, array $data): CmtMovementEvent
    {
        return $this->createMovement($actor, 'purchase_receipt', null, $data);
    }

    public function createDeployment(User $actor, int $branchId, array $data): CmtMovementEvent
    {
        return $this->createMovement($actor, 'deployment', $branchId, $data);
    }

    private function createMovement(User $actor, string $eventType, ?int $branchId, array $data): CmtMovementEvent
    {
        $idempotencyKey = $data['idempotency_key'] ?? null;
        if ($idempotencyKey !== null) {
            $existing = CmtMovementEvent::query()
                ->where('idempotency_key', $idempotencyKey)
                ->with('lines')
                ->first();
            if ($existing !== null) {
                $existing->setAttribute('metadata', array_merge(
                    $existing->metadata ?? [],
                    ['idempotent_replay' => true],
                ));

                return $existing;
            }
        }

        $documentReference = $this->resolveDocumentReference($actor, $data);

        $sumLocationId = CmtLocation::query()
            ->where('kind', 'sum')
            ->where('is_active', true)
            ->value('id');
        if ($sumLocationId === null) {
            throw ValidationException::withMessages([
                'location' => ['A SUM location must be configured before movements can be recorded.'],
            ]);
        }

        $sourceLocationId = $eventType === 'purchase_receipt'
            ? null
            : (int) $sumLocationId;
        $destinationLocationId = $eventType === 'purchase_receipt'
            ? (int) ($data['receiving_location_id'] ?? $sumLocationId)
            : (int) ($data['destination_location_id'] ?? CmtLocation::query()->firstOrCreate(
                ['branch_id' => $branchId, 'kind' => 'branch'],
                [
                    'code' => 'CMT-B-'.$branchId,
                    'name' => 'CMT Branch '.$branchId,
                    'is_active' => true,
                ],
            )->id);

        $likelyDuplicate = $this->likelyDuplicate(
            $eventType,
            $branchId,
            $documentReference,
            $data['lines'],
        );
        if ($likelyDuplicate && blank($data['duplicate_reason'] ?? null)) {
            throw ValidationException::withMessages([
                'duplicate_reason' => ['A likely duplicate movement matches this Document ID and line details; provide an audit reason to create it.'],
            ]);
        }

        return DB::transaction(function () use (
            $actor,
            $eventType,
            $branchId,
            $data,
            $documentReference,
            $sourceLocationId,
            $destinationLocationId,
            $idempotencyKey,
            $likelyDuplicate,
        ): CmtMovementEvent {
            $event = CmtMovementEvent::create([
                'event_key' => 'CMT-'.$eventType.'-'.Str::upper(Str::random(16)),
                'event_type' => $eventType,
                'event_date' => $data['event_date'],
                'entry_timestamp' => now(),
                'document_reference_id' => $documentReference?->id,
                'source_location_id' => $sourceLocationId,
                'destination_location_id' => $destinationLocationId,
                'carrier_id' => $data['carrier_id'] ?? null,
                'branch_id' => $branchId,
                'created_by' => $actor->id,
                'idempotency_key' => $idempotencyKey,
                'reason' => $data['reason'] ?? null,
                'warning' => $data['warning'] ?? null,
                'metadata' => [
                    'supplier_name' => $data['supplier_name'] ?? null,
                    'panelx_purchase_receipt_id' => $data['panelx_purchase_receipt_id'] ?? null,
                    'duplicate_reason' => $data['duplicate_reason'] ?? null,
                    'likely_duplicate' => $likelyDuplicate,
                ],
            ]);

            foreach ($data['lines'] as $line) {
                CmtMovementLine::create([
                    'movement_event_id' => $event->id,
                    'cylinder_type_id' => $line['cylinder_type_id'],
                    'status' => 'full',
                    'condition_subtype' => 'none',
                    'quantity' => $line['quantity'],
                    'metadata' => $line['metadata'] ?? null,
                ]);
            }

            if ($eventType === 'deployment' && ! empty($data['warning_override'])) {
                foreach ($data['lines'] as $line) {
                    CmtExchangeCycle::create([
                        'branch_id' => $branchId,
                        'cylinder_type_id' => $line['cylinder_type_id'],
                        'full_dispatch_event_id' => $event->id,
                        'cycle_type' => 'deployment_override',
                        'empties_quantity' => 0,
                        'fulls_quantity' => $line['quantity'],
                        'warning' => $data['warning_override'],
                        'override_reason' => $data['warning_override']['reason'] ?? ($data['reason'] ?? null),
                        'created_by' => $actor->id,
                    ]);
                }
            }

            app(AuditLogger::class)->record(
                'cmt.movement.created',
                'Created a CMT '.$eventType.' movement.',
                $event,
                [
                    'event_type' => $eventType,
                    'event_date' => $data['event_date'],
                    'branch_id' => $branchId,
                    'document_reference_id' => $documentReference?->id,
                    'idempotency_key' => $idempotencyKey,
                    'likely_duplicate' => $likelyDuplicate,
                ],
            );

            return $event;
        });
    }

    private function resolveDocumentReference(User $actor, array $data): ?CmtDocumentReference
    {
        if (! empty($data['document_reference_id'])) {
            $reference = CmtDocumentReference::query()
                ->findOrFail((int) $data['document_reference_id']);
            if ($reference->created_by !== null && $reference->created_by !== $actor->id) {
                // Any authenticated CMT user may reference an existing record only
                // after the caller's authorization checks; record visibility is
                // controlled by branch scope on movement lookup.
            }

            return $reference;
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

    private function likelyDuplicate(
        string $eventType,
        ?int $branchId,
        ?CmtDocumentReference $documentReference,
        array $lines,
    ): bool {
        if ($documentReference === null) {
            return false;
        }

        $matches = CmtMovementEvent::query()
            ->where('document_reference_id', $documentReference->id)
            ->where('event_type', $eventType)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->whereHas('lines', function ($query) use ($lines): void {
                foreach ($lines as $line) {
                    $query->orWhere(function ($lineQuery) use ($line): void {
                        $lineQuery
                            ->where('cylinder_type_id', $line['cylinder_type_id'])
                            ->where('quantity', $line['quantity'])
                            ->where('status', 'full');
                    });
                }
            })
            ->exists();

        return $matches;
    }
}
