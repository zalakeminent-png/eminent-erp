<?php

namespace App\Http\Controllers\Api\V1\Orders;

use App\Http\Controllers\Controller;
use App\Models\Orders\Order;
use App\Models\Orders\RawMaterialOrder;
use App\Models\Orders\RawMaterialRequest;
use App\Models\Stock\Vendor;
use App\Models\User;
use App\Services\Orders\OrderNotifier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Raw material requests (ported from OrderFlow).
 *
 * Pending → Ordered (office records the purchase) or Pending → Cancelled.
 * Only the requester may change or cancel a request, and only while it is
 * Pending; raw-material-requests.cancel lets the office cancel any pending one.
 */
class RawMaterialWorkflowController extends Controller
{
    use Concerns\OrderAccess;

    private const PHONE = 'regex:/^[0-9+()\-\s\/,.]*$/';

    private const ORDERING_LABELS = [
        'no_details_required' => 'No Details Required', 'expected_arrival_date' => 'Expected arrival', 'vendor_name' => 'Vendor',
        'vendor_contact' => 'Vendor contact', 'transporter_name' => 'Transporter', 'transporter_contact' => 'Transporter contact', 'freight_payment_type' => 'Freight',
    ];

    /** Units and name suggestions for the forms. */
    public function formOptions(Request $request): JsonResponse
    {
        $office = $request->user()->can('raw-material-requests.update');

        return response()->json(['data' => [
            'units' => RawMaterialRequest::UNITS,
            'materials' => RawMaterialRequest::query()->latest('id')->limit(200)->pluck('entries')->flatten(1)->pluck('material')->filter()->unique()->values()->take(50),
            'vendors' => $office ? Vendor::query()->forCurrentCompany()->active()->orderBy('name')->pluck('name')
                ->merge(RawMaterialOrder::query()->whereNotNull('vendor_name')->pluck('vendor_name'))->unique()->values() : [],
            'transporters' => $office ? RawMaterialOrder::query()->whereNotNull('transporter_name')->distinct()->pluck('transporter_name') : [],
            'freight_types' => RawMaterialRequest::FREIGHT_TYPES,
        ]]);
    }

    public function store(Request $request, Order $order): JsonResponse
    {
        $this->ensureCompany($order);
        $user = $request->user();
        $data = $request->validate($this->contentRules(), $this->messages());
        abort_if($order->status === 'Cancelled', 409, 'Raw material cannot be requested for a cancelled order.');
        $entries = $this->normalizeEntries($data['entries']);

        for ($attempt = 1; ; $attempt++) {
            try {
                $rmr = DB::transaction(function () use ($order, $user, $entries, $data) {
                    $rmr = new RawMaterialRequest([
                        'request_no' => (int) RawMaterialRequest::query()->max('request_no') + 1, 'requested_by' => $user->id, 'requested_by_name' => $user->full_name,
                        'entries' => $entries, 'remarks' => $this->clean($data['remarks'] ?? null), 'status' => RawMaterialRequest::PENDING,
                    ]);
                    $rmr->order_id = $order->id;
                    $rmr->save();
                    $rmr->log($user, 'created', 'Request created: '.RawMaterialRequest::describeEntries($entries).'.');

                    return $rmr;
                });

                break;
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 3) {
                    throw $e;
                }
            }
        }

        OrderNotifier::send($order, $user, 'raw_material', "raised raw material request {$rmr->number()}: ".RawMaterialRequest::describeEntries($entries), 'materials', 'high');

