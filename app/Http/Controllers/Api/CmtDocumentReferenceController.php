<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\CmtDocumentReference;
use App\Models\CmtMovementEvent;
use App\Models\CmtMovementLine;
use App\Models\DeliveryOrder;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CmtDocumentReferenceController extends Controller
{
    use ApiResponse;

    public function lookup(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.document_references.view')) {
            return $this->forbidden();
        }

        $data = $request->validate([
            'document_id' => ['required', 'string', 'max:255'],
        ]);
        $normalized = $this->normalizeDocumentId($data['document_id']);

        $references = CmtDocumentReference::query()
            ->where('normalized_document_id', $normalized)
            ->with(['movements.lines.cylinderType'])
            ->get();

        $cmtMatches = $references
            ->map(fn (CmtDocumentReference $reference) => [
                'system' => 'cmt',
                'document_reference_id' => $reference->id,
                'document_id' => $reference->display_document_id,
                'verification_state' => $reference->verification_state,
                'event_id' => null,
                'event_type' => null,
                'event_date' => null,
                'branch_id' => null,
                'status' => null,
                'lines' => [],
                'already_linked' => false,
            ])
            ->concat($references->flatMap(function (CmtDocumentReference $reference) use ($user): array {
                return $reference->movements
                    ->filter(fn (CmtMovementEvent $event) => $event->branch_id === null
                        || $user->canAccessBranch((int) $event->branch_id))
                    ->map(fn (CmtMovementEvent $event) => [
                        'system' => 'cmt',
                        'document_reference_id' => $reference->id,
                        'document_id' => $reference->display_document_id,
                        'verification_state' => $reference->verification_state,
                        'event_id' => $event->id,
                        'event_type' => $event->event_type,
                        'event_date' => $event->event_date?->toDateString(),
                        'branch_id' => $event->branch_id,
                        'status' => $event->metadata['status'] ?? null,
                        'lines' => $event->lines->map(fn (CmtMovementLine $line) => [
                            'cylinder_type' => $line->cylinderType?->code,
                            'status' => $line->status,
                            'condition_subtype' => $line->condition_subtype,
                            'quantity' => $line->quantity,
                        ])->values(),
                        'already_linked' => $event->lines()->whereHas('panelxLinks')->exists(),
                    ])
                    ->values()
                    ->all();
            }))
            ->values();

        $poMatches = collect();
        if ($user->hasPermission('purchase_orders.view')) {
            $poMatches = DeliveryOrder::query()
                ->purchaseOrders()
                ->whereNotIn('status', ['cancelled', 'void'])
                ->where(function ($query) use ($normalized): void {
                    $query->whereRaw("UPPER(REPLACE(REPLACE(REPLACE(COALESCE(po_number, ''), ' ', ''), '-', ''), '/', '')) = ?", [$normalized])
                        ->orWhereRaw("UPPER(REPLACE(REPLACE(REPLACE(COALESCE(do_number, ''), ' ', ''), '-', ''), '/', '')) = ?", [$normalized]);
                })
                ->get()
                ->filter(fn (DeliveryOrder $po) => $po->origin_branch_id === null
                    || $po->destination_branch_id === null
                    || $user->canAccessBranch((int) $po->origin_branch_id)
                    || $user->canAccessBranch((int) $po->destination_branch_id))
                ->map(fn (DeliveryOrder $po) => [
                    'system' => 'panelx',
                    'target_type' => 'purchase_order',
                    'target_id' => $po->id,
                    'document_id' => $po->po_number ?: $po->do_number,
                    'status' => $po->status,
                    'branch_id' => $po->destination_branch_id ?? $po->origin_branch_id,
                    'cylinder_type' => $po->cylinder_type,
                    'quantity' => $po->quantity_received ?? $po->quantity_ordered,
                ])
                ->values();
        }

        $matches = $cmtMatches->concat($poMatches);

        return $this->success([
            'normalized_document_id' => $normalized,
            'matches' => $matches,
            'possible_duplicate' => $matches->isNotEmpty(),
            'requires_duplicate_reason' => $matches->isNotEmpty(),
        ]);
    }

    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.document_references.create')) {
            return $this->forbidden();
        }

        $data = $request->validate([
            'document_id' => ['required', 'string', 'max:255'],
            'verification_state' => ['nullable', Rule::in(['unverified', 'verified'])],
            'source_system' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string'],
            'duplicate_reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $normalized = $this->normalizeDocumentId($data['document_id']);

        $likelyDuplicate = CmtDocumentReference::query()
            ->where('normalized_document_id', $normalized)
            ->exists();

        if ($likelyDuplicate && blank($data['duplicate_reason'] ?? null)) {
            throw ValidationException::withMessages([
                'duplicate_reason' => ['A reason is required when creating an additional record for a matching Document ID.'],
            ]);
        }

        $reference = DB::transaction(function () use ($data, $normalized, $user): CmtDocumentReference {
            return CmtDocumentReference::create([
                'normalized_document_id' => $normalized,
                'display_document_id' => trim($data['document_id']),
                'verification_state' => $data['verification_state'] ?? 'unverified',
                'source_system' => $data['source_system'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $user->id,
            ]);
        });

        $audit->record(
            'cmt.document_reference.created',
            'Created a CMT document reference.',
            $reference,
            [
                'document_id' => $reference->display_document_id,
                'verification_state' => $reference->verification_state,
                'likely_duplicate' => $likelyDuplicate,
                'duplicate_reason' => $data['duplicate_reason'] ?? null,
            ],
        );

        return $this->created([
            'id' => $reference->id,
            'document_id' => $reference->display_document_id,
            'normalized_document_id' => $reference->normalized_document_id,
            'verification_state' => $reference->verification_state,
            'likely_duplicate' => $likelyDuplicate,
        ]);
    }

    public function panelxReferences(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.document_references.view')) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'target_type' => ['required', 'in:purchase_receipt,delivery_order,purchase_order'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'cylinder_type' => ['nullable', 'in:3kg,5.5kg,12kg,50kg'],
            'document_id' => ['nullable', 'string', 'max:100'],
        ]);
        if (! empty($data['branch_id']) && ! $user->canAccessBranch((int) $data['branch_id'])) {
            return $this->forbidden();
        }

        $query = DeliveryOrder::query()->with(['originBranch', 'destinationBranch']);
        if ($data['target_type'] === 'purchase_receipt') {
            $query->where('document_type', 'do')
                ->where('order_type', 'supplier');
        } elseif ($data['target_type'] === 'purchase_order') {
            $query->where('document_type', 'po');
        } else {
            $query->where('document_type', 'do');
        }

        if (! empty($data['branch_id'])) {
            $query->where(function ($q) use ($data): void {
                $q->where('origin_branch_id', $data['branch_id'])
                    ->orWhere('destination_branch_id', $data['branch_id']);
            });
        } elseif (! $user->canAccessAllBranches()) {
            $branchIds = $user->accessibleBranchIds();
            $query->where(function ($q) use ($branchIds): void {
                $q->whereIn('origin_branch_id', $branchIds)
                    ->orWhereIn('destination_branch_id', $branchIds);
            });
        }
        if (! empty($data['cylinder_type'])) {
            $query->where('cylinder_type', $data['cylinder_type']);
        }
        if (! empty($data['document_id'])) {
            $query->where(function ($q) use ($data): void {
                $q->where('do_number', 'like', '%'.$data['document_id'].'%')
                    ->orWhere('po_number', 'like', '%'.$data['document_id'].'%');
            });
        }

        $items = $query->orderByDesc('order_date')->limit(100)->get()
            ->map(fn (DeliveryOrder $target) => [
                'target_type' => $data['target_type'],
                'target_id' => $target->id,
                'document_id' => $target->po_number ?: $target->do_number,
                'status' => $target->status,
                'cylinder_type' => $target->cylinder_type,
                'ordered_quantity' => (int) $target->quantity_ordered,
                'received_quantity' => $target->quantity_received === null ? null : (int) $target->quantity_received,
                'branch_id' => $target->destination_branch_id ?? $target->origin_branch_id,
                'supplier_name' => $target->supplier_name,
            ])
            ->values();

        return $this->success(['items' => $items]);
    }

    public function panelxPrefill(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.document_references.view')) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'movement_line_id' => ['required', 'integer', 'exists:cmt_movement_lines,id'],
        ]);
        $line = CmtMovementLine::query()
            ->with(['event.documentReference', 'event', 'cylinderType'])
            ->findOrFail($data['movement_line_id']);
        $event = $line->event;

        if ($event->branch_id !== null && ! $user->canAccessBranch((int) $event->branch_id)) {
            return $this->forbidden();
        }
        $allocated = (int) $line->panelxLinks()->sum('allocated_quantity');
        $panelxCylinderType = match ($line->cylinderType?->code) {
            '5.5KG' => '5.5kg',
            '12KG' => '12kg',
            '50KG' => '50kg',
            default => null,
        };

        return $this->success([
            'movement_line_id' => $line->id,
            'read_only' => [
                'cylinder_type' => $panelxCylinderType,
                'quantity' => $line->quantity,
                'remaining_quantity' => max(0, $line->quantity - $allocated),
                'document_id' => $event->documentReference?->display_document_id,
                'branch_id' => $event->branch_id,
                'event_date' => $event->event_date?->toDateString(),
                'source_location_id' => $event->source_location_id,
                'destination_location_id' => $event->destination_location_id,
            ],
            'panelx_managed' => [
                'item',
                'price',
                'tax',
                'accounting',
                'transaction_price_snapshot',
            ],
        ]);
    }

    private function normalizeDocumentId(string $documentId): string
    {
        $upper = Str::upper(trim($documentId));

        return preg_replace('/[^A-Z0-9]/', '', $upper) ?? '';
    }
}
