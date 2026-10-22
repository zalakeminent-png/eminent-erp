<?php

namespace App\Http\Controllers\Api\V1\Orders;

use App\Http\Controllers\Api\V1\Stock\SkuController;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Factory;
use App\Models\Orders\Dispatch;
use App\Models\Orders\Order;
use App\Models\Orders\OrderComment;
use App\Models\Orders\OrderDocument;
use App\Models\Orders\OrderItem;
use App\Models\Orders\RawMaterialRequest;
use App\Models\Sales\SalesCompany;
use App\Models\Stock\Sku;
use App\Services\ActivityLogger;
use App\Services\Orders\OrderNotifier;
use App\Services\Orders\OrderNumber;
use App\Services\Orders\OrderWriter;
use App\Support\Csv;
use App\Support\Search;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Order Sheet: list and full details of orders (incl. history imported from OrderFlow). */
class OrderController extends Controller
{
    use Concerns\OrderAccess;

    private const SORTABLE = ['order_no', 'order_date', 'ready_date', 'customer_name', 'status', 'created_at'];

    /** Statuses the office sets by hand. */
    public const OFFICE_STATUSES = ['Released', 'Hold', 'Cancelled'];

    /** Set only by approved dispatches. */
    public const DISPATCH_STATUSES = ['Partially Dispatched', 'Fully Dispatched'];

    public function __construct(private readonly ActivityLogger $activity, private readonly OrderWriter $writer) {}

    /** Choices for the order form. */
    public function formOptions(): JsonResponse
    {
        return response()->json(['data' => [
            'sales_companies' => SalesCompany::query()->forCurrentCompany()->active()->orderBy('name')->get(['id', 'name', 'prefix']),
            'factories' => Factory::query()->where('company_id', Company::current()?->id)->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'released_by' => Order::query()->forCurrentCompany()->whereNotNull('released_by')->distinct()->orderBy('released_by')->pluck('released_by'),
            'units' => Sku::UNITS,
            'materials' => Sku::MATERIALS,
        ]]);
    }

