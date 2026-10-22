<?php

namespace App\Http\Controllers\Api\V1\Orders;

use App\Http\Controllers\Api\V1\Stock\SkuController;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Orders\Dispatch;
use App\Models\Orders\Order;
use App\Models\Orders\OrderComment;
use App\Models\Orders\OrderDocument;
use App\Models\Orders\OrderItem;
use App\Models\Orders\RawMaterialRequest;
use App\Support\Csv;
use App\Support\Search;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Order Sheet: list and full details of orders (incl. history imported from OrderFlow). */
class OrderController extends Controller
{
    private const SORTABLE = ['order_no', 'order_date', 'ready_date', 'customer_name', 'status', 'created_at'];

    public function index(Request $request): JsonResponse|StreamedResponse
    {
        $query = Order::query()->forCurrentCompany()->with('salesCompany:id,name,prefix')->withCount('items');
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
        abort_unless($order->company_id === Company::current()?->id, 404);
        $order->load(['salesCompany:id,name,prefix,gstin,address,email,phone,logo_path', 'customer:id,name,type,gstin,state,country', 'items.sku:id,sku,product_name,image_path',
            'comments', 'documents', 'dispatches.items', 'dispatches.events', 'rawMaterialRequests.purchase', 'rawMaterialRequests.events']);
        $user = $request->user();

        return response()->json(['data' => self::summary($order) + [
            'released_at' => $order->released_at?->toIso8601String(),
            'factory_name' => $order->factory_name,
            'customer' => $order->customer ? $order->customer->only(['id', 'name', 'type', 'gstin', 'state', 'country']) : null,
            'sales_company' => $order->salesCompany ? $order->salesCompany->only(['id', 'name', 'prefix', 'gstin', 'address', 'email', 'phone']) + ['logo_url' => $order->salesCompany->logoUrl()] : null,
            'bill_to' => $order->bill_to, 'ship_to' => $order->ship_to, 'po_date' => $order->po_date?->toDateString(), 'pi_date' => $order->pi_date?->toDateString(),
            'quotation_no' => $order->quotation_no, 'quotation_date' => $order->quotation_date?->toDateString(), 'invoice_nos' => $order->invoice_nos ?? [],
            'comments_from_factory' => $order->comments_from_factory, 'dispatch_date' => $order->dispatch_date?->toDateString(), 'lr_no' => $order->lr_no, 'pod' => $order->pod,
            'items' => $order->items->map(fn (OrderItem $i) => [
                'id' => $i->id, 'line_key' => $i->line_key, 'product_code' => $i->product_code, 'description' => $i->description, 'material' => $i->material,
                'quantity' => $i->quantity, 'unit' => $i->unit, 'special_remarks' => $i->special_remarks, 'primer_required' => $i->primer_required, 'primer_qty' => $i->primer_qty,
                'sku' => $i->sku ? ['id' => $i->sku->id, 'sku' => $i->sku->sku, 'product_name' => $i->sku->product_name, 'image_url' => $i->sku->imageUrl()] : null,
            ]),
            'lots' => $order->lots ?? [], 'packing_list' => $order->packing_list, 'export_details' => $order->export_details, 'dispatch_summary' => $order->dispatch_summary,
            'comments' => $order->comments->map(fn (OrderComment $c) => $c->only(['id', 'user_name', 'user_role', 'thread', 'message']) + ['created_at' => $c->created_at?->toIso8601String()]),
            'documents' => $order->documents->map(fn (OrderDocument $d) => $d->only(['id', 'name', 'original_name', 'mime_type', 'size', 'uploaded_by_name']) + ['uploaded_at' => $d->created_at?->toIso8601String()]),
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
