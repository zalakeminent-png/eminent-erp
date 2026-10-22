<?php

namespace Tests\Feature\Orders;

use App\Models\Factory;
use App\Models\Orders\Dispatch;
use App\Models\Orders\Order;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesCompany;
use App\Models\Stock\Sku;
use App\Models\User;
use App\Services\Orders\OrderNumber;
use App\Services\Orders\OrderWriter;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Creating and editing orders, status changes and comments. */
class OrderWorkflowTest extends TestCase
{
    private User $admin;

    private SalesCompany $eo;

    private Factory $plant;

    private Customer $customer;

    private Sku $sku;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->createAdmin();
        $this->eo = SalesCompany::create(['name' => 'Eminent Overseas', 'prefix' => 'EO', 'is_active' => true]);
        $this->plant = Factory::factory()->create(['code' => 'F1', 'name' => 'Eminent Plant']);
        $this->customer = Customer::create(['sales_company_id' => $this->eo->id, 'type' => 'domestic', 'name' => 'Dharam Buildcon', 'gstin' => '24EOTPP6276L1ZX',
            'state' => 'Gujarat', 'address' => 'Ahmedabad', 'contact_person' => 'D. Patel', 'phone' => '9429463263', 'email' => 'd@dharam.test', 'is_active' => true]);
        $this->sku = Sku::create(['sku' => 'ET-WTS022', 'product_name' => 'Aluminium stud', 'unit' => 'Pcs', 'is_active' => true]);
    }

    private function payload(array $extra = []): array
    {
        return array_merge([
            'sales_company_id' => $this->eo->id, 'order_date' => '2026-10-10', 'order_type' => 'Domestic', 'released_by' => 'Monish',
            'factory_id' => $this->plant->id, 'customer_id' => $this->customer->id, 'ready_date' => '2026-10-20', 'po_no' => 'PO-1',
            'items' => [['sku_id' => $this->sku->id, 'product_code' => 'ET-WTS022', 'quantity' => 1001, 'material' => 'Aluminium', 'special_remarks' => 'Black']],
        ], $extra);
    }

    public function test_creates_order_with_next_number_and_lots(): void
    {
        Order::create(['sales_company_id' => $this->eo->id, 'order_no' => 'EO-003/26-27', 'order_date' => '2026-10-01', 'order_type' => 'Domestic', 'status' => 'Cancelled', 'customer_name' => 'Old']);
        $this->actingAs($this->admin);

        $this->getJson($this->api("orders/next-number?sales_company_id={$this->eo->id}&order_date=2026-10-10"))->assertJsonPath('data.order_no', 'EO-004/26-27');
        $id = $this->postJson($this->api('orders'), $this->payload(['lot_count' => 2]))->assertCreated()->assertJsonPath('data.order_no', 'EO-004/26-27')->json('data.id');

        $order = Order::findOrFail($id);
        $this->assertSame(['Released', 'Eminent Plant', 'Dharam Buildcon', 'Ahmedabad', 'Dharam Buildcon'], [$order->status, $order->factory_name, $order->customer_name, $order->ship_to, $order->project_site_name]);
        $this->assertNotNull($order->released_at);
        $item = $order->items()->sole();
        $this->assertSame(['Aluminium stud', 'Pcs'], [$item->description, $item->unit]); // filled from the SKU
        $this->assertSame([501, 500], array_map(fn ($lot) => $lot['items'][0]['quantity'], $order->lots));
        // The running number continues across financial years; only the suffix changes.
        $this->assertSame('EO-005/27-28', OrderNumber::next($this->eo->fresh(), '2027-04-01'));
        $this->assertSame('26-27', OrderNumber::financialYear(Carbon::parse('2027-03-31')));
    }

    public function test_order_needs_a_complete_customer_of_the_same_company_and_valid_lines(): void
    {
        $this->actingAs($this->admin);
        $incomplete = Customer::create(['sales_company_id' => $this->eo->id, 'type' => 'domestic', 'name' => 'Half', 'is_active' => true]);
        $other = SalesCompany::create(['name' => 'EEPL', 'prefix' => 'EEPL', 'is_active' => true]);

        $this->postJson($this->api('orders'), $this->payload(['customer_id' => $incomplete->id]))->assertJsonValidationErrors(['customer_id'])
            ->assertJsonPath('errors.customer_id.0', "Complete the customer's details first: GST Number, Registered (Bill To) Address, Contact Person, Phone, Email.");
        $this->postJson($this->api('orders'), $this->payload(['sales_company_id' => $other->id]))->assertJsonValidationErrors(['customer_id']);
        $this->postJson($this->api('orders'), $this->payload(['items' => [], 'factory_id' => null]))->assertJsonValidationErrors(['items', 'factory_id']);
        $this->postJson($this->api('orders'), $this->payload(['items' => [['product_code' => 'X', 'quantity' => 0, 'primer_required' => true]]]))
            ->assertJsonValidationErrors(['items.0.quantity']);
        $this->postJson($this->api('orders'), $this->payload(['ready_date' => '2026-01-01']))->assertJsonValidationErrors(['ready_date']);
        $this->assertSame(0, Order::count());
    }

    public function test_edit_keeps_lines_held_by_dispatches(): void
    {
        $this->actingAs($this->admin);
        $id = $this->postJson($this->api('orders'), $this->payload())->json('data.id');
        $order = Order::findOrFail($id);
        $line = $order->items()->sole();
        $dispatch = Dispatch::create(['dispatch_no' => 1, 'order_id' => $id, 'kind' => 'partial', 'status' => 'Approved', 'submitted_by_name' => 'F']);
        $dispatch->items()->create(['line_key' => $line->line_key, 'order_item_id' => $line->id, 'product_code' => 'ET-WTS022', 'quantity' => 600]);

        $edit = fn (array $items) => $this->putJson($this->api("orders/{$id}"), collect($this->payload(['items' => $items]))->except('sales_company_id')->all());
        $edit([['product_code' => 'NEW', 'quantity' => 5]])->assertJsonValidationErrors(['items']);
        $edit([['line_key' => $line->line_key, 'product_code' => 'ET-WTS022', 'quantity' => 500]])->assertJsonPath('errors.items.0', 'ET-WTS022 cannot be less than the 600 already in dispatches.');
        $edit([['line_key' => $line->line_key, 'product_code' => 'ET-WTS022', 'quantity' => 1200], ['product_code' => 'ET-EXTRA', 'quantity' => 10, 'unit' => 'Nos']])->assertOk();

        $this->assertSame([1200.0, 10.0], $order->items()->pluck('quantity')->map(fn ($q) => (float) $q)->all());
        $this->assertSame($line->id, $order->items()->where('line_key', $line->line_key)->value('id')); // same row, so dispatch links survive
    }

    public function test_status_rules_for_office_and_factory_and_comments(): void
    {
        $this->actingAs($this->admin);
        $id = $this->postJson($this->api('orders'), $this->payload())->json('data.id');
        $factory = $this->createUserWithPermissions(['orders.view', 'orders.production'], ['factory_id' => $this->plant->id]);
        $office = $this->createUserWithPermissions(['orders.view', 'orders.update', 'factories.access-all']);

        $this->actingAs($factory)->patchJson($this->api("orders/{$id}/status"), ['status' => 'Ready for Dispatch'])->assertStatus(409);
        $this->patchJson($this->api("orders/{$id}/status"), ['status' => 'Hold'])->assertForbidden();
        $this->patchJson($this->api("orders/{$id}/status"), ['status' => 'In Production'])->assertOk()->assertJsonPath('message', 'Order accepted. Status: In Production.');
        $this->patchJson($this->api("orders/{$id}/status"), ['status' => 'Fully Dispatched'])->assertJsonValidationErrors(['status']);
        $this->patchJson($this->api("orders/{$id}/status"), ['status' => 'Ready for Dispatch'])->assertOk();
        $this->postJson($this->api("orders/{$id}/comments"), ['message' => 'Packed and ready'])->assertCreated()->assertJsonPath('data.thread', 'factory_to_admin');

        $this->actingAs($office)->patchJson($this->api("orders/{$id}/status"), ['status' => 'In Production'])->assertForbidden();
        $this->patchJson($this->api("orders/{$id}/status"), ['status' => 'Hold'])->assertOk();
        $this->postJson($this->api("orders/{$id}/comments"), ['message' => 'Hold for payment'])->assertJsonPath('data.thread', 'admin_to_factory');
        $this->assertSame('Hold', Order::find($id)->status);

        $viewer = $this->createUserWithPermissions(['orders.view', 'factories.access-all']);
        $this->actingAs($viewer)->postJson($this->api("orders/{$id}/comments"), ['message' => 'x'])->assertForbidden();
        $this->getJson($this->api("orders/{$id}"))->assertJsonPath('data.can.update', false)->assertJsonCount(2, 'data.comments');
    }

    public function test_delete_only_without_dispatches(): void
    {
        $this->actingAs($this->admin);
        $id = $this->postJson($this->api('orders'), $this->payload())->json('data.id');
        Dispatch::create(['dispatch_no' => 9, 'order_id' => $id, 'kind' => 'partial', 'status' => 'Pending Approval', 'submitted_by_name' => 'F']);
        $this->deleteJson($this->api("orders/{$id}"))->assertStatus(409);
        Dispatch::query()->update(['status' => 'Withdrawn']);
        $this->deleteJson($this->api("orders/{$id}"))->assertOk();
        $this->assertSame(0, Order::count());
    }

    public function test_lot_split_keeps_whole_numbers_and_decimals(): void
    {
        $lots = OrderWriter::splitIntoLots([['line_key' => 'a', 'quantity' => 10.0], ['line_key' => 'b', 'quantity' => 2.5]], 3);
        $this->assertSame([4, 3, 3], array_map(fn ($l) => $l['items'][0]['quantity'], $lots));
        $this->assertEqualsWithDelta(2.5, array_sum(array_map(fn ($l) => $l['items'][1]['quantity'], $lots)), 0.0001);
    }

    public function test_factory_users_see_only_their_factorys_orders(): void
    {
        $this->actingAs($this->admin);
        $mine = $this->postJson($this->api('orders'), $this->payload())->json('data.id');
        $otherPlant = Factory::factory()->create(['code' => 'F2', 'name' => 'Other Plant']);
        $theirs = $this->postJson($this->api('orders'), $this->payload(['factory_id' => $otherPlant->id]))->json('data.id');

        $factoryUser = $this->createUserWithPermissions(['orders.view', 'orders.production'], ['factory_id' => $this->plant->id]);
        $this->actingAs($factoryUser);
        $this->assertSame([$mine], array_column($this->getJson($this->api('orders'))->json('data'), 'id'));
        $this->getJson($this->api("orders/{$theirs}"))->assertNotFound();
        $this->patchJson($this->api("orders/{$theirs}/status"), ['status' => 'In Production'])->assertNotFound();

        $unassigned = $this->createUserWithPermissions(['orders.view']);
        $this->actingAs($unassigned)->getJson($this->api('orders'))->assertJsonCount(0, 'data');
    }
}
