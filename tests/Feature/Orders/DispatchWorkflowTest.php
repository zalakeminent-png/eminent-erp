<?php

namespace Tests\Feature\Orders;

use App\Models\Factory;
use App\Models\Orders\Dispatch;
use App\Models\Orders\Order;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesCompany;
use App\Models\User;
use Tests\TestCase;

/** Submit → approve / reject → resubmit → deliver, and the order following its shipments. */
class DispatchWorkflowTest extends TestCase
{
    private User $office;

    private User $factory;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->office = $this->createUserWithPermissions(['orders.view', 'orders.update', 'dispatch.view', 'dispatch.approve', 'factories.access-all']);
        $this->factory = $this->createUserWithPermissions(['orders.view', 'orders.production', 'dispatch.view', 'dispatch.create']);
        $eo = SalesCompany::create(['name' => 'Eminent Overseas', 'prefix' => 'EO', 'is_active' => true]);
        $plant = Factory::factory()->create(['code' => 'F1', 'name' => 'Plant']);
        $this->factory->forceFill(['factory_id' => $plant->id])->save();
        $customer = Customer::create(['sales_company_id' => $eo->id, 'type' => 'domestic', 'name' => 'Acme', 'gstin' => '24EOTPP6276L1ZX', 'address' => 'A',
            'contact_person' => 'B', 'phone' => '1', 'email' => 'a@b.test', 'is_active' => true]);
        $admin = $this->createAdmin();
        $id = $this->actingAs($admin)->postJson($this->api('orders'), [
            'sales_company_id' => $eo->id, 'order_date' => '2026-10-01', 'order_type' => 'Domestic', 'released_by' => 'Monish', 'factory_id' => $plant->id,
            'customer_id' => $customer->id, 'lot_count' => 2,
            'items' => [['product_code' => 'ET-A', 'quantity' => 100, 'unit' => 'Pcs'], ['product_code' => 'ET-B', 'quantity' => 10, 'unit' => 'Nos']],
        ])->assertCreated()->json('data.id');
        $this->order = Order::findOrFail($id);
    }

    private function lines(): array
    {
        return collect($this->actingAs($this->factory)->getJson($this->api("orders/{$this->order->id}/dispatch-lines"))->assertOk()->json('data.lines'))->keyBy(fn ($l) => "{$l['product_code']}-{$l['lot_number']}")->all();
    }

    private function submit(array $lines, string $kind = 'partial', int $status = 201)
    {
        return $this->actingAs($this->factory)->postJson($this->api("orders/{$this->order->id}/dispatches"), [
            'kind' => $kind, 'lines' => $lines, 'transporter_name' => 'VRL Logistics', 'transporter_contact' => '+91 98', 'proposed_dispatch_date' => '2026-10-05',
        ])->assertStatus($status);
    }

    private function documents(array $extra = []): array
    {
        return array_merge(['approved_dispatch_date' => '2026-10-05', 'transporter_name' => 'VRL Logistics', 'document_type' => 'tax_invoice', 'document_number' => 'INV-77',
            'document_date' => '2026-10-05', 'lr_number' => 'LR-1', 'lr_date' => '2026-10-05', 'delivery_status' => 'pending'], $extra);
    }

    public function test_full_cycle_updates_the_order(): void
    {
        $this->submit([['line_key' => 'x', 'quantity' => 1]], status: 409); // not accepted yet
        $this->actingAs($this->factory)->patchJson($this->api("orders/{$this->order->id}/status"), ['status' => 'In Production'])->assertOk();

        $l = $this->lines();
        $this->assertSame([50.0, 50.0], [(float) $l['ET-A-1']['remaining'], (float) $l['ET-A-2']['remaining']]);
        $lot1 = [['line_key' => $l['ET-A-1']['line_key'], 'lot_key' => $l['ET-A-1']['lot_key'], 'quantity' => 50],
            ['line_key' => $l['ET-B-1']['line_key'], 'lot_key' => $l['ET-B-1']['lot_key'], 'quantity' => 5]];

        $this->submit([['line_key' => $l['ET-A-1']['line_key'], 'lot_key' => $l['ET-A-1']['lot_key'], 'quantity' => 51]], status: 422)
            ->assertJsonPath('errors', ['lines.0.quantity' => ['Only 50 Pcs of ET-A in Lot 1 remain to be dispatched.']]);
        $this->submit($lot1, 'full', 422)->assertJsonValidationErrors(['kind']);
        $first = $this->submit($lot1)->assertJsonPath('data.status', 'Pending Approval')->json('data.id');
        $this->submit($lot1, status: 422); // the pending one holds the quantity

        // Reject → correct → approve
        $this->actingAs($this->office)->postJson($this->api("dispatches/{$first}/reject"), ['reason' => ''])->assertJsonValidationErrors(['reason']);
        $this->postJson($this->api("dispatches/{$first}/reject"), ['reason' => 'Wrong transporter'])->assertOk()->assertJsonPath('data.status', 'Rejected');
        $this->actingAs($this->factory)->putJson($this->api("dispatches/{$first}"), ['kind' => 'partial', 'lines' => $lot1, 'transporter_name' => 'Gati',
            'proposed_dispatch_date' => '2026-10-06'])->assertOk()->assertJsonPath('data.status', 'Pending Approval');

        $this->actingAs($this->office)->postJson($this->api("dispatches/{$first}/approve"), $this->documents(['document_number' => '']))->assertJsonValidationErrors(['document_number']);
        $this->postJson($this->api("dispatches/{$first}/approve"), $this->documents(['approved_dispatch_date' => '2026-09-01']))->assertJsonValidationErrors(['approved_dispatch_date']);
        $this->postJson($this->api("dispatches/{$first}/approve"), $this->documents())->assertOk()->assertJsonPath('message', 'Dispatch approved. Order is now Partially Dispatched.');

        $order = $this->order->fresh();
        $this->assertSame(['Partially Dispatched', 'Dispatched', 'Pending', 'LR-1', ['INV-77']], [$order->status, $order->lots[0]['status'], $order->lots[1]['status'], $order->lr_no, $order->invoice_nos]);
        $this->assertSame('2026-10-05', $order->lots[0]['actualDispatchDate']);

        // The rest as a full dispatch, delivered on approval
        $l = $this->lines();
        $rest = [['line_key' => $l['ET-A-2']['line_key'], 'lot_key' => $l['ET-A-2']['lot_key'], 'quantity' => 50], ['line_key' => $l['ET-B-2']['line_key'], 'lot_key' => $l['ET-B-2']['lot_key'], 'quantity' => 5]];
        $second = $this->submit($rest, 'full')->json('data.id');
        $this->actingAs($this->office)->postJson($this->api("dispatches/{$second}/approve"), $this->documents(['lr_number' => 'LR-2', 'delivery_status' => 'delivered', 'delivered_date' => '2026-10-07']))
            ->assertJsonPath('data.status', 'Delivered');
        $this->assertSame('Fully Dispatched', $this->order->fresh()->status);

        // Office corrects documents; delivery recorded for the first one
        $this->patchJson($this->api("dispatches/{$first}"), $this->documents(['lr_number' => 'LR-1A']))->assertOk()->assertJsonPath('data.lr_number', 'LR-1A');
        $this->postJson($this->api("dispatches/{$first}/deliver"), ['delivered_date' => '2026-10-01'])->assertJsonValidationErrors(['delivered_date']);
        $this->postJson($this->api("dispatches/{$first}/deliver"), ['delivered_date' => '2026-10-06'])->assertOk()->assertJsonPath('data.status', 'Delivered');
        $events = collect($this->getJson($this->api("orders/{$this->order->id}"))->json('data.dispatches.0.events'))->pluck('action')->all();
        $this->assertSame(['submitted', 'rejected', 'resubmitted', 'approved', 'updated', 'delivered'], $events);
    }

    public function test_permissions_and_withdrawal(): void
    {
        $this->actingAs($this->factory)->patchJson($this->api("orders/{$this->order->id}/status"), ['status' => 'In Production'])->assertOk();
        $l = $this->lines();
        $id = $this->submit([['line_key' => $l['ET-A-1']['line_key'], 'lot_key' => $l['ET-A-1']['lot_key'], 'quantity' => 10]])->json('data.id');

        $this->actingAs($this->factory)->postJson($this->api("dispatches/{$id}/approve"), $this->documents())->assertForbidden();
        $this->actingAs($this->office)->postJson($this->api("orders/{$this->order->id}/dispatches"), [])->assertForbidden();
        $this->actingAs($this->factory)->postJson($this->api("dispatches/{$id}/withdraw"), ['reason' => 'Truck cancelled'])->assertOk()->assertJsonPath('data.status', 'Withdrawn');
        $this->actingAs($this->office)->postJson($this->api("dispatches/{$id}/approve"), $this->documents())->assertStatus(409);
        $this->assertSame(50.0, (float) $this->lines()['ET-A-1']['remaining']); // released again
        $this->assertSame('In Production', $this->order->fresh()->status);
        $this->assertSame(1, Dispatch::count());
    }
}
