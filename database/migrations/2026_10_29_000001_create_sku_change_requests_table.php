<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Product (SKU) changes proposed by people who may not edit the SKU Master
 * directly. They stay pending until someone with skus.approve reviews them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sku_change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('sku_id')->nullable()->constrained('skus')->nullOnDelete();
            $table->string('type', 10); // create | update
            $table->string('sku_code', 60); // code shown in lists, kept even if the SKU is later deleted
            $table->json('before')->nullable(); // values at the time of the request (update only)
            $table->json('changes'); // proposed values
            $table->string('status', 12)->default('pending')->index(); // pending | approved | rejected | cancelled
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sku_change_requests');
    }
};
