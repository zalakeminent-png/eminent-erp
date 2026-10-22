<?php

namespace App\Services\Orders;

use App\Http\Controllers\Api\V1\Sales\CustomerController;
use App\Models\Company;
use App\Models\Factory;
use App\Models\Orders\DispatchItem;
use App\Models\Orders\Order;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesCompany;
use App\Models\Stock\Sku;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Validates and saves an order with its lines and lot plan. Lot statuses,
 * shipped dates and packing lists are never taken from the form: they come
 * from dispatches and the packing screens.
 */
class OrderWriter
{
    private const EPSILON = 0.0005;

    public function create(Request $request): Order
    {
        $data = $this->validate($request, null);

        return DB::transaction(function () use ($data) {
            $company = SalesCompany::query()->whereKey($data['sales_company_id'])->lockForUpdate()->firstOrFail();
            $order = new Order;
            $order->sales_company_id = $company->id;
            $order->order_no = OrderNumber::next($company, $data['order_date']);
            $order->status = 'Released';
            $this->fill($order, $data);
            $order->lots = [];
            $order->save();
            $lines = $this->saveItems($order, $data['items']);
            if (($data['lot_count'] ?? 0) >= 2) {
                $order->lots = self::splitIntoLots($lines, (int) $data['lot_count']);
                $order->save();
            }

            return $order;
        });
    }

    public function update(Request $request, Order $order): Order
    {
        $data = $this->validate($request, $order);

        return DB::transaction(function () use ($order, $data) {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->assertDispatchesStillFit($order, $data['items']);
            $this->fill($order, $data);
            $order->save();
            $lines = $this->saveItems($order, $data['items']);
            if (array_key_exists('lots', $data)) {
                $order->lots = $this->mergeLots($order, $data['lots'] ?? [], $lines);
                $order->save();
            }

            return $order;
        });
    }

