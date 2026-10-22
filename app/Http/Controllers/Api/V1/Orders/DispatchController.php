<?php

namespace App\Http\Controllers\Api\V1\Orders;

use App\Http\Controllers\Api\V1\Stock\SkuController;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Orders\Dispatch;
use App\Models\Orders\DispatchEvent;
use App\Models\Orders\DispatchItem;
use App\Support\Search;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Dispatches across all orders. */
class DispatchController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Dispatch::query()->whereHas('order', fn ($q) => $q->where('company_id', Company::current()?->id))
            ->with(['order:id,order_no,customer_name,customer_display_name', 'items'])->orderByDesc('dispatch_no');
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        if ($term = trim((string) $request->query('search'))) {
            $like = Search::like($term);
            $query->where(fn ($q) => $q->whereHas('order', fn ($o) => $o->whereRaw('LOWER(order_no) LIKE ?', [$like])->orWhereRaw('LOWER(customer_name) LIKE ?', [$like]))
                ->orWhereRaw('LOWER(lr_number) LIKE ?', [$like])->orWhereRaw('LOWER(document_number) LIKE ?', [$like]));
        }
        $page = $query->paginate(min(100, $request->integer('per_page', 25) ?: 25))->withQueryString();

        return response()->json(['data' => collect($page->items())->map(fn (Dispatch $d) => self::rowFor($d)), 'meta' => SkuController::meta($page), 'filters' => ['statuses' => Dispatch::STATUSES]]);
    }

    /** @return array<string, mixed> */
    public static function rowFor(Dispatch $d, bool $withEvents = false): array
    {
        $date = fn ($v) => $v?->toDateString();
        $row = [
            'id' => $d->id, 'dispatch_no' => $d->dispatch_no, 'kind' => $d->kind, 'status' => $d->status, 'is_legacy' => $d->is_legacy,
            'order' => $d->relationLoaded('order') && $d->order ? ['id' => $d->order->id, 'order_no' => $d->order->order_no, 'customer_name' => $d->order->customer_display_name ?: $d->order->customer_name] : null,
            'transporter_name' => $d->transporter_name, 'transporter_contact' => $d->transporter_contact, 'proposed_dispatch_date' => $date($d->proposed_dispatch_date),
            'approved_dispatch_date' => $date($d->approved_dispatch_date), 'remarks' => $d->remarks,
            'submitted_by_name' => $d->submitted_by_name, 'submitted_at' => $d->submitted_at?->toIso8601String(),
            'approved_by_name' => $d->approved_by_name, 'approved_at' => $d->approved_at?->toIso8601String(),
            'rejected_by_name' => $d->rejected_by_name, 'rejection_reason' => $d->rejection_reason,
            'document_type' => $d->document_type, 'document_number' => $d->document_number, 'document_date' => $date($d->document_date),
            'other_document_description' => $d->other_document_description, 'eway_bill_no' => $d->eway_bill_no, 'lr_number' => $d->lr_number, 'lr_date' => $date($d->lr_date),
            'delivered_date' => $date($d->delivered_date),
            'items' => $d->items->map(fn (DispatchItem $i) => $i->only(['id', 'line_key', 'lot_key', 'lot_number', 'product_code', 'description', 'unit', 'quantity'])),
        ];
        if ($withEvents) {
            $row['events'] = $d->events->map(fn (DispatchEvent $e) => $e->only(['id', 'action', 'description', 'actor_name', 'actor_role']) + ['created_at' => $e->created_at?->toIso8601String()]);
        }

        return $row;
    }
}
