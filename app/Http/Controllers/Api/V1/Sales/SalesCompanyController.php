<?php

namespace App\Http\Controllers\Api\V1\Sales;

use App\Http\Controllers\Api\V1\Structure\ChangesStatus;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Sales\SalesCompany;
use App\Services\ActivityLogger;
use App\Support\Gst;
use App\Support\Search;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** Selling companies: the legal entities that issue orders, each with its own prefix. */
class SalesCompanyController extends Controller
{
    use ChangesStatus;

    public function __construct(private readonly ActivityLogger $activity) {}

    public function index(Request $request): JsonResponse
    {
        $query = SalesCompany::query()->forCurrentCompany()->withCount('customers')->orderBy('name');
        if ($term = trim((string) $request->query('search'))) {
            $like = Search::like($term);
            $query->where(fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(prefix) LIKE ?', [$like])->orWhereRaw('LOWER(gstin) LIKE ?', [$like]));
        }
        if (in_array($request->query('status'), ['active', 'inactive'], true)) {
            $query->where('is_active', $request->query('status') === 'active');
        }

        return response()->json(['data' => $query->get()->map(fn (SalesCompany $c) => self::rowFor($c))]);
    }

    /** Active companies for pickers on other screens. */
    public function options(): JsonResponse
    {
        return response()->json(['data' => SalesCompany::query()->forCurrentCompany()->active()->orderBy('name')->get()
            ->map(fn (SalesCompany $c) => ['id' => $c->id, 'name' => $c->name, 'prefix' => $c->prefix])]);
    }

    public function show(SalesCompany $salesCompany): JsonResponse
    {
        $this->ensureCompany($salesCompany);

        return response()->json(['data' => self::rowFor($salesCompany->loadCount('customers'))]);
    }

    public function store(Request $request): JsonResponse
    {
        $company = SalesCompany::create($this->validated($request));
        $this->activity->log('sales-company.created', $company, ['prefix' => $company->prefix], "Created selling company {$company->name}");

        return response()->json(['data' => self::rowFor($company->refresh()), 'message' => "{$company->name} created."], 201);
    }

    public function update(Request $request, SalesCompany $salesCompany): JsonResponse
    {
        $this->ensureCompany($salesCompany);
        $data = $this->validated($request, $salesCompany);
        $before = $salesCompany->only(array_keys($data));
        $salesCompany->update($data);
        if ($changes = $this->activity->diff($before, $salesCompany->only(array_keys($data)))) {
            $this->activity->log('sales-company.updated', $salesCompany, ['changes' => $changes], "Updated selling company {$salesCompany->name}");
        }

        return response()->json(['data' => self::rowFor($salesCompany->refresh()), 'message' => 'Selling company saved.']);
    }

    public function updateStatus(Request $request, SalesCompany $salesCompany): JsonResponse
    {
        $this->ensureCompany($salesCompany);
        $this->changeStatus($request, $salesCompany, 'sales-companies', 'sales-company');

        return response()->json(['data' => self::rowFor($salesCompany->refresh()),
            'message' => $salesCompany->is_active ? 'Selling company activated.' : 'Selling company deactivated. Its customers and history are kept.']);
    }

    public function uploadLogo(Request $request, SalesCompany $salesCompany): JsonResponse
    {
        $this->ensureCompany($salesCompany);
        $request->validate(['logo' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.config('erp.company.logo_max_kb')]]);
        $old = $salesCompany->logo_path;
        $salesCompany->forceFill(['logo_path' => $request->file('logo')->store('sales-company-logos', SalesCompany::LOGO_DISK)])->save();
        if ($old) {
            Storage::disk(SalesCompany::LOGO_DISK)->delete($old);
        }
        $this->activity->log('sales-company.updated', $salesCompany, ['logo' => 'replaced'], "Updated logo of {$salesCompany->name}");

        return response()->json(['data' => self::rowFor($salesCompany), 'message' => 'Logo updated.']);
    }

    public function removeLogo(SalesCompany $salesCompany): JsonResponse
    {
        $this->ensureCompany($salesCompany);
        if ($old = $salesCompany->logo_path) {
            $salesCompany->forceFill(['logo_path' => null])->save();
            Storage::disk(SalesCompany::LOGO_DISK)->delete($old);
            $this->activity->log('sales-company.updated', $salesCompany, ['logo' => 'removed'], "Removed logo of {$salesCompany->name}");
        }

        return response()->json(['data' => self::rowFor($salesCompany), 'message' => 'Logo removed.']);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?SalesCompany $company = null): array
    {
        $request->merge(['gstin' => Gst::normalize($request->input('gstin')), 'prefix' => strtoupper(trim((string) $request->input('prefix')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'prefix' => ['required', 'string', 'max:30', 'regex:/^[A-Z0-9][A-Z0-9\-\/]*$/',
                Rule::unique('sales_companies', 'prefix')->where('company_id', Company::current()?->id)->ignore($company?->id)],
            'gstin' => ['nullable', 'string', 'size:15', fn ($attr, $value, $fail) => Gst::isValid($value) ? null : $fail('Enter a valid 15-character GSTIN, e.g. 24ABCDE1234F1Z5.')],
            'address' => ['nullable', 'string', 'max:1000'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'is_active' => [$company ? 'prohibited' : 'sometimes', 'boolean'],
        ], [
            'prefix.unique' => 'Another selling company already uses this prefix.',
            'prefix.regex' => 'Use letters, numbers, "-" or "/" only, e.g. EO or EEPL.',
            'is_active.prohibited' => 'Use Activate/Deactivate to change the status.',
        ]);
        foreach (['address', 'email', 'phone'] as $f) {
            $data[$f] = isset($data[$f]) && trim($data[$f]) !== '' ? trim($data[$f]) : null;
        }
        $data['name'] = trim($data['name']);

        return $data;
    }

    private function ensureCompany(SalesCompany $company): void
    {
        abort_unless($company->company_id === Company::current()?->id, 404);
    }

    /** @return array<string, mixed> */
    public static function rowFor(SalesCompany $c): array
    {
        return [
            'id' => $c->id, 'name' => $c->name, 'prefix' => $c->prefix, 'gstin' => $c->gstin, 'address' => $c->address,
            'email' => $c->email, 'phone' => $c->phone, 'logo_url' => $c->logoUrl(), 'is_active' => $c->is_active,
            'customers_count' => $c->customers_count ?? null, 'created_at' => $c->created_at?->toIso8601String(),
        ];
    }
}
