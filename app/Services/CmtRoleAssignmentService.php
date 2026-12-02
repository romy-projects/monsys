<?php

namespace App\Services;

use App\Models\CmtRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CmtRoleAssignmentService
{
    public function assign(User $user, ?CmtRole $role): void
    {
        DB::transaction(function () use ($user, $role): void {
            $oldRole = $user->cmtRole()?->name;
            $newRoleName = $role?->name;

            if ($role === null) {
                $user->cmtRoles()->detach();
            } else {
                $user->cmtRoles()->sync([$role->id]);
            }

            app(AuditLogger::class)->record(
                'cmt.role_changed',
                'Changed the user CMT role.',
                $user,
                [
                    'old_cmt_role' => $oldRole,
                    'new_cmt_role' => $newRoleName,
                ],
            );
        });
    }
}
