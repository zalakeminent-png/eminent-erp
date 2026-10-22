<?php

namespace Tests\Feature\Orders;

use App\Models\Factory;
use App\Models\Orders\Order;
use App\Models\Sales\SalesCompany;
use Tests\TestCase;

/** Orders overview, pending shipments and reports. */
class OrderReportTest extends TestCase
{
    private Factory $plant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->plant = Factory::factory()->create(['code' => 'F1', 'name' => 'Plant']);
        $eo = SalesCompany::create(['name' => 'EO', 'prefix' => 'EO', 'is_active' => true]);
        $make = function (string $no, string $status, array $extra = []) use ($eo) {
            $o = Order::create(array_merge(['sales_company_id' => $eo->id, 'order_no' => $no, 'order_date' => now()->toDateString(), 'order_type' => 'Domestic',
                'status' => $status, 'customer_name' => 'Acme', 'factory_id' => $this->plant->id, 'factory_name' => 'Plant'], $extra));
            $o->items()->create(['line_key' => 'a', 'product_code' => 'ET-A', 'quantity' => 100, 'unit' => 'Pcs']);

            return $o;
        };
        $make('EO-001/26-27', 'Fully Dispatched'); // legacy: no dispatch summary
        $make('EO-002/26-27', 'Partially Dispatched', ['dispatch_summary' => ['items' => ['a' => 30], 'lots' => []], 'dispatch_date' => now()->toDateString(),
            'lots' => [['id' => 'l1', 'lotNumber' => 1, 'status' => 'Partially Dispatched', 'items' => [['itemId' => 'a', 'quantity' => 100]]]]]);
        $make('EO-003/26-27', 'Released', ['released_at' => now(), 'ready_date' => now()->subDays(3)->toDateString(), 'order_type' => 'Export', 'customer_name' => 'Gulf']);
        $make('EO-004/26-27', 'Cancelled');
    }

    public function test_overview_counts(): void
    {
        $this->actingAs($this->createAdmin());
        $stats = $this->getJson($this->api('orders/overview'))->assertOk()->json('data.stats');
        $this->assertSame([4, 1, 1, 1, 1, 1, 1], [$stats['total'], $stats['released'], $stats['newly_released'], $stats['fully_dispatched'],
            $stats['partially_dispatched'], $stats['cancelled'], $stats['overdue']]);
    }

    public function test_pending_shipments_and_office_only_columns(): void
    {
        $this->actingAs($this->createAdmin());
        $rows = collect($this->getJson($this->api('orders/pending-shipments'))->json('data'))->keyBy('order_no');
        $this->assertFalse($rows->has('EO-004/26-27')); // cancelled orders are left out
        $this->assertSame([0, 70, 100], [$rows['EO-001/26-27']['pending'], $rows['EO-002/26-27']['pending'], $rows['EO-003/26-27']['pending']]);
        $this->assertSame('Gulf', $rows['EO-003/26-27']['customer_name']);
        $this->assertSame(['EO-002/26-27'], array_column($this->getJson($this->api('orders/pending-shipments?status=partial'))->json('data'), 'order_no'));
        $this->get($this->api('orders/pending-shipments?export=1'))->assertOk();

        $factory = $this->createUserWithPermissions(['orders.view'], ['factory_id' => $this->plant->id]);
        $this->actingAs($factory)->getJson($this->api('orders/pending-shipments'))->assertJsonPath('data.0.customer_name', null);
        $this->getJson($this->api('orders/pending-shipments?search=gulf'))->assertJsonCount(0, 'data'); // cannot search by customer
    }

    public function test_reports_counts_filters_and_exports(): void
    {
        $this->actingAs($this->createAdmin());
        $counts = collect($this->getJson($this->api('orders/reports'))->json('data'))->pluck('count', 'key');
        $this->assertSame(['all' => 4, 'pending' => 1, 'fully-dispatched' => 1, 'delayed' => 0, 'domestic' => 3, 'export' => 1, 'dispatch' => 1, 'lot-wise' => 1], $counts->all());
        $this->assertSame(1, collect($this->getJson($this->api('orders/reports?customer=Gulf'))->json('data'))->firstWhere('key', 'all')['count']);

        $json = $this->getJson($this->api('orders/reports/all?format=json&status=Partially Dispatched'))->assertOk();
        $this->assertSame([['EO-002/26-27', 100, 30, 70, 'Acme']], array_map(fn ($r) => [$r['Order No'], $r['Ordered Qty'], $r['Dispatched Qty'], $r['Pending Qty'], $r['Customer']], $json->json('data')));
        $this->get($this->api('orders/reports/lot-wise'))->assertOk();
        $this->getJson($this->api('orders/reports/nonsense'))->assertNotFound();

        $factory = $this->createUserWithPermissions(['orders.view', 'orders.export'], ['factory_id' => $this->plant->id]);
        $this->actingAs($factory);
        $this->assertNotContains('export', collect($this->getJson($this->api('orders/reports'))->json('data'))->pluck('key'));
        $this->getJson($this->api('orders/reports/export'))->assertForbidden();
        $this->assertArrayNotHasKey('Customer', $this->getJson($this->api('orders/reports/all?format=json'))->json('data.0'));
    }
}
