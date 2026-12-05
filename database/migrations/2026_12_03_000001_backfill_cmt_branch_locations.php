<?php

use App\Models\Branch;
use App\Models\CmtLocation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;

return new class extends Migration
{
    public function up(): void
    {
        Branch::withTrashed()->orderBy('id')->each(function (Branch $branch): void {
            $location = CmtLocation::query()
                ->where('branch_id', $branch->id)
                ->where('kind', 'branch')
                ->orderBy('id')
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

            try {
                $location->save();
            } catch (QueryException $exception) {
                // Keep the deployment explicit instead of assigning a duplicate
                // code if a legacy/custom location already uses BR-{branch id}.
                if ($location->exists || ! str_contains($exception->getMessage(), 'unique')) {
                    throw $exception;
                }

                $location->code = 'BR-'.$branch->id.'-'.substr(sha1($branch->code), 0, 6);
                $location->save();
            }
        });
    }

    public function down(): void
    {
        // Branch locations may have acquired movement history after this
        // projection was created; rolling back must not delete those records.
    }
};
