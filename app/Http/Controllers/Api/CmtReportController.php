<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\CmtLocation;
use App\Models\CmtMovementEvent;
use App\Models\CmtMovementLine;
use App\Models\CmtShipment;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CmtReportController extends Controller
{
    use ApiResponse;

    public function balances(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.reports.view')) {
            return $this->forbidden();
        }

        $data = $request->validate([
            'as_of' => ['nullable', 'date'],
            'location_id' => ['nullable', 'integer', 'exists:cmt_locations,id'],
            'cylinder_type_id' => ['nullable', 'integer', 'exists:cmt_cylinder_types,id'],
            'status' => ['nullable', 'in:full,empty,other'],
        ]);
        $asOf = $data['as_of'] ?? now()->toDateString();
        $lines = CmtMovementLine::query()
            ->with(['event', 'cylinderType'])
            ->whereHas('event', fn ($query) => $query->whereDate('event_date', '<=', $asOf))
            ->when(! empty($data['location_id']), fn ($query) => $query->whereHas('event', fn ($event) => $event
                ->where('source_location_id', $data['location_id'])
                ->orWhere('destination_location_id', $data['location_id'])))
            ->when(! empty($data['cylinder_type_id']), fn ($query) => $query->where('cylinder_type_id', $data['cylinder_type_id']))
            ->when(! empty($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->get();

        $balances = [];
        foreach ($lines as $line) {
            $event = $line->event;
            $locationIds = array_values(array_unique(array_filter([
                $event->source_location_id,
                $event->destination_location_id,
            ])));

            foreach ($locationIds as $locationId) {
                if (! empty($data['location_id']) && (int) $locationId !== (int) $data['location_id']) {
                    continue;
                }
                $location = CmtLocation::query()->find($locationId);
                if (! $this->canViewLocation($user, $location)) {
                    continue;
                }

                $change = 0;
                if ((int) $event->destination_location_id === (int) $locationId) {
                    $change += $line->quantity;
                }
                if ((int) $event->source_location_id === (int) $locationId) {
                    $change -= $line->quantity;
                }

                $key = implode(':', [$locationId, $line->cylinder_type_id, $line->status, $line->condition_subtype]);
                $balances[$key]['location_id'] = $locationId;
                $balances[$key]['location'] = $location?->name;
                $balances[$key]['cylinder_type_id'] = $line->cylinder_type_id;
                $balances[$key]['cylinder_type'] = $line->cylinderType?->code;
                $balances[$key]['status'] = $line->status;
                $balances[$key]['condition_subtype'] = $line->condition_subtype;
                $balances[$key]['quantity'] = ($balances[$key]['quantity'] ?? 0) + $change;
            }
        }

        return $this->success([
            'as_of' => $asOf,
            'balances' => array_values($balances),
        ]);
    }

    public function float(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.reports.view')) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'as_of' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'cylinder_type_id' => ['nullable', 'integer', 'exists:cmt_cylinder_types,id'],
        ]);
        $asOf = $data['as_of'] ?? now()->toDateString();
        $query = CmtMovementLine::query()
            ->with(['event', 'cylinderType'])
            ->whereHas('event', function ($event) use ($asOf): void {
                $event->whereDate('event_date', '<=', $asOf)
                    ->whereIn('event_type', ['deployment', 'inter_branch_transfer', 'float_reduction']);
            })
            ->when(! empty($data['cylinder_type_id']), fn ($query) => $query->where('cylinder_type_id', $data['cylinder_type_id']))
            ->get();

        $results = [];
        foreach ($query as $line) {
            $event = $line->event;
            $sourceLocation = $event->source_location_id ? CmtLocation::query()->find($event->source_location_id) : null;
            $destinationLocation = $event->destination_location_id ? CmtLocation::query()->find($event->destination_location_id) : null;

            $branchIds = collect([$sourceLocation?->branch_id, $destinationLocation?->branch_id, $event->branch_id])
                ->filter()
                ->unique();
            foreach ($branchIds as $branchId) {
                if (! $user->canAccessBranch((int) $branchId)) {
                    continue;
                }
                if (! empty($data['branch_id']) && (int) $branchId !== (int) $data['branch_id']) {
                    continue;
                }

                $change = 0;
                if ($event->event_type === 'float_reduction') {
                    $change = -$line->quantity;
                } elseif ($event->event_type === 'deployment') {
                    if ((int) $destinationLocation?->branch_id === (int) $branchId) {
                        $change = $line->quantity;
                    }
                } elseif ($event->event_type === 'inter_branch_transfer') {
                    if ((int) $sourceLocation?->branch_id === (int) $branchId) {
                        $change -= $line->quantity;
                    }
                    if ((int) $destinationLocation?->branch_id === (int) $branchId) {
                        $change += $line->quantity;
                    }
                }

                $key = $branchId.':'.$line->cylinder_type_id;
                $results[$key]['branch_id'] = (int) $branchId;
                $results[$key]['cylinder_type_id'] = $line->cylinder_type_id;
                $results[$key]['cylinder_type'] = $line->cylinderType?->code;
                $results[$key]['float_quantity'] = ($results[$key]['float_quantity'] ?? 0) + $change;
            }
        }

        return $this->success([
            'as_of' => $asOf,
            'branches' => array_values($results),
        ]);
    }

    public function exchangeGaps(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.reports.view')) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'as_of' => ['nullable', 'date'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'cylinder_type_id' => ['nullable', 'integer', 'exists:cmt_cylinder_types,id'],
        ]);
        $asOf = $data['as_of'] ?? now()->toDateString();

        $events = CmtMovementEvent::query()
            ->with(['lines.cylinderType'])
            ->whereDate('event_date', '<=', $asOf)
            ->whereIn('event_type', ['exchange_full_dispatch', 'exchange_empty_return'])
            ->when(! empty($data['branch_id']), fn ($query) => $query->where('branch_id', $data['branch_id']))
            ->get();

        $gaps = [];
        foreach ($events as $event) {
            if ($event->branch_id !== null && ! $user->canAccessBranch((int) $event->branch_id)) {
                continue;
            }
            foreach ($event->lines as $line) {
                if (! empty($data['cylinder_type_id']) && (int) $line->cylinder_type_id !== (int) $data['cylinder_type_id']) {
                    continue;
                }
                $key = $event->branch_id.':'.$line->cylinder_type_id;
                $gaps[$key]['branch_id'] = $event->branch_id;
                $gaps[$key]['cylinder_type_id'] = $line->cylinder_type_id;
                $gaps[$key]['cylinder_type'] = $line->cylinderType?->code;
                $gaps[$key]['fulls_shipped'] = $gaps[$key]['fulls_shipped'] ?? 0;
                $gaps[$key]['empties_returned'] = $gaps[$key]['empties_returned'] ?? 0;

                if ($event->event_type === 'exchange_full_dispatch') {
                    $gaps[$key]['fulls_shipped'] += $line->quantity;
                } else {
                    $gaps[$key]['empties_returned'] += $line->quantity;
                }
            }
        }
        foreach ($gaps as &$gap) {
            $gap['exchange_gap'] = $gap['fulls_shipped'] - $gap['empties_returned'];
        }
        unset($gap);

        return $this->success([
            'as_of' => $asOf,
            'exchange_gaps' => array_values($gaps),
        ]);
    }

    public function unsourcedStock(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.reports.view')) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'from' => ['nullable', 'date'],
            'until' => ['nullable', 'date'],
        ]);

        $events = CmtMovementEvent::query()
            ->with(['lines.cylinderType'])
            ->whereNotNull('warning')
            ->when(! empty($data['branch_id']), fn ($query) => $query->where('branch_id', $data['branch_id']))
            ->when(! empty($data['from']), fn ($query) => $query->whereDate('event_date', '>=', $data['from']))
            ->when(! empty($data['until']), fn ($query) => $query->whereDate('event_date', '<=', $data['until']))
            ->orderByDesc('event_date')
            ->get();

        $items = $events
            ->filter(fn (CmtMovementEvent $event) => $event->branch_id === null
                || $user->canAccessBranch((int) $event->branch_id))
            ->filter(fn (CmtMovementEvent $event) => collect($event->warning)->contains(fn ($warning) => ($warning['class'] ?? null) === 'no_recorded_source'))
            ->map(fn (CmtMovementEvent $event) => [
                'event_id' => $event->id,
                'event_date' => $event->event_date?->toDateString(),
                'document_reference_id' => $event->document_reference_id,
                'branch_id' => $event->branch_id,
                'warning' => $event->warning,
            ])
            ->values();

        return $this->success(['items' => $items]);
    }

    public function overdueShipments(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.reports.view')) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ]);
        $days = (int) ($data['days'] ?? 30);

        $shipments = CmtShipment::query()
            ->with('movementEvent')
            ->whereIn('stage', ['dispatched', 'arrived'])
            ->where(function ($query) use ($days): void {
                $query->where(function ($dispatched) use ($days): void {
                    $dispatched->where('stage', 'dispatched')
                        ->where('dispatched_at', '<=', now()->subDays($days));
                })->orWhere(function ($arrived) use ($days): void {
                    $arrived->where('stage', 'arrived')
                        ->where('arrived_at', '<=', now()->subDays($days));
                });
            })
            ->get()
            ->filter(function (CmtShipment $shipment) use ($user, $data): bool {
                $branchId = $shipment->movementEvent?->branch_id;
                if ($branchId !== null && ! $user->canAccessBranch((int) $branchId)) {
                    return false;
                }

                return empty($data['branch_id']) || (int) $branchId === (int) $data['branch_id'];
            })
            ->map(fn (CmtShipment $shipment) => [
                'shipment_id' => $shipment->id,
                'branch_id' => $shipment->movementEvent?->branch_id,
                'stage' => $shipment->stage,
                'dispatched_at' => $shipment->dispatched_at?->toDateTimeString(),
                'arrived_at' => $shipment->arrived_at?->toDateTimeString(),
            ])
            ->values();

        return $this->success([
            'threshold_days' => $days,
            'items' => $shipments,
        ]);
    }

    private function canViewLocation(User $user, ?CmtLocation $location): bool
    {
        return $location === null
            || $location->branch_id === null
            || $user->canAccessBranch((int) $location->branch_id);
    }
}
