<?php

namespace Tests\Feature\Orders;

use App\Models\Factory;
use App\Models\Orders\Order;
use App\Models\Sales\SalesCompany;
use App\Models\User;
use Tests\TestCase;

/** Packing lists for an order or a lot, export details and Bill To / Ship To. */
class PackingTest extends TestCase
{
    private User $factory;

    private User $office;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $plant = Factory::factory()->create(['code' => 'F1', 'name' => 'Plant']);
        $this->factory = $this->createUserWithPermissions(['orders.view', 'orders.production'], ['factory_id' => $plant->id]);
        $this->office = $this->createUserWithPermissions(['orders.view', 'orders.update', 'factories.access-all']);
        $eo = SalesCompany::create(['name' => 'EO', 'prefix' => 'EO', 'is_active' => true]);
        $this->order = Order::create(['sales_company_id' => $eo->id, 'order_no' => 'EO-001/26-27', 'order_date' => '2026-10-01', 'order_type' => 'Export', 'factory_id' => $plant->id,
            'status' => 'In Production', 'customer_name' => 'Gulf', 'lots' => [['id' => 'lot-1', 'lotNumber' => 1, 'status' => 'Pending', 'items' => [['itemId' => 'a', 'quantity' => 40]]]]]);
        $this->order->items()->create(['line_key' => 'a', 'product_code' => 'ET-A', 'description' => 'Stud', 'quantity' => 100, 'unit' => 'Pcs', 'primer_required' => true, 'primer_qty' => 2]);
    }

    private function box(string $id, array $contents, float $size = 20): array
    {
        return ['id' => $id, 'length' => $size, 'breadth' => $size, 'height' => $size, 'contents' => $contents];
    }

    public function test_saves_order_packing_with_pallets_and_checks_quantities(): void
    {
        $this->actingAs($this->factory);
        $url = $this->api("orders/{$this->order->id}/packing-list");
        $boxes = [
            $this->box('b1', [['itemId' => 'a', 'quantity' => 60, 'netWeight' => 6, 'grossWeight' => 7]]),
            $this->box('b2', [['itemId' => 'a', 'quantity' => 40, 'netWeight' => 4, 'grossWeight' => 4.5], ['itemId' => 'primer:a', 'quantity' => 2, 'netWeight' => 2, 'grossWeight' => 2.2]]),
        ];
        $pallet = ['id' => 'p1', 'length' => 120, 'breadth' => 100, 'height' => 15, 'emptyWeight' => 20, 'boxIds' => ['b1', 'b2']];

        $this->putJson($url, ['boxes' => [$this->box('b1', [['itemId' => 'a', 'quantity' => 101, 'netWeight' => 1, 'grossWeight' => 1]])], 'use_pallets' => false, 'pallets' => []])
            ->assertJsonValidationErrors(['boxes']);
        $this->putJson($url, ['boxes' => [$this->box('b1', [['itemId' => 'a', 'quantity' => 1, 'netWeight' => 5, 'grossWeight' => 4]])], 'use_pallets' => false, 'pallets' => []])
            ->assertJsonValidationErrors(['boxes.0.contents.0.grossWeight']);
        $this->putJson($url, ['boxes' => [$this->box('b1', [['itemId' => 'zzz', 'quantity' => 1, 'netWeight' => 1, 'grossWeight' => 1]])], 'use_pallets' => false, 'pallets' => []])
            ->assertJsonValidationErrors(['boxes']);
        $this->putJson($url, ['boxes' => $boxes, 'use_pallets' => true, 'pallets' => [$pallet, ['id' => 'p2'] + $pallet]])->assertJsonValidationErrors(['pallets']);
        $this->putJson($url, ['boxes' => $boxes, 'use_pallets' => true, 'pallets' => [$pallet]])->assertOk()->assertJsonPath('message', 'Packing list saved.');

        $pl = $this->order->fresh()->packing_list;
        $this->assertSame([1, 2], array_column($pl['boxes'], 'boxNumber'));
        $this->assertSame(['ET-A', 'PRIMER-ET-A'], array_column($pl['boxes'][1]['contents'], 'productCode'));
        $this->assertTrue($pl['boxes'][1]['contents'][1]['isPrimer']);
        $this->assertSame(['b1', 'b2'], $pl['pallets'][0]['boxIds']);
        $this->assertSame(2, $pl['items'][0]['numberOfBoxes']);

        $this->actingAs($this->office)->putJson($url, ['boxes' => $boxes, 'use_pallets' => false, 'pallets' => []])->assertForbidden();
    }

    public function test_lot_packing_is_limited_to_the_lot(): void
    {
        $this->actingAs($this->factory);
        $url = $this->api("orders/{$this->order->id}/packing-list");
        $this->putJson($url, ['lot_id' => 'lot-1', 'boxes' => [$this->box('b1', [['itemId' => 'a', 'quantity' => 41, 'netWeight' => 1, 'grossWeight' => 1]])], 'use_pallets' => false, 'pallets' => []])
            ->assertJsonValidationErrors(['boxes']);
        $this->putJson($url, ['lot_id' => 'nope', 'boxes' => [$this->box('b1', [['itemId' => 'a', 'quantity' => 1, 'netWeight' => 1, 'grossWeight' => 1]])], 'use_pallets' => false, 'pallets' => []])->assertNotFound();
        $this->putJson($url, ['lot_id' => 'lot-1', 'boxes' => [$this->box('b1', [['itemId' => 'a', 'quantity' => 40, 'netWeight' => 1, 'grossWeight' => 1]])], 'use_pallets' => false, 'pallets' => []])
            ->assertOk()->assertJsonPath('message', 'Packing list saved (Lot 1).');

        $order = $this->order->fresh();
        $this->assertEquals(40, $order->lots[0]['packingList']['boxes'][0]['contents'][0]['quantity']);
        $this->assertSame('Pending', $order->lots[0]['status']);
        $this->assertNull($order->packing_list);
    }

    public function test_export_details_and_bill_ship_are_office_only(): void
    {
        $details = ['invoiceNo' => ' EXP-1 ', 'invoiceDate' => '2026-10-05', 'consignee' => 'To Order', 'packageKind' => 'Corrugated Box', 'hsnCodes' => ['ET-A' => '73269099']];
        $this->actingAs($this->factory)->putJson($this->api("orders/{$this->order->id}/export-details"), ['export_details' => $details])->assertForbidden();
        $this->actingAs($this->office)->putJson($this->api("orders/{$this->order->id}/export-details"), ['export_details' => $details])->assertOk();
        $this->assertSame(['EXP-1', '73269099'], [$this->order->fresh()->export_details['invoiceNo'], $this->order->fresh()->export_details['hsnCodes']['ET-A']]);

        $this->putJson($this->api("orders/{$this->order->id}/bill-ship"), ['bill_to' => ''])->assertJsonValidationErrors(['bill_to']);
        $this->putJson($this->api("orders/{$this->order->id}/bill-ship"), ['bill_to' => "Gulf LLC\nMuscat", 'project_site_name' => 'Site A', 'ship_to' => ''])->assertOk();
        $this->assertSame(["Gulf LLC\nMuscat", 'Site A', null], [$this->order->fresh()->bill_to, $this->order->fresh()->project_site_name, $this->order->fresh()->ship_to]);

        $this->order->update(['order_type' => 'Domestic']);
        $this->putJson($this->api("orders/{$this->order->id}/export-details"), ['export_details' => $details])->assertStatus(409);
    }
}
