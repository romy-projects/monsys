<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Http\Traits\ApiResponse;
use App\Models\CmtRole;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CmtAccessController extends Controller
{
    use ApiResponse;

    public function updateRole(Request $request, User $user, AuditLogger $audit): JsonResponse
    {
        $actor = $request->user();

        if (! $actor->hasCmtPermission('cmt.users.manage')) {
            return $this->forbidden();
        }

        $data = $request->validate([
            'cmt_role' => [
                'nullable',
                'string',
                Rule::exists('cmt_roles', 'name')->where(fn ($query) => $query->where('is_active', true)),
            ],
        ]);

        $oldRole = $user->cmtRole()?->name;
        $newRoleName = $data['cmt_role'] ?? null;

        $role = $newRoleName === null
            ? null
            : CmtRole::query()->where('name', $newRoleName)->where('is_active', true)->firstOrFail();

        if ($role === null) {
            $user->cmtRoles()->detach();
        } else {
            $user->cmtRoles()->sync([$role->id]);
        }

        $audit->record(
            'cmt.role_changed',
            'Changed the user CMT role.',
            $user,
            [
                'old_cmt_role' => $oldRole,
                'new_cmt_role' => $newRoleName,
            ],
        );

        return $this->success(
            new UserResource($user->fresh()->load('branch')),
            'CMT role updated.',
        );
    }
}
