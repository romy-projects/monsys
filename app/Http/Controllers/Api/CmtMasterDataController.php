<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\CmtCarrier;
use App\Models\CmtCylinderType;
use App\Models\CmtLocation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CmtMasterDataController extends Controller
{
    use ApiResponse;

    public function cylinderTypes(Request $request): JsonResponse
    {
        if (! $request->user()->hasCmtPermission('cmt.master_data.view')) {
            return $this->forbidden();
        }

        return $this->success(
            CmtCylinderType::query()->where('is_active', true)->orderBy('name')->get()
        );
    }

    public function locations(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasCmtPermission('cmt.master_data.view')) {
            return $this->forbidden();
        }

        $query = CmtLocation::query()->with('branch')->where('is_active', true);

        if (! $user->canAccessAllBranches()) {
            $branchIds = $user->accessibleBranchIds();
            $query->where(function ($q) use ($branchIds): void {
                $q->whereNull('branch_id')->where('kind', '!=', 'branch');
                if ($branchIds !== []) {
                    $q->orWhereIn('branch_id', $branchIds);
                }
            });
        }

        return $this->success($query->orderBy('name')->get());
    }

    public function carriers(Request $request): JsonResponse
    {
        if (! $request->user()->hasCmtPermission('cmt.master_data.view')) {
            return $this->forbidden();
        }

        return $this->success(
            CmtCarrier::query()->where('is_active', true)->orderBy('name')->get()
        );
    }
}
