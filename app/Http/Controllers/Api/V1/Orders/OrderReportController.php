<?php

namespace App\Http\Controllers\Api\V1\Orders;

use App\Http\Controllers\Controller;
use App\Models\Orders\Dispatch;
use App\Models\Orders\Order;
use App\Models\Orders\OrderItem;
use App\Models\Orders\RawMaterialRequest;
use App\Services\Orders\ShippedQuantities;
use App\Support\Csv;
use App\Support\Search;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Order overview (dashboard), pending shipments and order reports, ported
 * from OrderFlow. Customer, type and PO columns are office information
 * (orders.update), as in OrderFlow.
 */
class OrderReportController extends Controller
{
    use Concerns\OrderAccess;

    /** Report name => filter, in display order. */
    public const REPORTS = [
        'all' => 'All Orders',
        'pending' => 'Pending Orders',
        'fully-dispatched' => 'Full Order Dispatched Orders',
        'delayed' => 'Delayed Orders',
        'domestic' => 'Domestic Orders',
        'export' => 'Export Orders',
        'dispatch' => 'Dispatch Report',
        'lot-wise' => 'Lot-wise Report',
    ];

    private const OFFICE_ONLY = ['domestic', 'export'];

    public function overview(Request $request): JsonResponse
    {
        $orders = $this->scopeOrders(Order::query())->when($request->filled('sales_company_id'), fn ($q) => $q->where('sales_company_id', $request->integer('sales_company_id')))
            ->with('salesCompany:id,name,prefix')->get();
        $today = now()->toDateString();
        $full = fn (Order $o) => in_array($o->status, ['Fully Dispatched', 'Completed'], true);
        $count = fn (callable $f) => $orders->filter($f)->count();

        $months = collect(range(5, 0))->map(fn ($i) => now()->startOfMonth()->subMonths($i));
        $monthly = $months->map(function (Carbon $m) use ($orders, $full) {
            $in = $orders->filter(fn (Order $o) => $o->order_date?->format('Y-m') === $m->format('Y-m'));

            return ['month' => $m->format('M Y'), 'orders' => $in->count(), 'dispatched' => $in->filter($full)->count(), 'delayed' => $in->where('status', 'Delayed')->count()];
        })->values();

        $distribution = $orders->groupBy(fn (Order $o) => $full($o) ? 'Fully Dispatched' : $o->status)->map->count()->sortDesc();
        $visibleIds = $orders->pluck('id');
        $user = $request->user();

        return response()->json(['data' => [
            'stats' => [
                'total' => $orders->count(),
                'pending' => $count(fn (Order $o) => in_array($o->status, ['Pending', 'Hold'], true)),
                'released' => $count(fn (Order $o) => $o->status === 'Released'),
                'in_production' => $count(fn (Order $o) => in_array($o->status, ['In Production', 'In Process'], true)),
                'ready_for_dispatch' => $count(fn (Order $o) => $o->status === 'Ready for Dispatch'),
                'partially_dispatched' => $count(fn (Order $o) => $o->status === 'Partially Dispatched'),
                'fully_dispatched' => $count($full),
                'delayed' => $count(fn (Order $o) => $o->status === 'Delayed'),
                'cancelled' => $count(fn (Order $o) => $o->status === 'Cancelled'),
                'todays_dispatch' => $count(fn (Order $o) => in_array($o->status, ['Ready for Dispatch', 'Partially Dispatched'], true)
                    && ($o->dispatch_date?->toDateString() ?? $o->ready_date?->toDateString()) === $today),
                'newly_released' => $count(fn (Order $o) => $o->status === 'Released' && $o->released_at && $o->released_at->gte(now()->subDay())),
                'overdue' => $count(fn (Order $o) => $o->ready_date && $o->ready_date->toDateString() < $today
                    && ! $full($o) && ! in_array($o->status, ['Cancelled', 'Hold'], true)),
            ],
            'monthly' => $monthly,
            'distribution' => $distribution->map(fn ($n, $status) => ['status' => $status, 'count' => $n])->values(),
            'awaiting' => [
                'dispatch_approvals' => $user->can('dispatch.view') ? Dispatch::query()->whereIn('order_id', $visibleIds)->where('status', Dispatch::PENDING)->count() : null,
                'raw_material_requests' => $user->can('raw-material-requests.view') ? RawMaterialRequest::query()->whereIn('order_id', $visibleIds)->where('status', RawMaterialRequest::PENDING)->count() : null,
            ],
            'recent' => $orders->sortByDesc(fn (Order $o) => [$o->order_date?->toDateString(), $o->id])->take(6)->values()->map(fn (Order $o) => OrderController::summary($o)),
        ]]);
    }