    /** Preview of the number the next order will get (assigned for real on save). */
    public function nextNumber(Request $request): JsonResponse
    {
        $data = $request->validate([
            'sales_company_id' => ['required', 'integer', Rule::exists('sales_companies', 'id')->where('company_id', Company::current()?->id)],
            'order_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return response()->json(['data' => ['order_no' => OrderNumber::next(SalesCompany::findOrFail($data['sales_company_id']), $data['order_date'] ?? now()->toDateString())]]);
    }

    public function store(Request $request): JsonResponse
    {
        $order = $this->writer->create($request);
        $this->activity->log('order.created', $order, ['order_no' => $order->order_no, 'items' => $order->items()->count()], "Released order {$order->order_no}");
        OrderNotifier::send($order, $request->user(), 'new_order', 'released new order :order', 'items', 'high');

        return response()->json(['data' => ['id' => $order->id, 'order_no' => $order->order_no], 'message' => "Order {$order->order_no} created."], 201);
    }

    public function update(Request $request, Order $order): JsonResponse
    {
        $this->ensureCompany($order);
        $order = $this->writer->update($request, $order);
        $this->activity->log('order.updated', $order, ['order_no' => $order->order_no], "Updated order {$order->order_no}");
        OrderNotifier::send($order, $request->user(), 'order_update', 'updated the order details', 'items');

        return response()->json(['data' => ['id' => $order->id, 'order_no' => $order->order_no], 'message' => 'Order saved.']);
    }

    /**
     * Status changes. Office (orders.update): Released, Hold, Cancelled.
     * Factory (orders.production): accept (Released → In Production) and Ready for Dispatch.
     * Partially / Fully Dispatched follow approved dispatches only.
     */
    public function updateStatus(Request $request, Order $order): JsonResponse
    {
        $this->ensureCompany($order);
        $status = $request->validate(['status' => ['required', Rule::in(Order::STATUSES)]])['status'];
        $user = $request->user();

        if (in_array($status, self::DISPATCH_STATUSES, true)) {
            throw ValidationException::withMessages(['status' => 'Partially and Full Order Dispatched are set automatically when a dispatch is approved. Submit the dispatch instead.']);
        }
        $from = DB::transaction(function () use ($order, $status, $user) {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $from = $order->status;
            if ($from === $status) {
                return $from;
            }
            if (in_array($status, self::OFFICE_STATUSES, true)) {
                abort_unless($user->can('orders.update'), 403, 'Only the office can set this status.');
            } elseif ($status === 'In Production') {
                abort_unless($user->can('orders.production'), 403, 'Only the factory can accept an order.');
                abort_unless(in_array($from, ['Released', 'Ready for Dispatch', 'Delayed', 'Pending', 'In Process'], true), 409, "An order that is {$from} cannot be moved to In Production.");
            } elseif ($status === 'Ready for Dispatch') {
                abort_unless($user->can('orders.production'), 403, 'Only the factory can mark an order ready for dispatch.');
                abort_if(in_array($from, ['Released', 'Hold', 'Cancelled', 'Fully Dispatched', 'Completed'], true), 409,
                    $from === 'Released' ? 'Accept the order before marking it ready for dispatch.' : "An order that is {$from} cannot be marked ready for dispatch.");
            } else {
                abort_unless($user->can('orders.update'), 403);
            }
            $order->status = $status;
            $order->save();

            return $from;
        });
        if ($from !== $status) {
            $verb = $from === 'Released' && $status === 'In Production' ? 'Accepted order' : 'Changed status of order';
            $this->activity->log('order.status-changed', $order, ['from' => $from, 'to' => $status], "{$verb} {$order->order_no}: {$from} → {$status}");
            OrderNotifier::send($order, $user, 'status_change', $from === 'Released' && $status === 'In Production' ? 'accepted the order (status: In Production)' : "changed status to {$status}", 'items', 'high');
        }

        return response()->json(['data' => ['status' => $status], 'message' => $from === 'Released' && $status === 'In Production'
            ? 'Order accepted. Status: In Production.' : "Status changed to {$status}."]);
    }

    /** Office comments go to the factory and factory comments to the office. */
    public function storeComment(Request $request, Order $order): JsonResponse
    {
        $this->ensureCompany($order);
        $user = $request->user();
        abort_unless($user->can('orders.update') || $user->can('orders.production'), 403);
        $message = trim($request->validate(['message' => ['required', 'string', 'max:2000']])['message']);
        abort_if($message === '', 422, 'Write a comment first.');
        $office = $user->can('orders.update');
        $comment = $order->comments()->create([
            'user_id' => $user->id, 'user_name' => $user->full_name, 'user_role' => $office ? 'office' : 'factory',
            'thread' => $office ? 'admin_to_factory' : 'factory_to_admin', 'message' => $message,
        ]);

        OrderNotifier::send($order, $user, 'comment', 'commented: "'.mb_strimwidth($message, 0, 60, '…').'"', 'comments');

        return response()->json(['data' => $comment->only(['id', 'user_name', 'user_role', 'thread', 'message']) + ['created_at' => $comment->created_at?->toIso8601String()],
            'message' => 'Comment added.'], 201);
    }

    /** Only orders without dispatches can be deleted; otherwise cancel them. */
    public function destroy(Order $order): JsonResponse
    {
        $this->ensureCompany($order);
        if ($order->dispatches()->where('status', '!=', 'Withdrawn')->exists() || $order->rawMaterialRequests()->exists()) {
            return response()->json(['message' => "Order {$order->order_no} has dispatches or raw material requests and cannot be deleted. Cancel it instead."], 409);
        }
        $no = $order->order_no;
        $paths = $order->documents()->pluck('path')->all();
        $order->delete();
        Storage::disk(OrderDocument::DISK)->delete($paths);
        $this->activity->log('order.deleted', null, ['order_no' => $no], "Deleted order {$no}");

        return response()->json(['message' => "Order {$no} deleted."]);
    }

    private function ensureCompany(Order $order): void
    {
        $this->ensureOrder($order);
    }

    public function index(Request $request): JsonResponse|StreamedResponse
    {
        $query = $this->scopeOrders(Order::query())->with('salesCompany:id,name,prefix')->withCount('items');
        if ($term = trim((string) $request->query('search'))) {
            $like = Search::like($term);
            $query->where(fn ($q) => $q->whereRaw('LOWER(order_no) LIKE ?', [$like])->orWhereRaw('LOWER(customer_name) LIKE ?', [$like])
                ->orWhereRaw('LOWER(project_site_name) LIKE ?', [$like])->orWhereRaw('LOWER(po_no) LIKE ?', [$like])->orWhereRaw('LOWER(pi_no) LIKE ?', [$like]));
        }
        foreach (['status', 'order_type', 'sales_company_id'] as $f) {
            if ($request->filled($f)) {
                $query->where($f, $request->query($f));
            }
        }
        $sort = in_array($request->query('sort'), self::SORTABLE, true) ? $request->query('sort') : 'order_date';
        $query->orderBy($sort, $request->query('direction') === 'asc' ? 'asc' : 'desc')->orderByDesc('id');

        if ($request->query('export')) {
            abort_unless($request->user()->can('orders.export'), 403);

            return Csv::download('orders', ['Order No', 'Order Date', 'Company', 'Type', 'Status', 'Customer', 'Project / Site', 'PO No', 'PI No', 'Factory', 'Ready Date', 'Released By'],
                $query->cursor()->map(fn (Order $o) => [$o->order_no, $o->order_date?->toDateString(), $o->salesCompany?->name, $o->order_type, $o->status,
                    $o->customer_display_name ?: $o->customer_name, $o->project_site_name, $o->po_no, $o->pi_no, $o->factory_name, $o->ready_date?->toDateString(), $o->released_by]));
        }

        $page = $query->paginate(min(100, $request->integer('per_page', 25) ?: 25))->withQueryString();

        return response()->json([
            'data' => collect($page->items())->map(fn (Order $o) => self::summary($o)),
            'meta' => SkuController::meta($page),
            'filters' => ['statuses' => Order::STATUSES, 'types' => Order::TYPES],
        ]);
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        $this->ensureCompany($order);
        $order->load(['salesCompany:id,name,prefix,gstin,address,email,phone,logo_path', 'customer', 'items.sku:id,sku,product_name,image_path',
            'comments', 'documents', 'dispatches.items', 'dispatches.events', 'rawMaterialRequests.purchase', 'rawMaterialRequests.events']);
        $user = $request->user();
        $order->dispatches->each->setRelation('order', $order);
        $order->rawMaterialRequests->each->setRelation('order', $order);

        return response()->json(['data' => self::summary($order) + [
            'released_at' => $order->released_at?->toIso8601String(),
            'factory_name' => $order->factory_name,
            'customer' => $order->customer ? $order->customer->only(['id', 'name', 'type', 'gstin', 'pan', 'state', 'state_code', 'city', 'country', 'address',
                'contact_person', 'phone', 'email', 'vat_no']) : null,
            // Earlier export orders of the same selling company, to prefill export packing details.
            'export_history' => $order->order_type === 'Export' ? Order::query()->forCurrentCompany()->where('sales_company_id', $order->sales_company_id)
                ->where('order_type', 'Export')->whereKeyNot($order->id)->whereNotNull('export_details')->latest('updated_at')->limit(20)
                ->get(['id', 'order_date', 'updated_at', 'export_details'])
                ->map(fn (Order $o) => ['id' => $o->id, 'order_date' => $o->order_date?->toDateString(), 'updated_at' => $o->updated_at?->toIso8601String(), 'export_details' => $o->export_details]) : [],
            'customer_id' => $order->customer_id, 'factory_id' => $order->factory_id,
            'can' => [
                'update' => $user->can('orders.update'), 'production' => $user->can('orders.production'), 'delete' => $user->can('orders.delete'),
                'comment' => $user->can('orders.update') || $user->can('orders.production'),
                'packing' => $user->can('orders.production'),
                'dispatch_create' => $user->can('dispatch.create'), 'dispatch_approve' => $user->can('dispatch.approve'),
                'rmr_create' => $user->can('raw-material-requests.create'), 'rmr_order' => $user->can('raw-material-requests.update'),
                'rmr_cancel' => $user->can('raw-material-requests.cancel'),
            ],
            'sales_company' => $order->salesCompany ? $order->salesCompany->only(['id', 'name', 'prefix', 'gstin', 'address', 'email', 'phone']) + ['logo_url' => $order->salesCompany->logoUrl()] : null,
            'bill_to' => $order->bill_to, 'ship_to' => $order->ship_to, 'po_date' => $order->po_date?->toDateString(), 'pi_date' => $order->pi_date?->toDateString(),
            'quotation_no' => $order->quotation_no, 'quotation_date' => $order->quotation_date?->toDateString(), 'invoice_nos' => $order->invoice_nos ?? [],
            'comments_from_factory' => $order->comments_from_factory, 'dispatch_date' => $order->dispatch_date?->toDateString(), 'lr_no' => $order->lr_no, 'pod' => $order->pod,
            'items' => $order->items->map(fn (OrderItem $i) => [
                'id' => $i->id, 'line_key' => $i->line_key, 'sku_id' => $i->sku_id, 'product_code' => $i->product_code, 'description' => $i->description, 'material' => $i->material,
                'quantity' => $i->quantity, 'unit' => $i->unit, 'special_remarks' => $i->special_remarks, 'primer_required' => $i->primer_required, 'primer_qty' => $i->primer_qty,
                'sku' => $i->sku ? ['id' => $i->sku->id, 'sku' => $i->sku->sku, 'product_name' => $i->sku->product_name, 'image_url' => $i->sku->imageUrl()] : null,
            ]),
            'lots' => $order->lots ?? [], 'packing_list' => $order->packing_list, 'export_details' => $order->export_details, 'dispatch_summary' => $order->dispatch_summary,
            'comments' => $order->comments->map(fn (OrderComment $c) => $c->only(['id', 'user_name', 'user_role', 'thread', 'message']) + ['created_at' => $c->created_at?->toIso8601String()]),
            'documents' => $user->can('orders.update') ? $order->documents->map(fn (OrderDocument $d) => OrderDocumentController::rowFor($d)) : null,
            'dispatches' => $user->can('dispatch.view') ? $order->dispatches->map(fn (Dispatch $d) => DispatchController::rowFor($d, true)) : null,
            'raw_material_requests' => $user->can('raw-material-requests.view') ? $order->rawMaterialRequests->map(fn (RawMaterialRequest $r) => RawMaterialRequestController::rowFor($r, true)) : null,
            'updated_at' => $order->updated_at?->toIso8601String(),
        ]]);
    }

    /** @return array<string, mixed> */
    public static function summary(Order $o): array
    {
        return [
            'id' => $o->id, 'order_no' => $o->order_no, 'order_date' => $o->order_date?->toDateString(), 'order_type' => $o->order_type, 'status' => $o->status,
            'customer_name' => $o->customer_display_name ?: $o->customer_name, 'project_site_name' => $o->project_site_name, 'po_no' => $o->po_no, 'pi_no' => $o->pi_no,
            'factory_name' => $o->factory_name, 'ready_date' => $o->ready_date?->toDateString(), 'released_by' => $o->released_by,
            'sales_company' => $o->salesCompany ? ['id' => $o->salesCompany->id, 'name' => $o->salesCompany->name, 'prefix' => $o->salesCompany->prefix] : null,
            'items_count' => $o->items_count ?? null, 'is_imported' => $o->legacy_uuid !== null,
        ];
    }
}