        return $this->respond($rmr, "Raw material request {$rmr->number()} raised.", 201);
    }

    public function update(Request $request, RawMaterialRequest $rawMaterialRequest): JsonResponse
    {
        $this->ensureCompany($rawMaterialRequest->order);
        $user = $request->user();
        $data = $request->validate($this->contentRules(), $this->messages());
        $rmr = DB::transaction(function () use ($rawMaterialRequest, $user, $data) {
            $rmr = $this->lockForRequester($rawMaterialRequest->id, $user, false);
            $entries = $this->normalizeEntries($data['entries'], $rmr->entries ?: []);
            $remarks = $this->clean($data['remarks'] ?? null);
            if ($this->strip($entries) === $this->strip($rmr->entries ?: []) && $remarks === $rmr->remarks) {
                return $rmr;
            }
            $before = ['entries' => $rmr->entries, 'remarks' => $rmr->remarks];
            $rmr->update(['entries' => $entries, 'remarks' => $remarks]);
            $rmr->log($user, 'modified', 'Request changed: '.RawMaterialRequest::describeEntries($entries).'.', ['before' => $before]);

            return $rmr;
        });

        if ($rmr->wasChanged()) {
            $this->notify($rmr, $user, "changed raw material request {$rmr->number()}");
        }

        return $this->respond($rmr, 'Request saved.');
    }

    public function cancel(Request $request, RawMaterialRequest $rawMaterialRequest): JsonResponse
    {
        $this->ensureCompany($rawMaterialRequest->order);
        $user = $request->user();
        $reason = $this->clean($request->validate(['reason' => ['nullable', 'string', 'max:1000']])['reason'] ?? null);
        $rmr = DB::transaction(function () use ($rawMaterialRequest, $user, $reason) {
            $rmr = $this->lockForRequester($rawMaterialRequest->id, $user, true);
            $rmr->update(['status' => RawMaterialRequest::CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => $user->id, 'cancelled_by_name' => $user->full_name, 'cancellation_reason' => $reason]);
            $rmr->log($user, 'cancelled', 'Request cancelled'.($reason ? ": {$reason}" : '.'));

            return $rmr;
        });

        $this->notify($rmr, $user, "cancelled raw material request {$rmr->number()}".($reason ? ": {$reason}" : ''), 'high');

        return $this->respond($rmr, 'Request cancelled.');
    }

    /** Office records or edits the purchase details and marks the request Ordered. */
    public function saveOrdering(Request $request, RawMaterialRequest $rawMaterialRequest): JsonResponse
    {
        $this->ensureCompany($rawMaterialRequest->order);
        $user = $request->user();
        $data = $request->validate([
            'no_details_required' => ['required', 'boolean'],
            'expected_arrival_date' => ['required', 'date_format:Y-m-d'],
            'vendor_name' => ['nullable', 'string', 'max:255'],
            'vendor_contact' => ['nullable', 'string', 'max:50', self::PHONE],
            'transporter_name' => ['nullable', 'string', 'max:255'],
            'transporter_contact' => ['nullable', 'string', 'max:50', self::PHONE],
            'freight_payment_type' => ['nullable', Rule::in(array_keys(RawMaterialRequest::FREIGHT_TYPES))],
        ], [
            'expected_arrival_date.required' => 'Expected Date of Arrival is required.',
            'vendor_contact.regex' => 'Contact number may contain only digits, spaces and + - ( ) / , characters.',
            'transporter_contact.regex' => 'Contact number may contain only digits, spaces and + - ( ) / , characters.',
        ]);

        [$rmr, $message] = DB::transaction(function () use ($rawMaterialRequest, $user, $data) {
            $rmr = RawMaterialRequest::query()->whereKey($rawMaterialRequest->id)->lockForUpdate()->firstOrFail();
            abort_if($rmr->status === RawMaterialRequest::CANCELLED, 409, 'This request was cancelled and cannot be ordered.');
            $noDetails = (bool) $data['no_details_required'];
            // "No Details Required" deliberately clears vendor, transport and freight.
            $values = [
                'no_details_required' => $noDetails, 'expected_arrival_date' => $data['expected_arrival_date'],
                'vendor_name' => $noDetails ? null : $this->clean($data['vendor_name'] ?? null), 'vendor_contact' => $noDetails ? null : $this->clean($data['vendor_contact'] ?? null),
                'transporter_name' => $noDetails ? null : $this->clean($data['transporter_name'] ?? null), 'transporter_contact' => $noDetails ? null : $this->clean($data['transporter_contact'] ?? null),
                'freight_payment_type' => $noDetails ? null : ($data['freight_payment_type'] ?? null),
            ];
            $existing = $rmr->purchase;
            $before = $existing ? $this->comparable($existing->only(array_keys($values))) : null;
            $after = $this->comparable($values);
            if ($before !== null && $before === $after) {
                return [$rmr, 'Nothing changed.'];
            }
            $actor = ['updated_by' => $user->id, 'updated_by_name' => $user->full_name];
            if ($existing) {
                $existing->update($values + $actor);
                $rmr->log($user, 'order_updated', 'Updated ordering details: '.$this->describeChanges($before, $after).'.', ['before' => $before, 'after' => $after]);
            } else {
                $rmr->purchase()->create($values + $actor + ['ordered_by' => $user->id, 'ordered_by_name' => $user->full_name, 'ordered_at' => now()]);
                $rmr->log($user, 'ordered', 'Marked as ordered'.($noDetails ? ' – No Details Required' : ($values['vendor_name'] ? " from {$values['vendor_name']}" : ''))
                    .'. Expected arrival: '.$this->date($values['expected_arrival_date']).'.', ['after' => $after]);
            }
            $rmr->update(['status' => RawMaterialRequest::ORDERED]);

            return [$rmr, $existing ? 'Ordering details updated.' : "{$rmr->number()} marked as ordered."];
        });

        if ($message !== 'Nothing changed.') {
            $arrival = $this->date($rmr->purchase()->value('expected_arrival_date'));
            $this->notify($rmr, $user, str_contains($message, 'marked as ordered') ? "marked raw material request {$rmr->number()} as ordered (expected arrival {$arrival})" : "updated ordering details of {$rmr->number()} (expected arrival {$arrival})", str_contains($message, 'marked') ? 'high' : 'medium');
        }

        return $this->respond($rmr, $message);
    }

    private function contentRules(): array
    {
        return [
            'entries' => ['required', 'array', 'min:1', 'max:50'],
            'entries.*.id' => ['nullable', 'string', 'max:64'],
            'entries.*.material' => ['required', 'string', 'max:255'],
            'entries.*.specification' => ['nullable', 'string', 'max:500'],
            'entries.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'entries.*.unit' => ['required', 'string', 'max:30'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ];
    }

    private function messages(): array
    {
        return ['entries.required' => 'Add at least one material.', 'entries.*.material.required' => 'Material is required.',
            'entries.*.quantity.gt' => 'Quantity must be more than zero.', 'entries.*.unit.required' => 'Unit is required.'];
    }

    private function lockForRequester(int $id, User $user, bool $cancelling): RawMaterialRequest
    {
        $rmr = RawMaterialRequest::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        $isRequester = $rmr->requested_by === $user->id;
        abort_unless($isRequester || ($cancelling && $user->can('raw-material-requests.cancel')), 403, 'Only the user who raised this request can change or cancel it.');
        abort_if($rmr->status === RawMaterialRequest::CANCELLED, 409, 'This request has been cancelled and is read-only. Raise a new request if the material is still needed.');
        abort_if($rmr->status === RawMaterialRequest::ORDERED, 409, 'Material has already been ordered for this request, so it can no longer be changed or cancelled. Please contact the office.');

        return $rmr;
    }

    /** Trimmed entries with stable ids: an id is kept only when it already belongs to this request. */
    private function normalizeEntries(array $entries, array $current = []): array
    {
        $known = array_column($current, 'id');

        return array_map(fn ($e) => [
            'id' => isset($e['id']) && in_array($e['id'], $known, true) ? $e['id'] : (string) Str::uuid(),
            'material' => trim($e['material']), 'specification' => $this->clean($e['specification'] ?? null),
            'quantity' => (float) $e['quantity'], 'unit' => trim($e['unit']),
        ], array_values($entries));
    }

    private function strip(array $entries): array
    {
        return array_map(fn ($e) => [$e['material'], $e['specification'] ?? null, (float) $e['quantity'], $e['unit']], $entries);
    }

    private function comparable(array $values): array
    {
        $out = [];
        foreach (array_keys(self::ORDERING_LABELS) as $key) {
            $v = $values[$key] ?? null;
            if ($v instanceof \DateTimeInterface) {
                $v = $v->format('Y-m-d');
            }
            $out[$key] = $key === 'no_details_required' ? (bool) $v : ($v === '' ? null : $v);
        }

        return $out;
    }

    private function describeChanges(array $before, array $after): string
    {
        $show = fn ($k, $v) => match (true) {
            $k === 'no_details_required' => $v ? 'Yes' : 'No',
            $v === null => '—',
            $k === 'expected_arrival_date' => $this->date($v),
            $k === 'freight_payment_type' => RawMaterialRequest::FREIGHT_TYPES[$v] ?? $v,
            default => (string) $v,
        };
        $parts = [];
        foreach (self::ORDERING_LABELS as $key => $label) {
            if ($before[$key] !== $after[$key]) {
                $parts[] = "{$label} {$show($key, $before[$key])} → {$show($key, $after[$key])}";
            }
        }

        return implode('; ', $parts);
    }

    private function respond(RawMaterialRequest $rmr, string $message, int $status = 200): JsonResponse
    {
        return response()->json(['data' => RawMaterialRequestController::rowFor($rmr->fresh(['order', 'purchase', 'events']), true), 'message' => $message], $status);
    }

    private function notify(RawMaterialRequest $rmr, User $actor, string $text, string $priority = 'medium'): void
    {
        OrderNotifier::send($rmr->order()->first(), $actor, 'raw_material', $text, 'materials', $priority);
    }

    private function ensureCompany(?Order $order): void
    {
        $this->ensureOrder($order);
    }

    private function date(mixed $date): string
    {
        return $date ? Carbon::parse($date)->format('d-M-Y') : '—';
    }

    private function clean(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