    /** @return array<string, mixed> */
    private function validate(Request $request, ?Order $order): array
    {
        $companyId = Company::current()?->id;
        $creating = $order === null;
        $validator = Validator::make($request->all(), [
            'sales_company_id' => [$creating ? 'required' : 'prohibited', 'integer',
                Rule::exists('sales_companies', 'id')->where('company_id', $companyId)->where('is_active', true)],
            'order_date' => ['required', 'date_format:Y-m-d'],
            'order_type' => ['required', Rule::in(Order::TYPES)],
            'released_by' => ['required', 'string', 'max:150'],
            'factory_id' => ['required', 'integer', $order && (int) $request->input('factory_id') === $order->factory_id
                ? Rule::exists('factories', 'id')->where('company_id', $companyId)
                : Rule::exists('factories', 'id')->where('company_id', $companyId)->where('is_active', true)],
            'ready_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:order_date'],
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->where('company_id', $companyId)],
            'project_site_name' => ['nullable', 'string', 'max:255'],
            'ship_to' => ['nullable', 'string', 'max:2000'],
            'bill_to' => ['nullable', 'string', 'max:2000'],
            'po_no' => ['nullable', 'string', 'max:100'],
            'po_date' => ['nullable', 'date_format:Y-m-d'],
            'pi_no' => ['nullable', 'string', 'max:100'],
            'pi_date' => ['nullable', 'date_format:Y-m-d'],
            'quotation_no' => ['nullable', 'string', 'max:100'],
            'quotation_date' => ['nullable', 'date_format:Y-m-d'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.line_key' => ['nullable', 'string', 'max:100', 'distinct'],
            'items.*.sku_id' => ['nullable', 'integer', Rule::exists('skus', 'id')->where('company_id', $companyId)],
            'items.*.product_code' => ['required', 'string', 'max:100'],
            'items.*.description' => ['nullable', 'string', 'max:2000'],
            'items.*.material' => ['nullable', 'string', 'max:120'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'items.*.unit' => ['nullable', 'string', 'max:20'],
            'items.*.special_remarks' => ['nullable', 'string', 'max:1000'],
            'items.*.primer_required' => ['sometimes', 'boolean'],
            'items.*.primer_qty' => ['nullable', 'numeric', 'gte:0', 'max:999999999'],
            'lot_count' => [$creating ? 'nullable' : 'prohibited', 'integer', 'min:2', 'max:50'],
            'lots' => [$creating ? 'prohibited' : 'sometimes', 'nullable', 'array', 'max:50'],
            'lots.*.id' => ['nullable', 'string', 'max:100'],
            'lots.*.items' => ['required', 'array'],
            'lots.*.items.*.itemId' => ['required', 'string', 'max:100'],
            'lots.*.items.*.quantity' => ['required', 'numeric', 'gte:0'],
        ], [
            'factory_id.required' => 'Choose the factory that will make this order.',
            'customer_id.required' => 'Choose the customer.',
            'sales_company_id.required' => 'Choose the selling company.',
            'items.required' => 'Add at least one item.',
            'items.*.product_code.required' => 'Choose a product for every line.',
            'items.*.quantity.gt' => 'Quantity must be more than zero.',
            'ready_date.after_or_equal' => 'The ready date cannot be before the order date.',
            'sales_company_id.prohibited' => 'The selling company of an existing order cannot be changed.',
        ]);

        $validator->after(function ($v) use ($request, $order) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }
            $customer = Customer::find($request->integer('customer_id'));
            $changed = ! $order || $order->customer_id !== $customer->id;
            $salesCompanyId = $order?->sales_company_id ?? $request->integer('sales_company_id');
            if ($changed && ! $customer->is_active) {
                $v->errors()->add('customer_id', 'This customer is inactive.');
            } elseif ($changed && $customer->sales_company_id !== $salesCompanyId) {
                $v->errors()->add('customer_id', 'This customer belongs to another selling company.');
            } elseif ($changed && ($missing = $customer->missingFields())) {
                $labels = implode(', ', array_map(fn ($f) => CustomerController::LABELS[$f], $missing));
                $v->errors()->add('customer_id', "Complete the customer's details first: {$labels}.");
            }
            foreach ($request->input('items', []) as $i => $item) {
                if (! empty($item['primer_required']) && ($item['primer_qty'] ?? '') === '') {
                    $v->errors()->add("items.{$i}.primer_qty", 'Enter the primer quantity.');
                }
            }
        });

        return $validator->validate();
    }

    private function fill(Order $order, array $data): void
    {
        $customer = Customer::findOrFail($data['customer_id']);
        $factory = Factory::findOrFail($data['factory_id']);
        $clean = fn ($v) => is_string($v) && trim($v) !== '' ? trim($v) : null;
        $order->fill([
            'order_date' => $data['order_date'], 'order_type' => $data['order_type'], 'released_by' => trim($data['released_by']),
            'factory_id' => $factory->id, 'factory_name' => $factory->name, 'ready_date' => $data['ready_date'] ?? null,
            'customer_id' => $customer->id, 'customer_name' => $customer->name, 'customer_display_name' => self::displayName($customer),
            'project_site_name' => $clean($data['project_site_name'] ?? null) ?? $customer->name,
            'ship_to' => $clean($data['ship_to'] ?? null) ?? $customer->address, 'bill_to' => $clean($data['bill_to'] ?? null),
            'po_no' => $clean($data['po_no'] ?? null), 'po_date' => $data['po_date'] ?? null, 'pi_no' => $clean($data['pi_no'] ?? null),
            'pi_date' => $data['pi_date'] ?? null, 'quotation_no' => $clean($data['quotation_no'] ?? null), 'quotation_date' => $data['quotation_date'] ?? null,
        ]);
        $order->invoice_nos ??= [];
    }

    /**
     * Upserts the lines by line_key and removes lines no longer listed.
     *
     * @return list<array{line_key: string, quantity: float}>
     */
    private function saveItems(Order $order, array $items): array
    {
        $skus = Sku::query()->whereIn('id', collect($items)->pluck('sku_id')->filter())->get()->keyBy('id');
        $lines = [];
        foreach (array_values($items) as $position => $item) {
            $key = ($item['line_key'] ?? null) ?: 'item_'.Str::uuid();
            $sku = isset($item['sku_id']) ? $skus->get($item['sku_id']) : null;
            $primer = (bool) ($item['primer_required'] ?? false);
            $order->items()->updateOrCreate(['line_key' => $key], [
                'position' => $position, 'sku_id' => $sku?->id, 'product_code' => trim($item['product_code']),
                'description' => self::clean($item['description'] ?? null) ?? $sku?->product_name, 'material' => self::clean($item['material'] ?? null),
                'quantity' => $item['quantity'], 'unit' => self::clean($item['unit'] ?? null) ?? $sku?->unit,
                'special_remarks' => self::clean($item['special_remarks'] ?? null), 'primer_required' => $primer, 'primer_qty' => $primer ? $item['primer_qty'] : null,
            ]);
            $lines[] = ['line_key' => $key, 'quantity' => (float) $item['quantity']];
        }
        $order->items()->whereNotIn('line_key', array_column($lines, 'line_key'))->delete();

        return $lines;
    }

    /** A line cannot be removed or cut below what dispatches already hold. */
    private function assertDispatchesStillFit(Order $order, array $items): void
    {
        $held = DispatchItem::query()->join('dispatches', 'dispatches.id', '=', 'dispatch_items.dispatch_id')
            ->where('dispatches.order_id', $order->id)->whereNotIn('dispatches.status', ['Withdrawn', 'Rejected'])
            ->groupBy('dispatch_items.line_key')->selectRaw('dispatch_items.line_key, SUM(dispatch_items.quantity) as qty')->pluck('qty', 'line_key');
        if ($held->isEmpty()) {
            return;
        }
        $submitted = collect($items)->filter(fn ($i) => ! empty($i['line_key']))->keyBy('line_key');
        $codes = $order->items()->pluck('product_code', 'line_key');
        $errors = [];
        foreach ($held as $key => $qty) {
            $code = $codes[$key] ?? $key;
            if (! $submitted->has($key)) {
                $errors['items'] = "{$code} cannot be removed: dispatches already include it.";
            } elseif ((float) $submitted[$key]['quantity'] + self::EPSILON < (float) $qty) {
                $errors['items'] = "{$code} cannot be less than the ".self::qty($qty).' already in dispatches.';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Keeps each lot's status, shipped date and packing list from the saved order. */
    private function mergeLots(Order $order, array $lots, array $lines): array
    {
        $saved = collect($order->getOriginal('lots') ?? $order->lots ?? [])->keyBy('id');
        $keys = array_flip(array_column($lines, 'line_key'));
        $out = [];
        foreach (array_values($lots) as $n => $lot) {
            $items = [];
            foreach ($lot['items'] as $li) {
                if (! isset($keys[$li['itemId']])) {
                    throw ValidationException::withMessages(['lots' => 'A lot refers to an item that is not on the order.']);
                }
                $items[] = ['itemId' => $li['itemId'], 'quantity' => round((float) $li['quantity'], 3)];
            }
            $id = ($lot['id'] ?? null) ?: 'lot_'.Str::uuid();
            $previous = $saved->get($id, []);
            $out[] = array_filter([
                'id' => $id, 'lotNumber' => $n + 1, 'items' => $items, 'status' => $previous['status'] ?? 'Pending',
                'actualDispatchDate' => $previous['actualDispatchDate'] ?? null, 'packingList' => $previous['packingList'] ?? null,
            ], fn ($v) => $v !== null);
        }

        return $out;
    }

    /**
     * Splits every line evenly across the lots; whole quantities stay whole
     * (the first lots take the remainder), as OrderFlow did.
     *
     * @param  list<array{line_key: string, quantity: float}>  $lines
     */
    public static function splitIntoLots(array $lines, int $count): array
    {
        $lots = [];
        for ($i = 0; $i < $count; $i++) {
            $lots[] = ['id' => 'lot_'.Str::uuid(), 'lotNumber' => $i + 1, 'status' => 'Pending', 'items' => array_map(function ($line) use ($i, $count) {
                $q = $line['quantity'];
                if (abs($q - round($q)) < self::EPSILON) {
                    $q = (int) round($q);
                    $share = intdiv($q, $count) + ($i < $q % $count ? 1 : 0);
                } else {
                    $base = floor($q / $count * 1000) / 1000;
                    $share = $i === $count - 1 ? round($q - $base * ($count - 1), 3) : $base;
                }

                return ['itemId' => $line['line_key'], 'quantity' => $share];
            }, $lines)];
        }

        return $lots;
    }

    /** "Name - State" when another customer of the company has the same name. */
    public static function displayName(Customer $customer): string
    {
        $twins = Customer::query()->where('sales_company_id', $customer->sales_company_id)->whereKeyNot($customer->id)
            ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($customer->name))])->exists();
        $where = $customer->state ?: $customer->country;

        return $twins && $where ? "{$customer->name} - {$where}" : $customer->name;
    }

    private static function clean(?string $value): ?string
    {
        return $value !== null && trim($value) !== '' ? trim($value) : null;
    }

    private static function qty(float|string $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.');
    }
}