    /** One row per order line that still has (or had) quantity to ship. */
    public function pendingShipments(Request $request): JsonResponse|StreamedResponse
    {
        $office = $request->user()->can('orders.update');
        $query = $this->scopeOrders(Order::query())->whereNotIn('status', ['Completed', 'Cancelled'])->with(['items', 'salesCompany:id,name,prefix'])
            ->when($request->filled('sales_company_id'), fn ($q) => $q->where('sales_company_id', $request->integer('sales_company_id')))
            ->when($request->filled('factory_id'), fn ($q) => $q->where('factory_id', $request->integer('factory_id')))
            ->orderBy('order_date')->orderBy('id');

        $rows = $query->get()->flatMap(function (Order $o) {
            $shipped = ShippedQuantities::forOrder($o);

            return $o->items->map(fn (OrderItem $i) => [
                'order_id' => $o->id, 'order_no' => $o->order_no, 'order_date' => $o->order_date?->toDateString(), 'status' => $o->status,
                'company' => $o->salesCompany?->prefix, 'factory_name' => $o->factory_name, 'customer_name' => $o->customer_display_name ?: $o->customer_name,
                'ready_date' => $o->ready_date?->toDateString(), 'product_code' => $i->product_code, 'description' => $i->description, 'unit' => $i->unit,
                'ordered' => round((float) $i->quantity, 3), 'dispatched' => round($shipped[$i->line_key] ?? 0, 3),
                'pending' => round(max(0, (float) $i->quantity - ($shipped[$i->line_key] ?? 0)), 3),
            ]);
        });
        if ($term = mb_strtolower(trim((string) $request->query('search')))) {
            $rows = $rows->filter(fn ($r) => str_contains(mb_strtolower($r['order_no'].' '.$r['product_code'].' '.($office ? $r['customer_name'] : '')), $term));
        }
        $summary = ['lines' => $rows->count(), 'not_started' => $rows->where('dispatched', 0)->count(),
            'partial' => $rows->filter(fn ($r) => $r['dispatched'] > 0 && $r['pending'] > 0)->count(), 'done' => $rows->where('pending', 0)->count()];
        $rows = match ($request->query('status')) {
            'not_started' => $rows->where('dispatched', 0),
            'partial' => $rows->filter(fn ($r) => $r['dispatched'] > 0 && $r['pending'] > 0),
            'done' => $rows->where('pending', 0),
            default => $rows,
        };
        if (! $office) {
            $rows = $rows->map(fn ($r) => array_merge($r, ['customer_name' => null]));
        }

        if ($request->query('export')) {
            abort_unless($request->user()->can('orders.export'), 403);
            $headers = ['Order No', 'Order Date', 'Company', 'Factory', ...($office ? ['Customer'] : []), 'Product Code', 'Description', 'Unit', 'Ordered', 'Dispatched', 'Pending', 'Ready By', 'Status'];

            return Csv::download('pending-shipments', $headers, $rows->map(fn ($r) => [$r['order_no'], $r['order_date'], $r['company'], $r['factory_name'], ...($office ? [$r['customer_name']] : []),
                $r['product_code'], $r['description'], $r['unit'], $r['ordered'], $r['dispatched'], $r['pending'], $r['ready_date'], $r['status']]));
        }

        return response()->json(['data' => $rows->values(), 'summary' => $summary]);
    }

    /** Report cards with record counts for the current filters. */
    public function reports(Request $request): JsonResponse
    {
        $office = $request->user()->can('orders.update');
        $base = $this->filtered($request);

        return response()->json(['data' => collect(self::REPORTS)->filter(fn ($name, $key) => $office || ! in_array($key, self::OFFICE_ONLY, true))
            ->map(fn ($name, $key) => ['key' => $key, 'name' => $name, 'count' => $this->applyReport(clone $base, $key)->count()])->values(),
            'filters' => [
                'years' => $this->scopeOrders(Order::query())->pluck('order_date')->map(fn ($d) => $d?->format('Y'))->filter()->unique()->sortDesc()->values(),
                'customers' => $office ? $this->scopeOrders(Order::query())->distinct()->orderBy('customer_name')->pluck('customer_name') : [],
                'factories' => $this->scopeOrders(Order::query())->whereNotNull('factory_name')->distinct()->orderBy('factory_name')->pluck('factory_name'),
                'statuses' => Order::STATUSES,
            ]]);
    }

