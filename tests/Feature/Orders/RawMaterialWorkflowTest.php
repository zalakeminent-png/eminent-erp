<?php

namespace Tests\Feature\Orders;

use App\Models\Factory;
use App\Models\Orders\Order;
use App\Models\Orders\RawMaterialRequest;
use App\Models\Sales\SalesCompany;
use App\Models\User;
use Tests\TestCase;

/** Factory raises, edits or cancels; office records the purchase. */
class RawMaterialWorkflowTest extends TestCase
{
    private User $factory;

    private User $office;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $plant = Factory::factory()->create(['code' => 'F1', 'name' => 'Plant']);
        $this->factory = $this->createUserWithPermissions(['orders.view', 'raw-material-requests.view', 'raw-material-requests.create'], ['factory_id' => $plant->id]);
        $this->office = $this->createUserWithPermissions(['orders.view', 'raw-material-requests.view', 'raw-material-requests.update', 'factories.access-all']);
        $eo = SalesCompany::create(['name' => 'EO', 'prefix' => 'EO', 'is_active' => true]);
        $this->order = Order::create(['sales_company_id' => $eo->id, 'order_no' => 'EO-001/26-27', 'order_date' => '2026-10-01', 'order_type' => 'Domestic', 'status' => 'In Production', 'customer_name' => 'Acme', 'factory_id' => $plant->id]);
    }

    private function raise(array $entries = [['material' => 'SS 304', 'specification' => '2MM', 'quantity' => 500, 'unit' => 'Kgs']])
    {
        return $this->actingAs($this->factory)->postJson($this->api("orders/{$this->order->id}/raw-material-requests"), ['entries' => $entries, 'remarks' => 'Urgent']);
    }

    public function test_raise_edit_order_and_lock(): void
    {
        $this->raise([])->assertJsonValidationErrors(['entries']);
        $this->raise([['material' => '', 'quantity' => 0, 'unit' => '']])->assertJsonValidationErrors(['entries.0.material', 'entries.0.quantity', 'entries.0.unit']);
        $id = $this->raise()->assertCreated()->assertJsonPath('data.number', 'RMR-00001')->assertJsonPath('data.status', 'Pending')->json('data.id');
        $entryId = RawMaterialRequest::find($id)->entries[0]['id'];

        $this->putJson($this->api("raw-material-requests/{$id}"), ['entries' => [['id' => $entryId, 'material' => 'SS 304', 'quantity' => 600, 'unit' => 'Kgs'], ['material' => 'MS', 'quantity' => 10, 'unit' => 'Nos']]])
            ->assertOk()->assertJsonCount(2, 'data.entries');
        $this->assertSame($entryId, RawMaterialRequest::find($id)->entries[0]['id']); // stable ids

        $other = $this->createUserWithPermissions(['raw-material-requests.create', 'factories.access-all']);
        $this->actingAs($other)->postJson($this->api("raw-material-requests/{$id}/cancel"))->assertForbidden();
        $this->actingAs($this->factory)->putJson($this->api("raw-material-requests/{$id}/ordering"), ['no_details_required' => true, 'expected_arrival_date' => '2026-10-10'])->assertForbidden();

        $this->actingAs($this->office)->putJson($this->api("raw-material-requests/{$id}/ordering"), ['no_details_required' => false, 'expected_arrival_date' => '2026-10-10',
            'vendor_name' => 'Jindal Steel', 'vendor_contact' => 'abc', 'freight_payment_type' => 'to_pay'])->assertJsonValidationErrors(['vendor_contact']);
        $this->putJson($this->api("raw-material-requests/{$id}/ordering"), ['no_details_required' => false, 'expected_arrival_date' => '2026-10-10',
            'vendor_name' => 'Jindal Steel', 'freight_payment_type' => 'to_pay'])->assertOk()->assertJsonPath('data.status', 'Ordered')->assertJsonPath('data.purchase.vendor_name', 'Jindal Steel');
        $this->putJson($this->api("raw-material-requests/{$id}/ordering"), ['no_details_required' => true, 'expected_arrival_date' => '2026-10-12', 'vendor_name' => 'Jindal Steel'])
            ->assertOk()->assertJsonPath('data.purchase.vendor_name', null)->assertJsonPath('data.purchase.no_details_required', true);

        $this->actingAs($this->factory)->putJson($this->api("raw-material-requests/{$id}"), ['entries' => [['material' => 'X', 'quantity' => 1, 'unit' => 'Nos']]])->assertStatus(409);
        $events = collect(RawMaterialRequest::find($id)->events)->pluck('action')->all();
        $this->assertSame(['created', 'modified', 'ordered', 'order_updated'], $events);
    }

    public function test_cancel_and_numbering(): void
    {
        $id = $this->raise()->json('data.id');
        $this->raise()->assertJsonPath('data.number', 'RMR-00002');
        $this->postJson($this->api("raw-material-requests/{$id}/cancel"), ['reason' => 'Stock found'])->assertOk()->assertJsonPath('data.status', 'Cancelled');
        $this->actingAs($this->office)->putJson($this->api("raw-material-requests/{$id}/ordering"), ['no_details_required' => true, 'expected_arrival_date' => '2026-10-10'])->assertStatus(409);

        $this->order->update(['status' => 'Cancelled']);
        $this->raise()->assertStatus(409);
    }
}
