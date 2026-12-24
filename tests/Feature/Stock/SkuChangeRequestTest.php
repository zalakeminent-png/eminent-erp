<?php

namespace Tests\Feature\Stock;

use App\Models\Stock\Sku;
use App\Models\Stock\SkuChangeRequest;
use App\Models\User;

/** Factory Manager / Store Keeper SKU changes wait for admin approval. */
class SkuChangeRequestTest extends StockTestCase
{
    private function proposer(): User
    {
        return $this->createUserWithRole('Store Keeper');
    }

    public function test_default_roles_can_propose_but_not_edit_directly(): void
    {
        foreach (['Factory Manager', 'Store Keeper'] as $role) {
            $user = $this->createUserWithRole($role);
            $this->assertTrue($user->can('skus.propose'), $role);
            $this->assertFalse($user->can('skus.update'), $role);
            $this->assertFalse($user->can('skus.approve'), $role);
        }
        $this->assertTrue($this->admin->can('skus.approve'));
    }

    public function test_proposed_update_does_not_change_the_sku_until_approved(): void
    {
        $sku = $this->sku('ET-1', ['size' => '25MM']);
        $this->actingAs($this->proposer());
        $this->putJson($this->api("skus/{$sku->id}"), ['sku' => 'ET-1', 'product_name' => $sku->product_name, 'category' => 'Stud', 'material' => '316', 'size' => '35MM'])
            ->assertStatus(202)->assertJsonPath('pending_approval', true);
        $this->assertSame('25MM', $sku->fresh()->size);

        $list = $this->getJson($this->api('sku-change-requests'))->assertOk();
        $this->assertSame(1, $list->json('pending_count'));
        $this->assertSame([['field' => 'size', 'label' => 'Size', 'from' => '25MM', 'to' => '35MM']], $list->json('data.0.changes'));

        // A second change to the same SKU is refused while one is waiting.
        $this->putJson($this->api("skus/{$sku->id}"), ['sku' => 'ET-1', 'product_name' => $sku->product_name, 'category' => 'Stud', 'material' => '316', 'size' => '40MM'])->assertUnprocessable();

        $id = $list->json('data.0.id');
        $this->postJson($this->api("sku-change-requests/{$id}/approve"))->assertForbidden();

        $this->actingAs($this->admin);
        $this->postJson($this->api("sku-change-requests/{$id}/approve"))->assertOk();
        $this->assertSame('35MM', $sku->fresh()->size);
        $this->assertSame(SkuChangeRequest::APPROVED, SkuChangeRequest::find($id)->status);
        $this->postJson($this->api("sku-change-requests/{$id}/approve"))->assertStatus(409);
    }

    public function test_approval_applies_only_proposed_fields(): void
    {
        $sku = $this->sku('ET-2', ['size' => '25MM']);
        $this->actingAs($this->proposer());
        $this->putJson($this->api("skus/{$sku->id}"), ['sku' => 'ET-2', 'product_name' => $sku->product_name, 'category' => 'Stud', 'material' => '316', 'size' => '35MM'])->assertStatus(202);
        $sku->update(['category' => 'Strip']); // changed by someone else meanwhile

        $this->actingAs($this->admin);
        $this->postJson($this->api('sku-change-requests/'.SkuChangeRequest::first()->id.'/approve'))->assertOk();
        $this->assertSame(['Strip', '35MM'], [$sku->fresh()->category, $sku->fresh()->size]);
    }

    public function test_proposed_new_sku_is_created_on_approval_and_can_be_rejected(): void
    {
        $this->actingAs($this->proposer());
        $this->postJson($this->api('skus'), ['sku' => 'NEW-1', 'product_name' => 'New one'])->assertStatus(202);
        $this->postJson($this->api('skus'), ['sku' => 'NEW-2', 'product_name' => 'Other'])->assertStatus(202);
        $this->postJson($this->api('skus'), ['sku' => 'NEW-1', 'product_name' => 'Again'])->assertUnprocessable();
        $this->postJson($this->api('skus'), ['sku' => '', 'product_name' => ''])->assertJsonValidationErrors(['sku', 'product_name']);
        $this->assertSame(0, Sku::where('sku', 'like', 'NEW-%')->count());

        [$one, $two] = SkuChangeRequest::orderBy('id')->pluck('id')->all();
        $this->actingAs($this->admin);
        $this->postJson($this->api("sku-change-requests/{$one}/approve"))->assertOk();
        $this->assertTrue(Sku::where('sku', 'NEW-1')->value('is_active'));
        $this->postJson($this->api("sku-change-requests/{$two}/reject"), [])->assertJsonValidationErrors('note');
        $this->postJson($this->api("sku-change-requests/{$two}/reject"), ['note' => 'Duplicate of another product'])->assertOk();
        $this->assertSame(0, Sku::where('sku', 'NEW-2')->count());

        $this->actingAs($this->proposer()); // another keeper sees none of the others' requests
        $this->assertSame([], $this->getJson($this->api('sku-change-requests?status=all'))->json('data'));
    }

    public function test_requester_can_cancel_and_admin_still_edits_directly(): void
    {
        $user = $this->proposer();
        $this->actingAs($user);
        $this->postJson($this->api('skus'), ['sku' => 'NEW-3', 'product_name' => 'Three'])->assertStatus(202);
        $id = SkuChangeRequest::first()->id;
        $this->actingAs($this->proposer());
        $this->postJson($this->api("sku-change-requests/{$id}/cancel"))->assertForbidden();
        $this->actingAs($user);
        $this->postJson($this->api("sku-change-requests/{$id}/cancel"))->assertOk();
        $this->actingAs($this->admin);
        $this->postJson($this->api("sku-change-requests/{$id}/approve"))->assertStatus(409);
        $this->postJson($this->api('skus'), ['sku' => 'DIRECT', 'product_name' => 'Direct'])->assertCreated();
    }
}
