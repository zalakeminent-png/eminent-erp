<?php

namespace App\Http\Controllers\Api\V1\Sales;

use App\Http\Controllers\Api\V1\Stock\SkuController;
use App\Http\Controllers\Api\V1\Structure\ChangesStatus;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Sales\Customer;
use App\Models\Sales\CustomerDocument;
use App\Services\ActivityLogger;
use App\Support\Csv;
use App\Support\Gst;
use App\Support\Search;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Customer master. Each customer belongs to one selling company. Domestic
 * customers are unique by GSTIN within their selling company; export
 * customers by name + country.
 */
class CustomerController extends Controller
{
    use ChangesStatus;

    private const SORTABLE = ['name', 'city', 'state', 'country', 'created_at'];

    public const LABELS = [
        'name' => 'Company Name', 'gstin' => 'GST Number', 'country' => 'Country', 'address' => 'Registered (Bill To) Address',
        'contact_person' => 'Contact Person', 'phone' => 'Phone', 'email' => 'Email', 'city' => 'City', 'vat_no' => 'VAT / Tax ID',
        'pan' => 'PAN', 'payment_terms' => 'Payment Terms', 'category' => 'Category',
    ];

    private const IMPORT_COLUMNS = [
        'name' => ['company name', 'name', 'customer name', 'customer'],
        'gstin' => ['gst number', 'gstin', 'gst no', 'gst'],
        'country' => ['country'],
        'address' => ['registered (bill to) address', 'address', 'bill to address', 'registered address'],
        'contact_person' => ['contact person', 'contact person name', 'contact'],
        'phone' => ['phone', 'phone number', 'mobile'],
        'email' => ['email', 'email id'],
        'city' => ['city'],
        'vat_no' => ['vat / tax id', 'vat no', 'vat', 'tax id', 'vat / tax registration id'],
        'payment_terms' => ['payment terms'],
        'category' => ['category'],
    ];

    public function __construct(private readonly ActivityLogger $activity) {}

    public function index(Request $request): JsonResponse|StreamedResponse
    {
        $query = $this->filtered($request)->with('salesCompany:id,name,prefix');
        $sort = in_array($request->query('sort'), self::SORTABLE, true) ? $request->query('sort') : 'name';
        $query->orderBy($sort, $request->query('direction') === 'desc' ? 'desc' : 'asc')->orderBy('id');

        if ($request->query('export')) {
            abort_unless($request->user()->can('customers.export'), 403);

            return Csv::download('customers', ['Selling Company', 'Type', 'Company Name', 'GST Number', 'PAN', 'State Code', 'State', 'City', 'Country',
                'Registered (Bill To) Address', 'Contact Person', 'Phone', 'Email', 'VAT / Tax ID', 'Payment Terms', 'Category', 'Status'],
                $query->cursor()->map(fn (Customer $c) => [$c->salesCompany?->name, Customer::TYPES[$c->type] ?? $c->type, $c->name, $c->gstin, $c->pan,
                    $c->state_code, $c->state, $c->city, $c->country, $c->address, $c->contact_person, $c->phone, $c->email, $c->vat_no, $c->payment_terms,
                    $c->category === 'Other' && $c->category_other ? "Other: {$c->category_other}" : $c->category, $c->is_active ? 'Active' : 'Inactive']));
        }

        $page = $query->paginate(min(100, $request->integer('per_page', 25) ?: 25))->withQueryString();

        return response()->json([
            'data' => collect($page->items())->map(fn (Customer $c) => self::rowFor($c)),
            'meta' => SkuController::meta($page),
        ]);
    }

