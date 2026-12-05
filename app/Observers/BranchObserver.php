<?php

namespace App\Observers;

use App\Models\Branch;
use App\Services\CmtBranchLocationSync;

class BranchObserver
{
    public function deleting(Branch $branch): void
    {
        app(CmtBranchLocationSync::class)->deactivate($branch);
    }

    public function saved(Branch $branch): void
    {
        app(CmtBranchLocationSync::class)->sync($branch);
    }

    public function restored(Branch $branch): void
    {
        app(CmtBranchLocationSync::class)->sync($branch);
    }

    public function deleted(Branch $branch): void
    {
        app(CmtBranchLocationSync::class)->sync($branch);
    }
}
