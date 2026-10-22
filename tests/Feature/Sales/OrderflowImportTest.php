<?php

namespace Tests\Feature\Sales;

use App\Models\ActivityLog;
use App\Models\Orders\Dispatch;
use App\Models\Orders\Order;
use App\Models\Orders\OrderComment;
use App\Models\Orders\OrderItem;
use App\Models\Orders\RawMaterialRequest;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesCompany;
use App\Models\Stock\Sku;
use App\Models\Stock\SkuDrawing;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** erp:import-orderflow against a small OrderFlow-shaped source database. */
class OrderflowImportTest extends TestCase
{
    private const EO = '6c3ab86a-d886-4a4a-8337-ef6603d57ed6';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.orderflow' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        config(['services.orderflow.files_url' => 'https://old.test']);
        DB::purge('orderflow');
        $this->createSource();
        Storage::fake('public');
        Storage::fake('local');
    }

    private function createSource(): void
    {
        $s = Schema::connection('orderflow');
        $s->create('companies', function (Blueprint $t) {
            $t->string('id');
            $t->string('name');
            $t->string('prefix');
            foreach (['gst_no', 'address', 'email', 'phone', 'logo_url'] as $c) {
                $t->text($c)->nullable();
            }
            $t->boolean('active');
            $t->timestamps();
        });
        $s->create('customers', function (Blueprint $t) {
            $t->string('id');
            $t->string('company_id')->nullable();
            $t->string('name');
            foreach (['address', 'phone', 'email', 'gst_no', 'vat_no', 'pan_no', 'state_code', 'state', 'city', 'contact_person', 'type', 'country',
                'payment_terms', 'category', 'category_other', 'created_by', 'last_modified_by', 'last_modified_at'] as $c) {
                $t->text($c)->nullable();
            }
            $t->timestamps();
        });
        $s->create('customer_documents', function (Blueprint $t) {
            $t->string('id');
            $t->string('customer_id');
            foreach (['type', 'label', 'file_name', 'file_url', 'mime_type', 'uploaded_at', 'uploaded_by'] as $c) {
                $t->text($c)->nullable();
            }
            $t->timestamps();
        });
        $s->create('products', function (Blueprint $t) {
            $t->string('id');
            $t->string('company_id')->nullable();
            foreach (['code', 'description', 'material', 'default_unit', 'image_url'] as $c) {
                $t->text($c)->nullable();
            }
            $t->timestamps();
        });
        $s->create('product_drawings', function (Blueprint $t) {
            $t->string('id');
            $t->string('product_id');
            foreach (['file_name', 'file_url', 'revision_number', 'uploaded_at', 'uploaded_by', 'last_modified_at', 'last_modified_by'] as $c) {
                $t->text($c)->nullable();
            }
            $t->timestamps();
        });

        $text = fn (Blueprint $t, array $cols) => array_map(fn ($c) => $t->text($c)->nullable(), $cols);
        $s->create('orders', function (Blueprint $t) use ($text) {
            $t->string('id');
            $text($t, ['company_id', 'order_no', 'order_date', 'released_by', 'factory_id', 'factory_name', 'order_type', 'status', 'ready_date', 'customer_name',
                'customer_display_name', 'bill_to', 'project_site_name', 'ship_to', 'po_no', 'po_date', 'pi_no', 'pi_date', 'invoice_nos', 'comments_from_factory',
                'dispatch_date', 'lr_no', 'pod', 'quotation_no', 'quotation_date', 'items', 'lots', 'packing_list', 'export_details', 'raw_material_requests',
                'dispatch_summary', 'documents_updated_at', 'released_at']);
            $t->timestamps();
        });
        $s->create('order_comments', function (Blueprint $t) use ($text) {
            $t->string('id');
            $text($t, ['order_id', 'company_id', 'user_id', 'user_name', 'user_role', 'message', 'thread']);
            $t->timestamps();
        });
        $s->create('order_documents', function (Blueprint $t) use ($text) {
            $t->string('id');
            $text($t, ['order_id', 'name', 'file_path', 'original_name', 'mime_type', 'extension', 'size', 'uploaded_by_name', 'updated_by_name']);
            $t->timestamps();
        });
        $s->create('dispatches', function (Blueprint $t) use ($text) {
            $t->string('id');
            $t->integer('dispatch_no');
            $text($t, ['order_id', 'company_id', 'kind', 'status', 'is_legacy', 'transporter_name', 'transporter_contact', 'proposed_dispatch_date', 'remarks',
                'submitted_by_name', 'submitted_at', 'approved_dispatch_date', 'approved_by_name', 'approved_at', 'rejected_by_name', 'rejected_at', 'rejection_reason',
                'document_type', 'document_number', 'document_date', 'other_document_description', 'eway_bill_no', 'lr_number', 'lr_date', 'delivered_date',
                'delivered_recorded_by_name', 'delivered_recorded_at']);
            $t->timestamps();
        });
        $s->create('dispatch_items', function (Blueprint $t) use ($text) {
            $t->id();
            $text($t, ['dispatch_id', 'order_item_id', 'lot_id', 'lot_number', 'product_code', 'description', 'unit', 'quantity']);
        });
        $s->create('dispatch_events', function (Blueprint $t) use ($text) {
            $t->id();
            $text($t, ['dispatch_id', 'action', 'description', 'changes', 'actor_name', 'actor_role', 'created_at']);
        });
        $s->create('raw_material_requests', function (Blueprint $t) use ($text) {
            $t->string('id');
            $t->integer('request_no');
            $text($t, ['order_id', 'company_id', 'requested_by_name', 'entries', 'remarks', 'status', 'cancelled_at', 'cancelled_by_name', 'cancellation_reason']);
            $t->timestamps();
        });
        $s->create('raw_material_orders', function (Blueprint $t) use ($text) {
            $t->string('id');
            $text($t, ['request_id', 'no_details_required', 'expected_arrival_date', 'vendor_name', 'vendor_contact', 'transporter_name', 'transporter_contact',
                'freight_payment_type', 'ordered_by_name', 'ordered_at', 'updated_by_name']);
            $t->timestamps();
        });
        $s->create('raw_material_request_events', function (Blueprint $t) use ($text) {
            $t->id();
            $text($t, ['request_id', 'action', 'description', 'changes', 'actor_name', 'actor_role', 'created_at']);
        });
        $s->create('audit_log', function (Blueprint $t) use ($text) {
            $t->string('id');
            $text($t, ['user_name', 'user_email', 'role', 'type', 'ip_address', 'user_agent', 'session_details', 'created_at']);
        });

        $db = DB::connection('orderflow');
        $db->table('companies')->insert(['id' => self::EO, 'name' => 'Eminent Overseas', 'prefix' => 'EO', 'gst_no' => '24AAGFE9280Q1ZR', 'active' => 1,
            'logo_url' => 'https://old.test/storage/company-logos/abc_logo.png', 'created_at' => '2026-07-08 22:08:25', 'updated_at' => '2026-07-10 18:01:30']);
        $db->table('customers')->insert([
            ['id' => 'c-export', 'company_id' => self::EO, 'name' => 'Urban Access Solutions Inc.', 'type' => 'Export', 'country' => 'Canada', 'vat_no' => 'NA',
                'category' => 'Other', 'category_other' => 'Inc', 'gst_no' => null, 'pan_no' => null, 'state' => null, 'state_code' => null, 'created_at' => '2026-07-10 17:38:15', 'updated_at' => '2026-07-10 17:38:15'],
            ['id' => 'c-domestic', 'company_id' => self::EO, 'name' => 'Dharam Buildcon', 'type' => 'Domestic', 'country' => 'India', 'vat_no' => null,
                'category' => 'proprietorship firm', 'category_other' => null, 'gst_no' => '24EOTPP6276L1ZX', 'pan_no' => 'EOTPP6276L', 'state' => 'Gujarat', 'state_code' => '24',
                'created_at' => '2026-07-10 17:48:17', 'updated_at' => '2026-07-10 17:48:17'],
        ]);
        $db->table('customer_documents')->insert(['id' => 'doc-1', 'customer_id' => 'c-domestic', 'type' => 'GST Certificate', 'file_name' => 'gst.pdf',
            'file_url' => 'data:application/pdf;base64,'.base64_encode('%PDF-1.4 test'), 'mime_type' => 'application/pdf', 'uploaded_by' => 'eminent.office', 'uploaded_at' => '2026-07-11 10:00:00']);
        $db->table('products')->insert([
            ['id' => 'p-new', 'company_id' => self::EO, 'code' => 'ET-ITT019', 'description' => 'Stainless Steel Tactile Warning Tile', 'material' => 'Other', 'default_unit' => 'Pcs',
                'image_url' => 'https://old.test/storage/product-images/x_ET-ITT019.png', 'created_at' => '2026-07-10 18:08:03', 'updated_at' => '2026-07-10 18:08:03'],
            ['id' => 'p-existing', 'company_id' => self::EO, 'code' => 'et-wts022', 'description' => 'OrderFlow name', 'material' => 'Other', 'default_unit' => 'Pcs',
                'image_url' => null, 'created_at' => '2026-07-10 18:05:10', 'updated_at' => '2026-07-10 18:05:31'],
        ]);
        $db->table('orders')->insert(['id' => 'o-1', 'company_id' => self::EO, 'order_no' => 'EO-001/26-27', 'order_date' => '2026-06-26', 'released_by' => 'Monish',
            'factory_name' => 'Eminent Overseas', 'order_type' => 'Export', 'status' => 'Fully Dispatched', 'customer_name' => 'Urban Access Solutions Inc.',
            'invoice_nos' => '[]', 'lots' => '[{"id":"lot-1","lotNumber":1,"items":[{"itemId":"item-a","quantity":10}],"status":"Pending"}]',
            'items' => json_encode([['id' => 'item-a', 'productCode' => 'ET-ITT019', 'description' => 'Tile', 'material' => 'SS 304', 'quantity' => 10, 'unit' => 'Pcs', 'primerRequired' => false],
                ['id' => 'item-b', 'productCode' => 'UNKNOWN-1', 'description' => 'Custom', 'quantity' => 5, 'unit' => 'Nos', 'specialRemarks' => 'Black', 'primerRequired' => true, 'primerQty' => 2]]),
            'packing_list' => '{"boxes":[{"id":"b1","boxNumber":1,"contents":[{"itemId":"item-a","productCode":"ET-ITT019","quantity":10}]}]}',
            'dispatch_summary' => '{"items":{"item-a":10}}', 'created_at' => '2026-07-10 18:19:29', 'updated_at' => '2026-10-10 09:37:05']);
        $db->table('order_comments')->insert(['id' => 'cm-1', 'order_id' => 'o-1', 'user_id' => 'u-x', 'user_name' => 'factory.manager', 'user_role' => 'factory_manager',
            'message' => 'This order will take some time', 'thread' => 'factory_to_admin', 'created_at' => '2026-07-10 18:46:37', 'updated_at' => '2026-07-10 18:46:37']);
        $db->table('dispatches')->insert(['id' => 'd-1', 'dispatch_no' => 1, 'order_id' => 'o-1', 'kind' => 'full', 'status' => 'Approved', 'is_legacy' => 1,
            'submitted_by_name' => 'Imported', 'approved_by_name' => 'Imported', 'created_at' => '2026-10-10 22:07:05', 'updated_at' => '2026-10-10 22:07:05']);
        $db->table('dispatch_items')->insert(['dispatch_id' => 'd-1', 'order_item_id' => 'item-a', 'product_code' => 'ET-ITT019', 'unit' => 'Pcs', 'quantity' => 10]);
        $db->table('dispatch_events')->insert(['dispatch_id' => 'd-1', 'action' => 'imported', 'description' => 'Recorded as approved.', 'actor_name' => 'System', 'created_at' => '2026-10-10 22:07:05']);
        $db->table('raw_material_requests')->insert(['id' => 'r-1', 'request_no' => 1, 'order_id' => 'o-1', 'requested_by_name' => 'factory.manager', 'status' => 'Ordered',
            'entries' => '[{"id":"e1","material":"SS 304","specification":"2MM","quantity":500,"unit":"Kgs"}]', 'created_at' => '2026-10-09 21:55:09', 'updated_at' => '2026-10-18 01:38:21']);
        $db->table('raw_material_orders')->insert(['id' => 'ro-1', 'request_id' => 'r-1', 'no_details_required' => 1, 'expected_arrival_date' => '2026-10-10',
            'ordered_by_name' => 'eminent.office', 'ordered_at' => '2026-10-09 22:03:05', 'created_at' => '2026-10-09 22:03:05', 'updated_at' => '2026-10-18 01:38:21']);
        $db->table('raw_material_request_events')->insert(['request_id' => 'r-1', 'action' => 'created', 'description' => 'Request created.', 'actor_name' => 'factory.manager', 'created_at' => '2026-10-09 21:55:09']);
        $db->table('audit_log')->insert(['id' => 'a-1', 'user_name' => 'eminent.office', 'role' => 'admin', 'type' => 'login', 'ip_address' => '1.2.3.4', 'created_at' => '2026-07-08 22:54:34']);
        $db->table('product_drawings')->insert(['id' => 'dr-1', 'product_id' => 'p-new', 'file_name' => 'tile.pdf', 'revision_number' => 'R2',
            'file_url' => 'https://old.test/storage/drawings/tile.pdf', 'uploaded_at' => '2026-07-12 10:00:00', 'uploaded_by' => 'a', 'last_modified_at' => '2026-07-12 10:00:00', 'last_modified_by' => 'eminent.office']);
    }

    public function test_imports_companies_customers_and_products_and_can_be_rerun(): void
    {
        Http::fake(['old.test/*' => Http::response('binary', 200, ['Content-Type' => 'image/png'])]);
        $existing = Sku::create(['sku' => 'ET-WTS022', 'product_name' => 'ERP name', 'material' => 'Aluminium', 'is_active' => true]);

        $this->artisan('erp:import-orderflow', ['--download' => true])->assertSuccessful();

        $eo = SalesCompany::where('legacy_uuid', self::EO)->sole();
        $this->assertSame(['Eminent Overseas', 'EO', '24AAGFE9280Q1ZR'], [$eo->name, $eo->prefix, $eo->gstin]);
        Storage::disk('public')->assertExists($eo->logo_path);
        $this->assertSame('2026-07-08 22:08:25', $eo->created_at->format('Y-m-d H:i:s'));

        $export = Customer::where('legacy_uuid', 'c-export')->sole();
        $this->assertSame(['export', 'Canada', null, 'Other', 'Inc', $eo->id], [$export->type, $export->country, $export->vat_no, $export->category, $export->category_other, $export->sales_company_id]);
        $domestic = Customer::where('legacy_uuid', 'c-domestic')->sole();
        $this->assertSame(['24EOTPP6276L1ZX', 'EOTPP6276L', 'Gujarat', 'Proprietorship Firm'], [$domestic->gstin, $domestic->pan, $domestic->state, $domestic->category]);
        $this->assertSame('eminent.office', $domestic->documents()->sole()->uploaded_by_name);

        $new = Sku::where('legacy_uuid', 'p-new')->sole();
        $this->assertSame(['ET-ITT019', 'Pcs', $eo->id], [$new->sku, $new->unit, $new->sales_company_id]);
        Storage::disk('public')->assertExists($new->image_path);
        $this->assertSame('R2', SkuDrawing::where('sku_id', $new->id)->sole()->revision);

        $existing->refresh();
        $this->assertSame(['ERP name', 'Aluminium', 'Pcs', 'p-existing'], [$existing->product_name, $existing->material, $existing->unit, $existing->legacy_uuid]);

        // Re-running refreshes but never duplicates.
        DB::connection('orderflow')->table('customers')->where('id', 'c-export')->update(['city' => 'Deroche']);
        $this->artisan('erp:import-orderflow', ['--download' => true])->assertSuccessful();
        $this->assertSame([1, 2, 1, 1], [SalesCompany::count(), Customer::count(), SkuDrawing::count(), Customer::find($domestic->id)->documents()->count()]);
        $this->assertSame('Deroche', $export->fresh()->city);
        $this->assertSame(2, Sku::count());
        $this->assertSame([1, 2, 1, 1, 1], [Order::count(), OrderItem::count(), OrderComment::count(), Dispatch::count(), RawMaterialRequest::count()]);
        $this->assertSame(1, ActivityLog::where('action', 'orderflow.login')->count());
    }

    public function test_orders_link_to_imported_masters_and_are_viewable(): void
    {
        Http::fake(['old.test/*' => Http::response('binary', 200, ['Content-Type' => 'image/png'])]);
        $this->artisan('erp:import-orderflow', ['--download' => true])->assertSuccessful();

        $order = Order::where('legacy_uuid', 'o-1')->sole();
        $this->assertSame(['EO-001/26-27', 'Export', 'Fully Dispatched', 'Eminent Overseas'], [$order->order_no, $order->order_type, $order->status, $order->factory_name]);
        $this->assertSame(Customer::where('legacy_uuid', 'c-export')->value('id'), $order->customer_id);
        $this->assertNull($order->factory_id); // factories are not imported
        [$tile, $custom] = $order->items->all();
        $this->assertSame([Sku::where('sku', 'ET-ITT019')->value('id'), null], [$tile->sku_id, $custom->sku_id]);
        $this->assertTrue($custom->primer_required);
        $this->assertSame($tile->id, Dispatch::sole()->items()->sole()->order_item_id);
        $this->assertSame('RMR-00001', RawMaterialRequest::sole()->number());
        $this->assertTrue(RawMaterialRequest::sole()->purchase->no_details_required);

        $admin = $this->createAdmin();
        $this->actingAs($admin)->getJson($this->api('orders'))->assertOk()->assertJsonPath('data.0.order_no', 'EO-001/26-27')->assertJsonPath('data.0.is_imported', true);
        $this->getJson($this->api("orders/{$order->id}"))->assertOk()
            ->assertJsonPath('data.items.0.sku.sku', 'ET-ITT019')->assertJsonPath('data.lots.0.lotNumber', 1)
            ->assertJsonPath('data.packing_list.boxes.0.boxNumber', 1)->assertJsonPath('data.comments.0.user_name', 'factory.manager')
            ->assertJsonPath('data.dispatches.0.events.0.action', 'imported')->assertJsonPath('data.raw_material_requests.0.number', 'RMR-00001');
        $this->getJson($this->api('dispatches'))->assertOk()->assertJsonPath('data.0.order.order_no', 'EO-001/26-27');
        $this->getJson($this->api('raw-material-requests'))->assertOk()->assertJsonPath('data.0.purchase.no_details_required', true);

        $viewer = $this->createUserWithPermissions(['orders.view', 'factories.access-all']);
        $this->actingAs($viewer)->getJson($this->api("orders/{$order->id}"))->assertOk()->assertJsonPath('data.dispatches', null);
        $this->getJson($this->api('dispatches'))->assertForbidden();
    }

    public function test_dry_run_saves_nothing_and_missing_files_are_reported(): void
    {
        $this->artisan('erp:import-orderflow', ['--dry-run' => true])
            ->expectsOutputToContain('not found locally')
            ->expectsOutputToContain('Dry run: nothing was saved.')
            ->assertSuccessful();

        $this->assertSame([0, 0, 0, 0], [SalesCompany::count(), Customer::count(), Sku::count(), Order::count()]);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_rejects_unknown_steps(): void
    {
        $this->artisan('erp:import-orderflow', ['--only' => 'invoices'])->assertExitCode(2);
    }
}