    public function export(Request $request, string $report): StreamedResponse|JsonResponse
    {
        abort_unless(isset(self::REPORTS[$report]), 404);
        $office = $request->user()->can('orders.update');
        abort_if(! $office && in_array($report, self::OFFICE_ONLY, true), 403);
        $orders = $this->applyReport($this->filtered($request), $report)->with(['items', 'salesCompany:id,name'])->orderBy('order_date')->orderBy('id')->get();
        $rows = $orders->map(fn (Order $o) => $this->row($o, $office));

        if ($request->query('format') === 'json') {
            return response()->json(['data' => $rows->values(), 'name' => self::REPORTS[$report]]);
        }
        $headers = $rows->isNotEmpty() ? array_keys($rows->first()) : array_keys($this->row(new Order, $office));

        return Csv::download(str_replace(' ', '-', strtolower(self::REPORTS[$report])), $headers, $rows->map(fn ($r) => array_values($r)));
    }

    private function row(Order $o, bool $office): array
    {
        $shipped = $o->exists ? ShippedQuantities::forOrder($o) : [];
        $items = $o->exists ? $o->items : collect();
        $ordered = $items->sum(fn (OrderItem $i) => (float) $i->quantity);
        $dispatched = $items->sum(fn (OrderItem $i) => $shipped[$i->line_key] ?? 0);
        $row = [
            'Company' => $o->salesCompany?->name, 'Order No' => $o->order_no, 'Date' => $o->order_date?->toDateString(), 'Factory' => $o->factory_name,
            'Status' => $o->status === 'Fully Dispatched' ? 'Full Order Dispatched' : $o->status, 'Items' => $items->count(),
            'Product Codes' => $items->pluck('product_code')->implode(', '), 'Ordered Qty' => round($ordered, 3), 'Dispatched Qty' => round($dispatched, 3),
            'Pending Qty' => round(max(0, $ordered - $dispatched), 3), 'Ready By' => $o->ready_date?->toDateString(), 'Last Dispatch' => $o->dispatch_date?->toDateString(),
            'Lots' => count($o->lots ?? []),
        ];
        if ($office) {
            $row += ['Customer' => $o->customer_display_name ?: $o->customer_name, 'Type' => $o->order_type, 'PO No' => $o->po_no, 'PI No' => $o->pi_no, 'Invoice Nos' => implode(', ', array_map(fn ($i) => is_array($i) ? ($i['invoiceNo'] ?? '') : $i, $o->invoice_nos ?? []))];
        }

        return $row;
    }

    private function filtered(Request $request): Builder
    {
        $office = $request->user()->can('orders.update');
        $q = $this->scopeOrders(Order::query());
        if ($request->filled('sales_company_id')) {
            $q->where('sales_company_id', $request->integer('sales_company_id'));
        }
        if ($request->filled('date_from')) {
            $q->whereDate('order_date', '>=', $request->query('date_from'));
        }
        if ($request->filled('date_to')) {
            $q->whereDate('order_date', '<=', $request->query('date_to'));
        }
        if ($request->filled('year')) {
            $q->whereYear('order_date', $request->integer('year'));
        }
        if ($request->filled('month')) {
            $q->whereMonth('order_date', $request->integer('month'));
        }
        if ($office && $request->filled('customer')) {
            $q->where('customer_name', $request->query('customer'));
        }
        if ($request->filled('product')) {
            $like = Search::like($request->query('product'));
            $q->whereHas('items', fn ($i) => $i->whereRaw('LOWER(product_code) LIKE ?', [$like]));
        }
        if ($office && in_array($request->query('type'), Order::TYPES, true)) {
            $q->where('order_type', $request->query('type'));
        }
        if ($request->filled('status')) {
            $request->query('status') === 'Fully Dispatched' ? $q->whereIn('status', ['Fully Dispatched', 'Completed']) : $q->where('status', $request->query('status'));
        }
        if ($request->filled('factory')) {
            $q->where('factory_name', $request->query('factory'));
        }

        return $q;
    }

    private function applyReport(Builder $q, string $report): Builder
    {
        return match ($report) {
            'pending' => $q->whereIn('status', ['Pending', 'Released']),
            'fully-dispatched' => $q->whereIn('status', ['Fully Dispatched', 'Completed']),
            'delayed' => $q->where('status', 'Delayed'),
            'domestic' => $q->where('order_type', 'Domestic'),
            'export' => $q->where('order_type', 'Export'),
            'dispatch' => $q->whereNotNull('dispatch_date'),
            'lot-wise' => $q->whereNotNull('lots')->whereRaw("CAST(lots AS TEXT) NOT IN ('[]', 'null')"),
            default => $q,
        };
    }
}
