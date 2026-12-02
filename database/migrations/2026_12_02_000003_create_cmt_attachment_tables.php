<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cmt_attachments')) {
            return;
        }

        Schema::create('cmt_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_reference_id')->nullable()->constrained('cmt_document_references')->cascadeOnDelete();
            $table->foreignId('movement_event_id')->nullable()->constrained('cmt_movement_events')->cascadeOnDelete();
            $table->string('original_name', 255);
            $table->string('stored_name', 255);
            $table->string('disk', 20)->default('local');
            $table->string('path', 500);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['document_reference_id', 'movement_event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cmt_attachments');
    }
};
