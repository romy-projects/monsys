<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\CmtLocation;
use Illuminate\Support\Facades\DB;

/** One-way projection of PanelX branches into CMT physical locations. */
class CmtBranchLocationSync
{
    public function sync(Branch $branch): CmtLocation
    {
        return DB::transaction(function () use ($branch): CmtLocation {
            $location = CmtLocation::query()
                ->where('branch_id', $branch->id)
                ->where('kind', 'branch')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($location === null) {
                $location = new CmtLocation([
                    'code' => 'BR-'.$branch->id,
                    'kind' => 'branch',
                    'branch_id' => $branch->id,
                ]);
            }

            $location->name = $branch->name;
            $location->is_active = $branch->status === 'active' && ! $branch->trashed();
            $location->save();

            return $location;
        });
    }

    public function deactivate(Branch $branch): void
    {
        CmtLocation::query()
            ->where('branch_id', $branch->id)
            ->where('kind', 'branch')
            ->update(['is_active' => false, 'updated_at' => now()]);
    }
}
