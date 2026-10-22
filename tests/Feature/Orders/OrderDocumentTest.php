<?php

namespace Tests\Feature\Orders;

use App\Models\Factory;
use App\Models\Orders\Order;
use App\Models\Orders\OrderDocument;
use App\Models\Sales\SalesCompany;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Office-only documents on an order. */
class OrderDocumentTest extends TestCase
{
    public function test_upload_rename_replace_download_delete(): void
    {
        Storage::fake('local');
        $plant = Factory::factory()->create(['code' => 'F1', 'name' => 'Plant']);
        $eo = SalesCompany::create(['name' => 'EO', 'prefix' => 'EO', 'is_active' => true]);
        $order = Order::create(['sales_company_id' => $eo->id, 'order_no' => 'EO-001/26-27', 'order_date' => '2026-10-01', 'order_type' => 'Domestic',
            'status' => 'Released', 'customer_name' => 'Acme', 'factory_id' => $plant->id]);
        $office = $this->createUserWithPermissions(['orders.view', 'orders.update', 'factories.access-all']);
        $factory = $this->createUserWithPermissions(['orders.view', 'orders.production'], ['factory_id' => $plant->id]);
        $post = fn (string $url, array $data) => $this->post($this->api($url), $data, ['Accept' => 'application/json']);

        $this->actingAs($office);
        $post("orders/{$order->id}/documents", ['name' => 'PO', 'file' => UploadedFile::fake()->create('evil.php', 1, 'application/x-php')])->assertJsonValidationErrors(['file']);
        $id = $post("orders/{$order->id}/documents", ['name' => 'Customer PO', 'file' => UploadedFile::fake()->create('po.pdf', 20, 'application/pdf')])
            ->assertCreated()->assertJsonPath('data.original_name', 'po.pdf')->json('data.id');
        $first = OrderDocument::find($id)->path;
        $post("order-documents/{$id}", ['name' => 'Customer PO (signed)', 'file' => UploadedFile::fake()->image('po.png')])->assertOk()->assertJsonPath('data.extension', 'png');
        Storage::disk('local')->assertMissing($first);
        $this->get($this->api("order-documents/{$id}/download"))->assertOk();
        $this->getJson($this->api("orders/{$order->id}"))->assertJsonPath('data.documents.0.name', 'Customer PO (signed)');
        $this->assertNotNull($order->fresh()->documents_updated_at);

        $this->actingAs($factory)->getJson($this->api("orders/{$order->id}"))->assertJsonPath('data.documents', null);
        $this->get($this->api("order-documents/{$id}/download"))->assertForbidden();

        $path = OrderDocument::find($id)->path;
        $this->actingAs($office)->deleteJson($this->api("order-documents/{$id}"))->assertOk();
        Storage::disk('local')->assertMissing($path);
    }
}
