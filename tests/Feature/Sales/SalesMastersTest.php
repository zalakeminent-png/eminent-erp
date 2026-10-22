<?php

namespace Tests\Feature\Sales;

use App\Models\Sales\Customer;
use App\Models\Sales\CustomerDocument;
use App\Models\Sales\SalesCompany;
use App\Models\Stock\Sku;
use App\Models\Stock\SkuDrawing;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Selling companies, customers (+ documents) and SKU images/drawings brought over from OrderFlow. */
class SalesMastersTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->createAdmin();
    }

    private function salesCompany(string $prefix = 'EO', array $extra = []): SalesCompany
    {
        return SalesCompany::create(array_merge(['name' => "Company {$prefix}", 'prefix' => $prefix, 'is_active' => true], $extra));
    }

    private function domestic(SalesCompany $company, array $extra = []): array
    {
        return array_merge([
            'type' => 'domestic', 'sales_company_id' => $company->id, 'name' => 'Acme Infra Pvt Ltd', 'gstin' => '24abcde1234f1z5',
            'address' => 'Plot 1, GIDC, Ahmedabad', 'contact_person' => 'R. Shah', 'phone' => '9800000000', 'email' => 'buy@acme.test',
            'category' => 'Private Limited Company',
        ], $extra);
    }

    public function test_selling_company_crud_prefix_rules_and_logo(): void
    {
        Storage::fake('public');
        $this->actingAs($this->admin);
        $id = $this->postJson($this->api('sales-companies'), ['name' => 'Eminent Overseas', 'prefix' => 'eo', 'gstin' => '24ABCDE1234F1Z5'])
            ->assertCreated()->assertJsonPath('data.prefix', 'EO')->json('data.id');
        $this->postJson($this->api('sales-companies'), ['name' => 'Copy', 'prefix' => 'EO'])->assertJsonValidationErrors(['prefix']);
        $this->postJson($this->api('sales-companies'), ['name' => 'Bad', 'prefix' => 'E O', 'gstin' => '123'])->assertJsonValidationErrors(['prefix', 'gstin']);

        $this->putJson($this->api("sales-companies/{$id}"), ['name' => 'Eminent Overseas LLP', 'prefix' => 'EO'])->assertOk()->assertJsonPath('data.name', 'Eminent Overseas LLP');
        $this->post($this->api("sales-companies/{$id}/logo"), ['logo' => UploadedFile::fake()->image('logo.png')], ['Accept' => 'application/json'])->assertOk();
        $path = SalesCompany::find($id)->logo_path;
        Storage::disk('public')->assertExists($path);
        $this->deleteJson($this->api("sales-companies/{$id}/logo"))->assertOk()->assertJsonPath('data.logo_url', null);
        Storage::disk('public')->assertMissing($path);

        $this->patchJson($this->api("sales-companies/{$id}/status"), ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->getJson($this->api('sales-companies/options'))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_domestic_customer_derives_pan_and_state_and_rejects_duplicate_gstin(): void
    {
        $eo = $this->salesCompany('EO');
        $eepl = $this->salesCompany('EEPL');
        $this->actingAs($this->admin);

        $this->postJson($this->api('customers'), $this->domestic($eo))->assertCreated()
            ->assertJsonPath('data.gstin', '24ABCDE1234F1Z5')->assertJsonPath('data.pan', 'ABCDE1234F')
            ->assertJsonPath('data.state', 'Gujarat')->assertJsonPath('data.country', 'India')->assertJsonPath('data.missing_fields', []);

        $this->postJson($this->api('customers'), $this->domestic($eo, ['name' => 'Other name']))->assertJsonValidationErrors(['gstin']);
        $this->postJson($this->api('customers'), $this->domestic($eepl))->assertCreated(); // same GSTIN under another selling company is allowed
        $this->postJson($this->api('customers'), $this->domestic($eo, ['gstin' => '25ABCDE1234F1Z5', 'email' => 'not-an-email', 'phone' => '']))
            ->assertJsonValidationErrors(['gstin', 'email', 'phone']);

        $this->assertSame(['EO'], array_column(array_column($this->getJson($this->api("customers?sales_company_id={$eo->id}&search=abcde1234"))->json('data'), 'sales_company'), 'prefix'));
        $this->assertCount(2, $this->getJson($this->api('customers?search=acme'))->json('data'));
        $this->get($this->api('customers?export=1'))->assertOk();
    }

    public function test_export_customer_needs_country_and_has_no_gst(): void
    {
        $eo = $this->salesCompany();
        $this->actingAs($this->admin);
        $base = ['type' => 'export', 'sales_company_id' => $eo->id, 'name' => 'Gulf Build LLC', 'address' => 'Muscat', 'contact_person' => 'A. Said', 'phone' => '+968 1', 'email' => 'a@gulf.test'];

        $this->postJson($this->api('customers'), $base)->assertJsonValidationErrors(['country']);
        $id = $this->postJson($this->api('customers'), $base + ['country' => 'Oman', 'gstin' => '24ABCDE1234F1Z5', 'vat_no' => 'OM123'])->assertCreated()
            ->assertJsonPath('data.gstin', null)->assertJsonPath('data.state', null)->assertJsonPath('data.vat_no', 'OM123')->json('data.id');
        $this->postJson($this->api('customers'), array_merge($base, ['name' => ' gulf build llc ', 'country' => 'oman']))->assertJsonValidationErrors(['name']);

        $this->patchJson($this->api("customers/{$id}/status"), ['is_active' => false])->assertOk();
        $this->assertSame([], $this->getJson($this->api('customers/options'))->json('data'));
    }

    public function test_imported_incomplete_customer_reports_missing_fields(): void
    {
        $eo = $this->salesCompany();
        $customer = Customer::create(['sales_company_id' => $eo->id, 'type' => 'domestic', 'name' => 'Old record', 'is_active' => true]);
        $this->actingAs($this->admin);

        $this->getJson($this->api("customers/{$customer->id}"))->assertOk()
            ->assertJsonPath('data.missing_fields', ['gstin', 'address', 'contact_person', 'phone', 'email']);
    }

    public function test_customer_csv_import_validates_before_creating(): void
    {
        $eo = $this->salesCompany();
        Customer::create(['sales_company_id' => $eo->id, 'type' => 'domestic', 'name' => 'Existing', 'gstin' => '27AAAAA0000A1Z5', 'is_active' => true]);
        $this->actingAs($this->admin);
        $csv = "Company Name,GST Number,Registered (Bill To) Address,Contact Person,Phone,Email,City,Payment Terms,Category\n"
            ."New Co,24ABCDE1234F1Z5,Addr,Ravi,98,n@co.test,Surat,30 days,LLP\n"
            ."Existing,27AAAAA0000A1Z5,Addr,X,1,x@x.test,,,\n"
            ."Dup Co,24ABCDE1234F1Z5,Addr,Y,2,y@y.test,,,\n"
            ."Broken,BADGST,,,,,,,Alien\n";
        $file = fn () => UploadedFile::fake()->createWithContent('c.csv', $csv);

        $this->post($this->api('customers/import'), ['file' => $file(), 'type' => 'domestic', 'sales_company_id' => $eo->id, 'dry_run' => 1], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('summary', ['total' => 4, 'ready' => 1, 'created' => 0, 'skipped' => 1, 'failed' => 2]);
        $this->post($this->api('customers/import'), ['file' => $file(), 'type' => 'domestic', 'sales_company_id' => $eo->id], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('summary.created', 1);
        $created = Customer::where('name', 'New Co')->sole();
        $this->assertSame(['Gujarat', 'ABCDE1234F', 'LLP', 'India'], [$created->state, $created->pan, $created->category, $created->country]);
    }

    public function test_customer_documents_are_private_and_removed_with_the_customer(): void
    {
        Storage::fake('local');
        $eo = $this->salesCompany();
        $this->actingAs($this->admin);
        $customerId = $this->postJson($this->api('customers'), $this->domestic($eo))->json('data.id');

        $this->post($this->api("customers/{$customerId}/documents"), ['type' => 'GST Certificate', 'file' => UploadedFile::fake()->create('gst.exe', 10)], ['Accept' => 'application/json'])
            ->assertJsonValidationErrors(['file']);
        $docId = $this->post($this->api("customers/{$customerId}/documents"), ['type' => 'GST Certificate', 'file' => UploadedFile::fake()->create('gst.pdf', 50, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.file_name', 'gst.pdf')->json('data.id');
        $this->getJson($this->api("customers/{$customerId}"))->assertJsonPath('data.documents.0.type', 'GST Certificate');
        $this->get($this->api("customer-documents/{$docId}/download"))->assertOk();

        $viewer = $this->createUserWithPermissions(['customers.view']);
        $this->actingAs($viewer)->getJson($this->api("customers/{$customerId}"))->assertOk()->assertJsonPath('data.documents', null);
        $this->get($this->api("customer-documents/{$docId}/download"))->assertForbidden();
        $this->postJson($this->api('customers'), $this->domestic($eo, ['gstin' => '07ABCDE1234F1Z5']))->assertForbidden();

        $path = CustomerDocument::find($docId)->path;
        $this->actingAs($this->admin)->deleteJson($this->api("customers/{$customerId}"))->assertOk();
        Storage::disk('local')->assertMissing($path);
        $this->assertSame(0, CustomerDocument::count());
    }

    public function test_sku_selling_company_image_and_drawings(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $eo = $this->salesCompany();
        $this->actingAs($this->admin);
        $id = $this->postJson($this->api('skus'), ['sku' => 'ET-WTS001', 'product_name' => 'Tactile stud', 'material' => 'SS 316', 'unit' => 'Nos', 'sales_company_id' => $eo->id])
            ->assertCreated()->assertJsonPath('data.sales_company.prefix', 'EO')->json('data.id');
        $this->assertCount(1, $this->getJson($this->api("skus?sales_company_id={$eo->id}"))->json('data'));

        $this->post($this->api("skus/{$id}/image"), ['image' => UploadedFile::fake()->image('stud.jpg')], ['Accept' => 'application/json'])->assertOk();
        $this->assertNotNull(Sku::find($id)->image_path);

        $drawingId = $this->post($this->api("skus/{$id}/drawings"), ['revision' => 'R0', 'file' => UploadedFile::fake()->create('d.pdf', 100, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertCreated()->json('data.id');
        $first = SkuDrawing::find($drawingId)->path;
        $this->post($this->api("sku-drawings/{$drawingId}"), ['revision' => 'R1', 'file' => UploadedFile::fake()->create('d2.pdf', 100, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.revision', 'R1')->assertJsonPath('data.file_name', 'd2.pdf');
        Storage::disk('local')->assertMissing($first);
        $this->getJson($this->api("skus/{$id}"))->assertJsonPath('data.drawings.0.revision', 'R1');

        $viewer = $this->createUserWithPermissions(['skus.view']);
        $this->actingAs($viewer)->get($this->api("sku-drawings/{$drawingId}/download"))->assertOk();
        $this->deleteJson($this->api("sku-drawings/{$drawingId}"))->assertForbidden();
        $this->actingAs($this->admin)->deleteJson($this->api("sku-drawings/{$drawingId}"))->assertOk();
        $this->assertSame(0, SkuDrawing::count());
    }
}
