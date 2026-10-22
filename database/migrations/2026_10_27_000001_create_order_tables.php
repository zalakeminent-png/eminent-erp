<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Order Sheet (from OrderFlow): orders and their line items, lots and packing
 * list, comments, documents, dispatches and raw material requests.
 *
 * People are referenced by user id when known and always by name as well,
 * because history imported from OrderFlow has names but no ERP users.
 * Lots, packing lists and export details keep OrderFlow's JSON shape; they
 * refer to order lines by line_key (OrderFlow's item id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('sales_company_id')->nullable()->constrained('sales_companies')->restrictOnDelete();
            $table->string('order_no', 60)->unique();
            $table->date('order_date');
            $table->string('order_type', 10); // Domestic | Export
            $table->string('status', 30)->index();
            $table->string('released_by', 150)->nullable();
            $table->timestamp('released_at')->nullable();
            $table->foreignId('factory_id')->nullable()->constrained('factories')->nullOnDelete();
            $table->string('factory_name', 255)->nullable();
            $table->date('ready_date')->nullable();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('customer_name', 255);
            $table->string('customer_display_name', 255)->nullable();
            $table->text('bill_to')->nullable();
            $table->string('project_site_name', 255)->nullable();
            $table->text('ship_to')->nullable();
            $table->string('po_no', 100)->nullable();
            $table->date('po_date')->nullable();
            $table->string('pi_no', 100)->nullable();
            $table->date('pi_date')->nullable();
            $table->string('quotation_no', 100)->nullable();
            $table->date('quotation_date')->nullable();
            $table->json('invoice_nos')->nullable();
            $table->text('comments_from_factory')->nullable();
            $table->date('dispatch_date')->nullable();
            $table->string('lr_no', 100)->nullable();
            $table->string('pod', 255)->nullable();
            $table->json('lots')->nullable();
            $table->json('packing_list')->nullable();
            $table->json('export_details')->nullable();
            $table->json('dispatch_summary')->nullable();
            $table->timestamp('documents_updated_at')->nullable();
            $table->uuid('legacy_uuid')->nullable()->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'order_date']);
            $table->index('sales_company_id');
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('line_key', 100);
            $table->unsignedSmallInteger('position')->default(0);
            $table->foreignId('sku_id')->nullable()->constrained('skus')->nullOnDelete();
            $table->string('product_code', 100);
            $table->text('description')->nullable();
            $table->string('material', 120)->nullable();
            $table->decimal('quantity', 16, 3);
            $table->string('unit', 20)->nullable();
            $table->text('special_remarks')->nullable();
            $table->boolean('primer_required')->default(false);
            $table->decimal('primer_qty', 16, 3)->nullable();
            $table->timestamps();

            $table->unique(['order_id', 'line_key']);
        });

        Schema::create('order_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name', 150);
            $table->string('user_role', 60)->nullable();
            $table->string('thread', 30); // admin_to_factory | factory_to_admin
            $table->text('message');
            $table->uuid('legacy_uuid')->nullable()->unique();
            $table->timestamps();

            $table->index(['order_id', 'created_at']);
        });

        Schema::create('order_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('path');
            $table->string('original_name', 255);
            $table->string('mime_type', 120)->nullable();
            $table->string('extension', 10)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('uploaded_by_name', 150)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('updated_by_name', 150)->nullable();
            $table->uuid('legacy_uuid')->nullable()->unique();
            $table->timestamps();
        });

        Schema::create('dispatches', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('dispatch_no')->unique();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('kind', 10); // partial | full
            $table->string('status', 20)->index(); // Pending Approval | Approved | Rejected | Delivered | Withdrawn
            $table->boolean('is_legacy')->default(false);
            $table->string('transporter_name', 255)->nullable();
            $table->string('transporter_contact', 50)->nullable();
            $table->date('proposed_dispatch_date')->nullable();
            $table->text('remarks')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('submitted_by_name', 150)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->date('approved_dispatch_date')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('approved_by_name', 150)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('rejected_by_name', 150)->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->string('document_type', 20)->nullable();
            $table->string('document_number', 100)->nullable();
            $table->date('document_date')->nullable();
            $table->string('other_document_description', 255)->nullable();
            $table->string('eway_bill_no', 50)->nullable();
            $table->string('lr_number', 100)->nullable();
            $table->date('lr_date')->nullable();
            $table->date('delivered_date')->nullable();
            $table->foreignId('delivered_recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('delivered_recorded_by_name', 150)->nullable();
            $table->timestamp('delivered_recorded_at')->nullable();
            $table->uuid('legacy_uuid')->nullable()->unique();
            $table->timestamps();
        });

        Schema::create('dispatch_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dispatch_id')->constrained('dispatches')->cascadeOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained('order_items')->nullOnDelete();
            $table->string('line_key', 100);
            $table->string('lot_key', 100)->nullable();
            $table->unsignedInteger('lot_number')->nullable();
            $table->string('product_code', 100);
            $table->text('description')->nullable();
            $table->string('unit', 30)->nullable();
            $table->decimal('quantity', 16, 3);
        });

        Schema::create('dispatch_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dispatch_id')->constrained('dispatches')->cascadeOnDelete();
            $table->string('action', 30);
            $table->text('description');
            $table->json('changes')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name', 150);
            $table->string('actor_role', 60)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('raw_material_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('request_no')->unique();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('requested_by_name', 150);
            $table->json('entries'); // [{id, material, specification, quantity, unit}]
            $table->text('remarks')->nullable();
            $table->string('status', 20)->default('Pending')->index(); // Pending | Ordered | Received | Cancelled
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancelled_by_name', 150)->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->uuid('legacy_uuid')->nullable()->unique();
            $table->timestamps();
        });

        Schema::create('raw_material_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->unique()->constrained('raw_material_requests')->cascadeOnDelete();
            $table->boolean('no_details_required')->default(false);
            $table->date('expected_arrival_date');
            $table->string('vendor_name', 255)->nullable();
            $table->string('vendor_contact', 50)->nullable();
            $table->string('transporter_name', 255)->nullable();
            $table->string('transporter_contact', 50)->nullable();
            $table->string('freight_payment_type', 20)->nullable();
            $table->foreignId('ordered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('ordered_by_name', 150)->nullable();
            $table->timestamp('ordered_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('updated_by_name', 150)->nullable();
            $table->uuid('legacy_uuid')->nullable()->unique();
            $table->timestamps();
        });

        Schema::create('raw_material_request_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('request_id')->constrained('raw_material_requests')->cascadeOnDelete();
            $table->string('action', 40);
            $table->text('description');
            $table->json('changes')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name', 150);
            $table->string('actor_role', 60)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        foreach (['raw_material_request_events', 'raw_material_orders', 'raw_material_requests', 'dispatch_events', 'dispatch_items',
            'dispatches', 'order_documents', 'order_comments', 'order_items', 'orders'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
