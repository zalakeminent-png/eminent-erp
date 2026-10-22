<?php

namespace Tests\Feature\Orders;

use App\Models\Factory;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesCompany;
use Tests\TestCase;

/** Office actions notify the order's factory; factory actions notify the office; never yourself. */
class NotificationTest extends TestCase
{
    public function test_notifications_go_to_the_other_side_and_can_be_read(): void
    {
        $plant = Factory::factory()->create(['code' => 'F1', 'name' => 'Plant']);
        $otherPlant = Factory::factory()->create(['code' => 'F2', 'name' => 'Other']);
        $eo = SalesCompany::create(['name' => 'EO', 'prefix' => 'EO', 'is_active' => true]);
        $customer = Customer::create(['sales_company_id' => $eo->id, 'type' => 'domestic', 'name' => 'Acme', 'gstin' => '24EOTPP6276L1ZX', 'address' => 'A',
            'contact_person' => 'B', 'phone' => '1', 'email' => 'a@b.test', 'is_active' => true]);
        $office = $this->createUserWithPermissions(['orders.view', 'orders.create', 'orders.update', 'factories.access-all']);
        $office2 = $this->createUserWithPermissions(['orders.view', 'orders.update', 'factories.access-all']);
        $factory = $this->createUserWithPermissions(['orders.view', 'orders.production'], ['factory_id' => $plant->id]);
        $elsewhere = $this->createUserWithPermissions(['orders.view', 'orders.production'], ['factory_id' => $otherPlant->id]);

        $id = $this->actingAs($office)->postJson($this->api('orders'), ['sales_company_id' => $eo->id, 'order_date' => '2026-10-01', 'order_type' => 'Domestic',
            'released_by' => 'Monish', 'factory_id' => $plant->id, 'customer_id' => $customer->id, 'items' => [['product_code' => 'ET-A', 'quantity' => 5]]])->json('data.id');
        $this->getJson($this->api('order-notifications'))->assertJsonPath('unread', 0); // not for the actor

        $this->actingAs($factory)->getJson($this->api('order-notifications'))->assertJsonPath('unread', 1)
            ->assertJsonPath('data.0.message', "{$office->full_name} released new order EO-001/26-27")->assertJsonPath('data.0.target', 'items');
        $this->actingAs($elsewhere)->getJson($this->api('order-notifications'))->assertJsonPath('unread', 0); // other factory

        $this->actingAs($factory)->patchJson($this->api("orders/{$id}/status"), ['status' => 'In Production'])->assertOk();
        $this->postJson($this->api("orders/{$id}/comments"), ['message' => 'Starting today'])->assertCreated();
        $list = $this->actingAs($office2)->getJson($this->api('order-notifications'))->assertJsonPath('unread', 2);
        $this->assertSame(['comments', 'items'], array_column($list->json('data'), 'target'));

        $this->postJson($this->api('order-notifications/read'), ['ids' => [$list->json('data.0.id')]])->assertOk();
        $this->getJson($this->api('order-notifications'))->assertJsonPath('unread', 1)->assertJsonPath('data.0.read', true);
        $this->postJson($this->api('order-notifications/read'), ['all' => true]);
        $this->getJson($this->api('order-notifications'))->assertJsonPath('unread', 0);
        $this->actingAs($office)->getJson($this->api('order-notifications'))->assertJsonPath('unread', 2); // read state is per user
    }
}
