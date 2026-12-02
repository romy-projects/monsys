<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cmt_cylinder_types')) {
            Schema::create('cmt_cylinder_types', function (Blueprint $table) {
                $table->id();
                $table->string('code', 20)->unique();
                $table->string('name', 100);
                $table->decimal('weight_kg', 8, 2)->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('cmt_locations')) {
            Schema::create('cmt_locations', function (Blueprint $table) {
                $table->id();
                $table->string('code', 30)->unique();
                $table->string('name', 100);
                $table->enum('kind', ['sum', 'branch', 'pertamina', 'repair', 'quarantine', 'transit', 'other'])->default('other');
                $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('cmt_carriers')) {
            Schema::create('cmt_carriers', function (Blueprint $table) {
                $table->id();
                $table->string('code', 30)->unique();
                $table->string('name', 100);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('cmt_document_references')) {
            Schema::create('cmt_document_references', function (Blueprint $table) {
                $table->id();
                $table->string('normalized_document_id', 255);
                $table->string('display_document_id', 255);
                $table->enum('verification_state', ['unverified', 'verified'])->default('unverified');
                $table->string('source_system', 50)->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['normalized_document_id', 'verification_state'], 'cmt_doc_normalized_state_idx');
            });
        }

        if (! Schema::hasTable('cmt_movement_events')) {
            Schema::create('cmt_movement_events', function (Blueprint $table) {
                $table->id();
                $table->string('event_key', 100)->unique();
                $table->enum('event_type', [
                    'purchase_receipt', 'deployment', 'exchange_empty_return',
                    'exchange_full_dispatch', 'pertamina_empty_send', 'pertamina_full_return',
                    'inter_branch_transfer', 'status_location_transfer', 'float_reduction',
                    'write_off', 'backfill', 'correction', 'shipment_arrival',
                ]);
                $table->date('event_date');
                $table->timestamp('entry_timestamp');
                $table->foreignId('document_reference_id')->nullable()->constrained('cmt_document_references')->nullOnDelete();
                $table->foreignId('source_location_id')->nullable()->constrained('cmt_locations')->nullOnDelete();
                $table->foreignId('destination_location_id')->nullable()->constrained('cmt_locations')->nullOnDelete();
                $table->foreignId('carrier_id')->nullable()->constrained('cmt_carriers')->nullOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('corrects_event_id')->nullable()->constrained('cmt_movement_events')->restrictOnDelete();
                $table->string('idempotency_key', 100)->nullable()->unique();
                $table->text('reason')->nullable();
                $table->json('warning')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->index(['event_type', 'event_date'], 'cmt_events_type_date_idx');
                $table->index(['branch_id', 'event_date'], 'cmt_events_branch_date_idx');
            });
        }

        if (! Schema::hasTable('cmt_movement_lines')) {
            Schema::create('cmt_movement_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('movement_event_id')->constrained('cmt_movement_events')->cascadeOnDelete();
                $table->foreignId('cylinder_type_id')->constrained('cmt_cylinder_types')->restrictOnDelete();
                $table->enum('status', ['full', 'empty', 'other']);
                $table->enum('condition_subtype', ['none', 'reject', 'repair', 'quarantine'])->default('none');
                $table->integer('quantity')->unsigned();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->index(['cylinder_type_id', 'status', 'condition_subtype'], 'cmt_lines_type_status_idx');
            });
        }

        if (! Schema::hasTable('cmt_exchange_cycles')) {
            Schema::create('cmt_exchange_cycles', function (Blueprint $table) {
                $table->id();
                $table->foreignId('branch_id')->constrained()->restrictOnDelete();
                $table->foreignId('cylinder_type_id')->constrained('cmt_cylinder_types')->restrictOnDelete();
                $table->foreignId('empty_return_event_id')->nullable()->constrained('cmt_movement_events')->nullOnDelete();
                $table->foreignId('full_dispatch_event_id')->nullable()->constrained('cmt_movement_events')->nullOnDelete();
                $table->enum('cycle_type', ['exchange', 'deployment_override'])->default('exchange');
                $table->integer('empties_quantity')->default(0);
                $table->integer('fulls_quantity')->default(0);
                $table->json('warning')->nullable();
                $table->text('override_reason')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['branch_id', 'cylinder_type_id'], 'cmt_cycles_branch_type_idx');
            });
        }

        if (! Schema::hasTable('cmt_shipments')) {
            Schema::create('cmt_shipments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('movement_event_id')->constrained('cmt_movement_events')->cascadeOnDelete();
                $table->foreignId('document_reference_id')->nullable()->constrained('cmt_document_references')->nullOnDelete();
                $table->foreignId('carrier_id')->nullable()->constrained('cmt_carriers')->nullOnDelete();
                $table->foreignId('source_location_id')->constrained('cmt_locations')->restrictOnDelete();
                $table->foreignId('destination_location_id')->constrained('cmt_locations')->restrictOnDelete();
                $table->enum('stage', ['draft', 'dispatched', 'arrived', 'closed', 'cancelled'])->default('draft');
                $table->boolean('overdue')->default(false);
                $table->timestamp('dispatched_at')->nullable();
                $table->timestamp('arrived_at')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->timestamps();

                $table->index(['stage', 'overdue']);
            });
        }

        if (! Schema::hasTable('cmt_shipment_stages')) {
            Schema::create('cmt_shipment_stages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('shipment_id')->constrained('cmt_shipments')->cascadeOnDelete();
                $table->enum('stage', ['draft', 'dispatched', 'arrived', 'closed', 'cancelled']);
                $table->timestamp('event_timestamp');
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->text('reason')->nullable();
                $table->foreignId('corrects_stage_id')->nullable()->constrained('cmt_shipment_stages')->restrictOnDelete();
                $table->timestamps();

                $table->index(['shipment_id', 'event_timestamp'], 'cmt_stage_shipment_time_idx');
            });
        }

        if (! Schema::hasTable('cmt_discrepancies')) {
            Schema::create('cmt_discrepancies', function (Blueprint $table) {
                $table->id();
                $table->enum('kind', ['exchange_gap', 'missing_quantity', 'unexpected_quantity', 'status_mismatch', 'partial_arrival', 'other']);
                $table->enum('status', ['open', 'partially_resolved', 'resolved', 'void'])->default('open');
                $table->foreignId('document_reference_id')->nullable()->constrained('cmt_document_references')->nullOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('cylinder_type_id')->nullable()->constrained('cmt_cylinder_types')->nullOnDelete();
                $table->integer('expected_quantity')->nullable();
                $table->integer('reported_quantity')->nullable();
                $table->integer('resolved_quantity')->default(0);
                $table->text('comments')->nullable();
                $table->text('evidence_reference')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['status', 'kind']);
            });
        }

        if (! Schema::hasTable('cmt_discrepancy_resolutions')) {
            Schema::create('cmt_discrepancy_resolutions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('discrepancy_id')->constrained('cmt_discrepancies')->cascadeOnDelete();
                $table->foreignId('movement_event_id')->nullable()->constrained('cmt_movement_events')->nullOnDelete();
                $table->integer('resolved_quantity');
                $table->text('reason');
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['discrepancy_id', 'movement_event_id'], 'cmt_resolution_disc_event_idx');
            });
        }

        if (! Schema::hasTable('cmt_physical_counts')) {
            Schema::create('cmt_physical_counts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('location_id')->constrained('cmt_locations')->restrictOnDelete();
                $table->foreignId('cylinder_type_id')->constrained('cmt_cylinder_types')->restrictOnDelete();
                $table->enum('status', ['full', 'empty', 'other']);
                $table->enum('condition_subtype', ['none', 'reject', 'repair', 'quarantine'])->default('none');
                $table->timestamp('counted_at');
                $table->integer('counted_quantity')->unsigned();
                $table->integer('derived_quantity')->nullable();
                $table->integer('variance')->nullable();
                $table->text('reason')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['location_id', 'cylinder_type_id', 'counted_at'], 'cmt_count_location_type_time_idx');
            });
        }

        if (! Schema::hasTable('cmt_panelx_links')) {
            Schema::create('cmt_panelx_links', function (Blueprint $table) {
                $table->id();
                $table->foreignId('movement_line_id')->constrained('cmt_movement_lines')->restrictOnDelete();
                $table->enum('target_type', ['purchase_receipt', 'delivery_order', 'purchase_order']);
                $table->unsignedBigInteger('target_id');
                $table->integer('allocated_quantity');
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['movement_line_id', 'target_type', 'target_id'], 'cmt_link_line_target_unique');
                $table->index(['target_type', 'target_id'], 'cmt_link_target_idx');
            });
        }

        foreach ([
            ['code' => '5.5KG', 'name' => '5.5 kg', 'weight_kg' => 5.5],
            ['code' => '12KG', 'name' => '12 kg', 'weight_kg' => 12],
            ['code' => '50KG', 'name' => '50 kg', 'weight_kg' => 50],
        ] as $type) {
            DB::table('cmt_cylinder_types')->updateOrInsert(
                ['code' => $type['code']],
                [
                    'name' => $type['name'],
                    'weight_kg' => $type['weight_kg'],
                    'is_active' => true,
                    'updated_at' => now(),
                    'created_at' => now(),
                ],
            );
        }

        DB::table('cmt_locations')->updateOrInsert(
            ['code' => 'SUM-HQ'],
            [
                'name' => 'SUM Headquarters',
                'kind' => 'sum',
                'branch_id' => null,
                'is_active' => true,
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('cmt_panelx_links');
        Schema::dropIfExists('cmt_physical_counts');
        Schema::dropIfExists('cmt_discrepancy_resolutions');
        Schema::dropIfExists('cmt_discrepancies');
        Schema::dropIfExists('cmt_shipment_stages');
        Schema::dropIfExists('cmt_shipments');
        Schema::dropIfExists('cmt_exchange_cycles');
        Schema::dropIfExists('cmt_movement_lines');
        Schema::dropIfExists('cmt_movement_events');
        Schema::dropIfExists('cmt_document_references');
        Schema::dropIfExists('cmt_carriers');
        Schema::dropIfExists('cmt_locations');
        Schema::dropIfExists('cmt_cylinder_types');
    }
};
