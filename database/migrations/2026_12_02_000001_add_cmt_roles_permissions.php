<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cmt_roles', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('label');
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('cmt_role_user', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cmt_role_id')->constrained('cmt_roles')->cascadeOnDelete();
            $table->primary(['user_id', 'cmt_role_id']);
        });

        Schema::create('cmt_permission_role', function (Blueprint $table) {
            $table->foreignId('permission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cmt_role_id')->constrained('cmt_roles')->cascadeOnDelete();
            $table->primary(['permission_id', 'cmt_role_id']);
        });

        $now = now();
        $adminId = DB::table('cmt_roles')->insertGetId([
            'name' => 'cmt_admin',
            'label' => 'CMT Admin',
            'description' => 'Enters and manages CMT movements and operational records.',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $superAdminId = DB::table('cmt_roles')->insertGetId([
            'name' => 'cmt_super_admin',
            'label' => 'CMT SuperAdmin',
            'description' => 'Manages CMT users, masters, reviews, and all CMT operations.',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $permissions = [
            'cmt.movements.view' => 'View CMT movements',
            'cmt.movements.create' => 'Create CMT movements',
            'cmt.movements.correct' => 'Correct CMT movements',
            'cmt.shipments.transition' => 'Transition CMT shipments',
            'cmt.document_references.view' => 'View CMT document references',
            'cmt.document_references.create' => 'Create CMT document references',
            'cmt.reports.view' => 'View CMT reports',
            'cmt.counts.record' => 'Record CMT physical counts',
            'cmt.discrepancies.view' => 'View CMT discrepancies',
            'cmt.discrepancies.manage' => 'Manage CMT discrepancies',
            'cmt.master_data.view' => 'View CMT master data',
            'cmt.master_data.manage' => 'Manage CMT master data',
            'cmt.users.manage' => 'Manage CMT users',
            'cmt.audit.view' => 'View CMT audit history',
        ];

        $permissionIds = [];
        $sortOrder = 700;
        foreach ($permissions as $key => $label) {
            $permissionIds[$key] = DB::table('permissions')->insertGetId([
                'key' => $key,
                'label' => $label,
                'category' => 'Cylinder Movement Tracking',
                'description' => null,
                'sort_order' => $sortOrder++,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $adminKeys = [
            'cmt.movements.view',
            'cmt.movements.create',
            'cmt.movements.correct',
            'cmt.shipments.transition',
            'cmt.document_references.view',
            'cmt.document_references.create',
            'cmt.reports.view',
            'cmt.counts.record',
            'cmt.discrepancies.view',
            'cmt.discrepancies.manage',
            'cmt.master_data.view',
            'cmt.audit.view',
        ];

        foreach ($adminKeys as $key) {
            DB::table('cmt_permission_role')->insert([
                'permission_id' => $permissionIds[$key],
                'cmt_role_id' => $adminId,
            ]);
        }

        foreach ($permissionIds as $permissionId) {
            DB::table('cmt_permission_role')->insert([
                'permission_id' => $permissionId,
                'cmt_role_id' => $superAdminId,
            ]);
        }
    }

    public function down(): void
    {
        $keys = [
            'cmt.movements.view', 'cmt.movements.create', 'cmt.movements.correct',
            'cmt.shipments.transition', 'cmt.document_references.view',
            'cmt.document_references.create', 'cmt.reports.view', 'cmt.counts.record',
            'cmt.discrepancies.view', 'cmt.discrepancies.manage', 'cmt.master_data.view',
            'cmt.master_data.manage', 'cmt.users.manage', 'cmt.audit.view',
        ];

        $permissionIds = DB::table('permissions')->whereIn('key', $keys)->pluck('id');
        DB::table('cmt_permission_role')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();
        Schema::dropIfExists('cmt_permission_role');
        Schema::dropIfExists('cmt_role_user');
        Schema::dropIfExists('cmt_roles');
    }
};
