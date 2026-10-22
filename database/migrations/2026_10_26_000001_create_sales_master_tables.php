<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sales masters brought over from OrderFlow: selling companies (the legal
 * entities that issue orders, each with its own order-number prefix),
 * customers with their documents, and product images and drawings on SKUs.
 *
 * legacy_uuid keeps the OrderFlow id of imported rows so the data import can
 * be re-run safely and later modules (orders, dispatch) can resolve links.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_companies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('name', 255);
            $table->string('prefix', 30);
            $table->string('gstin', 15)->nullable();
            $table->text('address')->nullable();
            $table->string('email', 255)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('logo_path')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->uuid('legacy_uuid')->nullable()->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'prefix']);
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('sales_company_id')->nullable()->constrained('sales_companies')->restrictOnDelete();
            $table->string('type', 10)->default('domestic')->index(); // domestic | export
            $table->string('name', 255);
            $table->text('address')->nullable();
            $table->string('gstin', 15)->nullable()->index();
            $table->string('pan', 10)->nullable();
            $table->string('vat_no', 60)->nullable();
            $table->string('state_code', 2)->nullable();
            $table->string('state', 100)->nullable();
            $table->string('city', 100)->nullable()->index();
            $table->string('country', 100)->nullable();
            $table->string('contact_person', 150)->nullable();
            $table->string('phone', 60)->nullable();
            $table->string('email', 255)->nullable();
            $table->string('payment_terms', 255)->nullable();
            $table->string('category', 60)->nullable();
            $table->string('category_other', 120)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->uuid('legacy_uuid')->nullable()->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'name']);
        });

        Schema::create('customer_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('type', 60);
            $table->string('label', 150)->nullable();
            $table->string('file_name', 255);
            $table->string('path');
            $table->string('mime_type', 120)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->uuid('legacy_uuid')->nullable()->unique();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('uploaded_by_name', 150)->nullable(); // imported history: OrderFlow stored names
            $table->timestamps();
        });

        Schema::table('skus', function (Blueprint $table) {
            $table->foreignId('sales_company_id')->nullable()->after('company_id')->constrained('sales_companies')->nullOnDelete();
            $table->string('image_path')->nullable()->after('reorder_level');
            $table->uuid('legacy_uuid')->nullable()->unique()->after('image_path');
        });

        Schema::create('sku_drawings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sku_id')->constrained('skus')->cascadeOnDelete();
            $table->string('revision', 30);
            $table->string('file_name', 255);
            $table->string('path');
            $table->string('mime_type', 120)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->uuid('legacy_uuid')->nullable()->unique();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('uploaded_by_name', 150)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sku_drawings');
        Schema::table('skus', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sales_company_id');
            $table->dropUnique(['legacy_uuid']);
            $table->dropColumn(['image_path', 'legacy_uuid']);
        });
        Schema::dropIfExists('customer_documents');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('sales_companies');
    }
};
