<?php

namespace App\Http\Controllers\Api\V1\Orders;

use App\Http\Controllers\Api\V1\Stock\SkuController;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Orders\RawMaterialRequest;
use App\Models\Orders\RawMaterialRequestEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Raw material requests raised by factories against orders. */
class RawMaterialRequestController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = RawMaterialRequest::query()->whereHas('order', fn ($q) => $q->where('company_id', Company::current()?->id))
            ->with(['order:id,order_no,customer_name,customer_display_name', 'purchase'])->orderByDesc('request_no');
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }
        $page = $query->paginate(min(100, $request->integer('per_page', 25) ?: 25))->withQueryString();

        return response()->json(['data' => collect($page->items())->map(fn (RawMaterialRequest $r) => self::rowFor($r)), 'meta' => SkuController::meta($page),
            'filters' => ['statuses' => RawMaterialRequest::STATUSES]]);
    }

    /** @return array<string, mixed> */
    public static function rowFor(RawMaterialRequest $r, bool $withEvents = false): array
    {
        $p = $r->purchase;
        $row = [
            'id' => $r->id, 'number' => $r->number(), 'requested_by' => $r->requested_by, 'status' => $r->status, 'entries' => $r->entries ?? [], 'remarks' => $r->remarks,
            'requested_by_name' => $r->requested_by_name, 'created_at' => $r->created_at?->toIso8601String(),
            'cancelled_by_name' => $r->cancelled_by_name, 'cancellation_reason' => $r->cancellation_reason,
            'order' => $r->relationLoaded('order') && $r->order ? ['id' => $r->order->id, 'order_no' => $r->order->order_no, 'customer_name' => $r->order->customer_display_name ?: $r->order->customer_name] : null,
            'purchase' => $p ? [
                'no_details_required' => $p->no_details_required, 'expected_arrival_date' => $p->expected_arrival_date?->toDateString(),
                'vendor_name' => $p->vendor_name, 'vendor_contact' => $p->vendor_contact, 'transporter_name' => $p->transporter_name,
                'transporter_contact' => $p->transporter_contact, 'freight_payment_type' => $p->freight_payment_type, 'ordered_by_name' => $p->ordered_by_name,
            ] : null,
        ];
        if ($withEvents) {
            $row['events'] = $r->events->map(fn (RawMaterialRequestEvent $e) => $e->only(['id', 'action', 'description', 'actor_name', 'actor_role']) + ['created_at' => $e->created_at?->toIso8601String()]);
        }

        return $row;
    }
}