    /** Active customers for pickers (orders). */
    public function options(Request $request): JsonResponse
    {
        $query = Customer::query()->forCurrentCompany()->active()->with('salesCompany:id,name,prefix')->orderBy('name');
        if ($request->filled('sales_company_id')) {
            $query->where('sales_company_id', $request->integer('sales_company_id'));
        }
        if ($term = trim((string) $request->query('search'))) {
            $like = Search::like($term);
            $query->where(fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(gstin) LIKE ?', [$like])->orWhereRaw('LOWER(city) LIKE ?', [$like]));
        }

        return response()->json(['data' => $query->limit(30)->get()->map(fn (Customer $c) => self::rowFor($c))]);
    }

    public function show(Customer $customer): JsonResponse
    {
        $this->ensureCompany($customer);
        $customer->load(['salesCompany:id,name,prefix', 'creator:id,first_name,last_name', 'updater:id,first_name,last_name']);
        $canSeeDocuments = request()->user()->can('customer-documents.view');

        return response()->json(['data' => self::rowFor($customer) + [
            'created_by' => $customer->creator?->full_name,
            'updated_by' => $customer->updater?->full_name,
            'updated_at' => $customer->updated_at?->toIso8601String(),
            'documents' => $canSeeDocuments ? $customer->documents()->with('uploader:id,first_name,last_name')->get()->map(fn (CustomerDocument $d) => CustomerDocumentController::rowFor($d)) : null,
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $customer = Customer::create($this->validated($request));
        $this->activity->log('customer.created', $customer, ['name' => $customer->name, 'type' => $customer->type], "Created customer {$customer->name}");

        return response()->json(['data' => self::rowFor($customer->refresh()->load('salesCompany:id,name,prefix')), 'message' => "Customer {$customer->name} created."], 201);
    }

    public function update(Request $request, Customer $customer): JsonResponse
    {
        $this->ensureCompany($customer);
        $data = $this->validated($request, $customer);
        $before = $customer->only(array_keys($data));
        $customer->update($data);
        if ($changes = $this->activity->diff($before, $customer->only(array_keys($data)))) {
            $this->activity->log('customer.updated', $customer, ['changes' => $changes], "Updated customer {$customer->name}");
        }

        return response()->json(['data' => self::rowFor($customer->refresh()->load('salesCompany:id,name,prefix')), 'message' => 'Customer saved.']);
    }

    public function updateStatus(Request $request, Customer $customer): JsonResponse
    {
        $this->ensureCompany($customer);
        $this->changeStatus($request, $customer, 'customers', 'customer');

        return response()->json(['data' => self::rowFor($customer->refresh()->load('salesCompany:id,name,prefix')),
            'message' => $customer->is_active ? 'Customer activated.' : 'Customer deactivated. Its history is kept.']);
    }

    /** Permanently deletes a customer and its documents (files included). */
    public function destroy(Customer $customer): JsonResponse
    {
        $this->ensureCompany($customer);
        $snapshot = $customer->only(['id', 'name', 'type', 'gstin', 'country', 'sales_company_id']);
        $paths = $customer->documents()->pluck('path')->all();
        DB::transaction(fn () => $customer->delete());
        Storage::disk(CustomerDocument::DISK)->delete($paths);
        $this->activity->log('customer.deleted', null, $snapshot, "Deleted customer {$snapshot['name']}");

        return response()->json(['message' => "Customer {$snapshot['name']} deleted."]);
    }

    public function template(Request $request): StreamedResponse
    {
        $type = $request->query('type') === Customer::EXPORT ? Customer::EXPORT : Customer::DOMESTIC;
        $headers = $type === Customer::EXPORT
            ? ['Company Name', 'Country', 'Registered (Bill To) Address', 'Contact Person', 'Phone', 'Email', 'City', 'VAT / Tax ID', 'Payment Terms', 'Category']
            : ['Company Name', 'GST Number', 'Registered (Bill To) Address', 'Contact Person', 'Phone', 'Email', 'City', 'Payment Terms', 'Category'];

        return Csv::download("customer-import-template-{$type}", $headers, []);
    }

    /**
     * CSV import of domestic or export customers into one selling company.
     * With dry_run=1 only validates. Existing customers (same GSTIN, or same
     * name + country for export) are skipped, never changed.
     */
    public function import(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:5120', 'extensions:csv,txt'],
            'dry_run' => ['sometimes', 'boolean'],
            'type' => ['required', Rule::in(array_keys(Customer::TYPES))],
            'sales_company_id' => ['required', 'integer', $this->activeSalesCompanyRule()],
        ], ['file.extensions' => 'Upload a .csv file (in Excel: File → Save As → CSV).', 'sales_company_id.required' => 'Choose the selling company.']);
        $type = $request->input('type');
        $salesCompanyId = $request->integer('sales_company_id');
        $rows = Csv::read($request->file('file'), self::IMPORT_COLUMNS, $type === Customer::EXPORT ? ['name', 'country'] : ['name', 'gstin']);

        $existing = Customer::query()->where('sales_company_id', $salesCompanyId)->where('type', $type)->get(['name', 'gstin', 'country'])
            ->mapWithKeys(fn (Customer $c) => [self::identity($type, $c->name, $c->gstin, $c->country) => true]);
        $seen = [];
        $results = [];
        foreach ($rows as ['row' => $number, 'values' => $v]) {
            $v['gstin'] = $type === Customer::DOMESTIC ? Gst::normalize($v['gstin']) : null;
            $errors = $this->rowErrors($v, $type);
            $key = self::identity($type, $v['name'], $v['gstin'], $v['country']);
            if (! $errors && isset($seen[$key])) {
                $errors[] = "Same customer as row {$seen[$key]}.";
            }
            $seen[$key] ??= $number;
            $status = $errors ? 'failed' : (isset($existing[$key]) ? 'skipped' : 'ok');
            $results[] = ['row' => $number, 'sku' => $v['name'], 'status' => $status, 'values' => $v,
                'message' => $errors ? implode(' ', $errors) : ($status === 'skipped' ? 'Customer already exists — not changed.' : 'Ready to import.')];
        }

        $created = 0;
        if (! $request->boolean('dry_run')) {
            DB::transaction(function () use ($results, $type, $salesCompanyId, &$created) {
                foreach ($results as $r) {
                    if ($r['status'] !== 'ok') {
                        continue;
                    }
                    $v = $r['values'];
                    Customer::create(self::withDerivedGst([
                        'sales_company_id' => $salesCompanyId, 'type' => $type, 'name' => $v['name'], 'gstin' => $v['gstin'],
                        'country' => $type === Customer::EXPORT ? $v['country'] : 'India', 'address' => $v['address'], 'contact_person' => $v['contact_person'],
                        'phone' => $v['phone'], 'email' => $v['email'], 'city' => $v['city'] ?: null, 'vat_no' => $type === Customer::EXPORT ? ($v['vat_no'] ?: null) : null,
                        'payment_terms' => $v['payment_terms'] ?: null, 'category' => self::category($v['category']), 'is_active' => true,
                    ]));
                    $created++;
                }
            });
            $this->activity->log('customer.imported', null, ['created' => $created, 'type' => $type, 'sales_company_id' => $salesCompanyId], "Imported {$created} customer(s)");
        }

        return response()->json(SkuController::importSummary($results, $created, $request->boolean('dry_run')));
    }

    /** @return list<string> */
    private function rowErrors(array $v, string $type): array
    {
        $errors = [];
        foreach (Customer::REQUIRED[$type] as $field) {
            if (trim((string) $v[$field]) === '') {
                $errors[] = self::LABELS[$field].' is required.';
            }
        }
        if ($type === Customer::DOMESTIC && $v['gstin'] && ! Gst::isValid($v['gstin'])) {
            $errors[] = 'GST Number is not a valid 15-character GSTIN.';
        }
        if ($v['email'] !== '' && ! filter_var($v['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Email is not valid.';
        }
        if (mb_strlen($v['name']) > 255) {
            $errors[] = 'Company Name is longer than 255 characters.';
        }
        if ($v['category'] !== '' && self::category($v['category']) === null) {
            $errors[] = 'Category must be one of: '.implode(', ', Customer::CATEGORIES).'.';
        }

        return $errors;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Customer $customer = null): array
    {
        $type = $request->input('type');
        $request->merge(['gstin' => $type === Customer::DOMESTIC ? Gst::normalize($request->input('gstin')) : null]);
        $required = Customer::REQUIRED[$type] ?? [];
        $req = fn (string $f) => in_array($f, $required, true) ? 'required' : 'nullable';

        $data = Validator::make($request->all(), [
            'type' => ['required', Rule::in(array_keys(Customer::TYPES))],
            'sales_company_id' => ['required', 'integer', $customer && $customer->sales_company_id === $request->integer('sales_company_id')
                ? Rule::exists('sales_companies', 'id')->where('company_id', Company::current()?->id) : $this->activeSalesCompanyRule()],
            'name' => ['required', 'string', 'max:255'],
            'gstin' => [$req('gstin'), 'string', fn ($attr, $value, $fail) => Gst::isValid($value) ? null : $fail('Enter a valid 15-character GSTIN, e.g. 24ABCDE1234F1Z5.')],
            'country' => [$req('country'), 'string', 'max:100'],
            'address' => [$req('address'), 'string', 'max:2000'],
            'contact_person' => [$req('contact_person'), 'string', 'max:150'],
            'phone' => [$req('phone'), 'string', 'max:60'],
            'email' => [$req('email'), 'email', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'vat_no' => ['nullable', 'string', 'max:60'],
            'payment_terms' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', Rule::in(Customer::CATEGORIES)],
            'category_other' => ['nullable', 'required_if:category,Other', 'string', 'max:120'],
            'is_active' => [$customer ? 'prohibited' : 'sometimes', 'boolean'],
        ], [
            'sales_company_id.required' => 'Choose the selling company.',
            'category_other.required_if' => 'Describe the category.',
            'is_active.prohibited' => 'Use Activate/Deactivate to change the status.',
        ], self::LABELS)->after(function ($validator) use ($request, $type, $customer) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $duplicate = Customer::query()->where('sales_company_id', $request->integer('sales_company_id'))->where('type', $type)
                ->when($customer, fn ($q) => $q->whereKeyNot($customer->id))
                ->when($type === Customer::DOMESTIC,
                    fn ($q) => $q->where('gstin', $request->input('gstin')),
                    fn ($q) => $q->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($request->input('name')))])
                        ->whereRaw('LOWER(TRIM(country)) = ?', [mb_strtolower(trim((string) $request->input('country')))]))
                ->first();
            if ($duplicate) {
                $validator->errors()->add($type === Customer::DOMESTIC ? 'gstin' : 'name', "This customer already exists for the selling company ({$duplicate->name}).");
            }
        })->validate();

        foreach (['country', 'address', 'contact_person', 'phone', 'email', 'city', 'vat_no', 'payment_terms', 'category', 'category_other'] as $f) {
            $data[$f] = isset($data[$f]) && trim($data[$f]) !== '' ? trim($data[$f]) : null;
        }
        $data['name'] = trim($data['name']);
        if ($type === Customer::DOMESTIC) {
            $data['country'] = 'India';
            $data['vat_no'] = null;
        }
        if (($data['category'] ?? null) !== 'Other') {
            $data['category_other'] = null;
        }

        return self::withDerivedGst($data);
    }

    /** PAN, state code and state always follow the GSTIN; export customers have none. */
    private static function withDerivedGst(array $data): array
    {
        $derived = Gst::derive($data['gstin'] ?? null);

        return array_merge($data, ['pan' => $derived['pan'] ?? null, 'state_code' => $derived['state_code'] ?? null, 'state' => $derived['state'] ?? null]);
    }

    private static function identity(string $type, ?string $name, ?string $gstin, ?string $country): string
    {
        return $type === Customer::DOMESTIC
            ? 'gst:'.strtoupper((string) $gstin)
            : 'name:'.mb_strtolower(trim((string) $name)).'|'.mb_strtolower(trim((string) $country));
    }

    private static function category(string $value): ?string
    {
        foreach (Customer::CATEGORIES as $category) {
            if (strcasecmp($category, trim($value)) === 0) {
                return $category;
            }
        }

        return null;
    }

    private function activeSalesCompanyRule(): Exists
    {
        return Rule::exists('sales_companies', 'id')->where('company_id', Company::current()?->id)->where('is_active', true);
    }

    private function filtered(Request $request): Builder
    {
        $query = Customer::query()->forCurrentCompany();
        if ($term = trim((string) $request->query('search'))) {
            $like = Search::like($term);
            $query->where(fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(gstin) LIKE ?', [$like])
                ->orWhereRaw('LOWER(city) LIKE ?', [$like])->orWhereRaw('LOWER(contact_person) LIKE ?', [$like]));
        }
        if (in_array($request->query('type'), array_keys(Customer::TYPES), true)) {
            $query->where('type', $request->query('type'));
        }
        if ($request->filled('sales_company_id')) {
            $query->where('sales_company_id', $request->integer('sales_company_id'));
        }
        if (in_array($request->query('status'), ['active', 'inactive'], true)) {
            $query->where('is_active', $request->query('status') === 'active');
        }

        return $query;
    }

    private function ensureCompany(Customer $customer): void
    {
        abort_unless($customer->company_id === Company::current()?->id, 404);
    }

    /** @return array<string, mixed> */
    public static function rowFor(Customer $c): array
    {
        return [
            'id' => $c->id, 'type' => $c->type, 'name' => $c->name, 'gstin' => $c->gstin, 'pan' => $c->pan, 'vat_no' => $c->vat_no,
            'state_code' => $c->state_code, 'state' => $c->state, 'city' => $c->city, 'country' => $c->country, 'address' => $c->address,
            'contact_person' => $c->contact_person, 'phone' => $c->phone, 'email' => $c->email, 'payment_terms' => $c->payment_terms,
            'category' => $c->category, 'category_other' => $c->category_other, 'is_active' => $c->is_active,
            'sales_company' => $c->relationLoaded('salesCompany') && $c->salesCompany
                ? ['id' => $c->salesCompany->id, 'name' => $c->salesCompany->name, 'prefix' => $c->salesCompany->prefix] : null,
            'sales_company_id' => $c->sales_company_id,
            'missing_fields' => $c->missingFields(),
            'created_at' => $c->created_at?->toIso8601String(),
        ];
    }
}
