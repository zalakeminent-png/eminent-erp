<?php

namespace App\Http\Controllers\Api\V1\Orders;

use App\Http\Controllers\Controller;
use App\Models\Orders\Dispatch;
use App\Models\Orders\Order;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Orders\DispatchLedger;
use App\Services\Orders\OrderNotifier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Dispatch workflow (ported from OrderFlow).
 *
 *   factory submits ─▶ Pending Approval ─┬─ office approves (with documents) ─▶ Approved ─ office records delivery ─▶ Delivered
 *                         ▲              └─ office rejects (reason) ─▶ Rejected ─┐
 *                         └────────────── factory corrects and resubmits ◀───────┘
 *   factory may withdraw a Pending or Rejected submission ─▶ Withdrawn
 *
 * Only Approved and Delivered dispatches count as shipped; the order follows them.
 * Factory actions need dispatch.create, office actions dispatch.approve.
 */
class DispatchWorkflowController extends Controller
{
    use Concerns\OrderAccess;

    private const PHONE = 'regex:/^[0-9+()\-\s\/,.]*$/';

    private const EDIT_LABELS = [
        'approved_dispatch_date' => 'Dispatch date', 'transporter_name' => 'Transporter', 'transporter_contact' => 'Transporter contact',
        'document_type' => 'Document type', 'document_number' => 'Document number', 'document_date' => 'Document date',
        'other_document_description' => 'Document description', 'eway_bill_no' => 'E-Way Bill No', 'lr_number' => 'LR number',
        'lr_date' => 'LR date', 'delivered_date' => 'Delivered date',
    ];

    public function __construct(private readonly ActivityLogger $activity) {}

    /** Lines of the order with what is still available, for the submit form. */
    public function lines(Order $order): JsonResponse
    {
        $this->ensureCompany($order);

        return response()->json(['data' => [
            'lines' => DispatchLedger::overview($order),
            'has_lots' => (bool) $order->lots,
            'transporters' => Dispatch::query()->whereNotNull('transporter_name')->select('transporter_name', 'transporter_contact')
                ->orderByDesc('id')->get()->unique('transporter_name')->take(50)->values()
                ->map(fn ($d) => ['name' => $d->transporter_name, 'contact' => $d->transporter_contact]),
        ]]);
    }

    public function store(Request $request, Order $order): JsonResponse
    {
        $this->ensureCompany($order);
        $user = $request->user();
        $data = $request->validate($this->submissionRules(), $this->messages());

        for ($attempt = 1; ; $attempt++) {
            try {
                $dispatch = DB::transaction(function () use ($user, $order, $data) {
                    $order = $this->lockOrderForDispatch($order->id);
                    $lines = DispatchLedger::validateLines($order, $data['lines'], $data['kind'], DispatchLedger::quantities($order, Dispatch::HOLDING));
                    $dispatch = new Dispatch($this->submissionValues($data) + [
                        'dispatch_no' => (int) Dispatch::query()->max('dispatch_no') + 1, 'status' => Dispatch::PENDING,
                        'submitted_by' => $user->id, 'submitted_by_name' => $user->full_name, 'submitted_at' => now(),
                    ]);
                    $dispatch->order_id = $order->id;
                    $dispatch->save();
                    $this->saveLines($dispatch, $lines);
                    $dispatch->log($user, 'submitted', 'Submitted for approval: '.$this->describeSubmission($dispatch).'.');

                    return $dispatch;
                });

                break;
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 3) {
                    throw $e;
                }
            }
        }
        $this->activity->log('dispatch.submitted', $dispatch, ['order_no' => $order->order_no], "Submitted dispatch #{$dispatch->dispatch_no} for order {$order->order_no}");

        $this->notify($dispatch, $request->user(), 'submitted dispatch #'.$dispatch->dispatch_no.' for approval ('.$dispatch->itemSummary().')', 'high');

        return $this->respond($dispatch, 'Dispatch submitted for approval.', 201);
    }

    /** Factory corrects a rejected submission and sends it again. */
    public function resubmit(Request $request, Dispatch $dispatch): JsonResponse
    {
        $this->ensureCompany($dispatch->order);
        $user = $request->user();
        $data = $request->validate($this->submissionRules(), $this->messages());

        $dispatch = DB::transaction(function () use ($dispatch, $user, $data) {
            $dispatch = $this->lockDispatch($dispatch->id, [Dispatch::REJECTED], 'Only a rejected dispatch can be corrected and resubmitted.');
            $order = $this->lockOrderForDispatch($dispatch->order_id);
            $lines = DispatchLedger::validateLines($order, $data['lines'], $data['kind'], DispatchLedger::quantities($order, Dispatch::HOLDING, $dispatch->id));
            $before = $this->describeSubmission($dispatch);
            $dispatch->update($this->submissionValues($data) + [
                'status' => Dispatch::PENDING, 'submitted_by' => $user->id, 'submitted_by_name' => $user->full_name, 'submitted_at' => now(),
                'rejected_by' => null, 'rejected_by_name' => null, 'rejected_at' => null, 'rejection_reason' => null,
            ]);
            $dispatch->items()->delete();
            $this->saveLines($dispatch, $lines);
            $dispatch->load('items');
            $dispatch->log($user, 'resubmitted', 'Corrected and resubmitted: '.$this->describeSubmission($dispatch).'.', ['before' => $before]);

            return $dispatch;
        });

        $this->notify($dispatch, $user, "corrected and resubmitted dispatch #{$dispatch->dispatch_no}", 'high');

        return $this->respond($dispatch, 'Dispatch resubmitted for approval.');
    }

    public function withdraw(Request $request, Dispatch $dispatch): JsonResponse
    {
        $this->ensureCompany($dispatch->order);
        $reason = $this->clean($request->validate(['reason' => ['nullable', 'string', 'max:1000']])['reason'] ?? null);
        $dispatch = DB::transaction(function () use ($dispatch, $request, $reason) {
            $dispatch = $this->lockDispatch($dispatch->id, [Dispatch::PENDING, Dispatch::REJECTED], 'Only a dispatch that is pending approval or rejected can be withdrawn.');
            $dispatch->update(['status' => Dispatch::WITHDRAWN]);
            $dispatch->log($request->user(), 'withdrawn', 'Withdrawn by the factory'.($reason ? ": {$reason}" : '.'));

            return $dispatch;
        });

        $this->notify($dispatch, $request->user(), "withdrew dispatch #{$dispatch->dispatch_no}");

        return $this->respond($dispatch, 'Dispatch withdrawn.');
    }

    /** Office accepts the dispatch date and records the dispatch documents. */
    public function approve(Request $request, Dispatch $dispatch): JsonResponse
    {
        $this->ensureCompany($dispatch->order);
        $user = $request->user();
        $data = $request->validate($this->documentationRules(), $this->messages());

        $dispatch = DB::transaction(function () use ($dispatch, $user, $data) {
            $dispatch = Dispatch::query()->whereKey($dispatch->id)->lockForUpdate()->firstOrFail();
            abort_unless($dispatch->status === Dispatch::PENDING, 409, $this->stateMessage($dispatch, 'approved'));
            $order = Order::query()->whereKey($dispatch->order_id)->lockForUpdate()->firstOrFail();
            $this->assertDatesValid($order, $data);
            // Re-check against what shipped since the submission, so an approval never over-dispatches.
            $lines = $dispatch->items->map(fn ($i) => ['line_key' => $i->line_key, 'lot_key' => $i->lot_key, 'quantity' => $i->quantity])->all();
            DispatchLedger::validateLines($order, $lines, 'partial', DispatchLedger::quantities($order, Dispatch::SHIPPED, $dispatch->id));

            $values = $this->documentationValues($data);
            $delivered = $values['delivered_date'] !== null;
            $proposed = $dispatch->proposed_dispatch_date?->format('Y-m-d');
            $dispatch->update($values + ['status' => $delivered ? Dispatch::DELIVERED : Dispatch::APPROVED,
                'approved_by' => $user->id, 'approved_by_name' => $user->full_name, 'approved_at' => now()] + ($delivered ? $this->deliveredBy($user) : []));
            $dateNote = $proposed === $values['approved_dispatch_date']
                ? 'dispatch date '.$this->date($values['approved_dispatch_date']).' accepted'
                : 'dispatch date corrected from '.$this->date($proposed).' to '.$this->date($values['approved_dispatch_date']);
            $dispatch->log($user, 'approved', "Approved: {$dateNote}; {$this->describeDocumentation($dispatch)}.");
            if ($delivered) {
                $dispatch->log($user, 'delivered', 'Delivered on '.$this->date($values['delivered_date']).'.');
            }
            DispatchLedger::apply($order);

            return $dispatch;
        });
        $order = $dispatch->order()->first();
        $this->activity->log('dispatch.approved', $dispatch, ['order_no' => $order->order_no], "Approved dispatch #{$dispatch->dispatch_no} of order {$order->order_no}");

        $this->notify($dispatch, $user, "approved dispatch #{$dispatch->dispatch_no} (LR {$dispatch->lr_number}); order is now {$order->status}", 'high');

        return $this->respond($dispatch, "Dispatch approved. Order is now {$order->status}.");
    }

    public function reject(Request $request, Dispatch $dispatch): JsonResponse
    {
        $this->ensureCompany($dispatch->order);
        $reason = $this->clean($request->validate(['reason' => ['required', 'string', 'max:1000']], ['reason.required' => 'Please give a reason so the factory knows what to correct.'])['reason']);
        if (! $reason) {
            throw ValidationException::withMessages(['reason' => 'Please give a reason so the factory knows what to correct.']);
        }
        $dispatch = DB::transaction(function () use ($dispatch, $request, $reason) {
            $dispatch = Dispatch::query()->whereKey($dispatch->id)->lockForUpdate()->firstOrFail();
            abort_unless($dispatch->status === Dispatch::PENDING, 409, $this->stateMessage($dispatch, 'rejected'));
            $user = $request->user();
            $dispatch->update(['status' => Dispatch::REJECTED, 'rejected_by' => $user->id, 'rejected_by_name' => $user->full_name, 'rejected_at' => now(), 'rejection_reason' => $reason]);
            $dispatch->log($user, 'rejected', "Rejected: {$reason}");

            return $dispatch;
        });

        $this->notify($dispatch, $request->user(), "returned dispatch #{$dispatch->dispatch_no} for correction: {$reason}", 'high');

        return $this->respond($dispatch, 'Dispatch returned to the factory.');
    }

    /** Office corrects the documents, dates or delivery of an approved dispatch. */
    public function update(Request $request, Dispatch $dispatch): JsonResponse
    {
        $this->ensureCompany($dispatch->order);
        $user = $request->user();
        $data = $request->validate($this->documentationRules(), $this->messages());

        [$dispatch, $changes] = DB::transaction(function () use ($dispatch, $user, $data) {
            $dispatch = Dispatch::query()->whereKey($dispatch->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($dispatch->status, Dispatch::SHIPPED, true), 409, 'Only an approved dispatch can be edited here.');
            $order = Order::query()->whereKey($dispatch->order_id)->lockForUpdate()->firstOrFail();
            $this->assertDatesValid($order, $data);
            $before = $this->comparable($dispatch);
            $values = $this->documentationValues($data);
            $after = $this->comparable(array_merge($before, $values));
            $changes = $this->describeChanges($before, $after);
            if (! $changes) {
                return [$dispatch, []];
            }
            $isDelivered = $values['delivered_date'] !== null;
            $dispatch->update($values + ['status' => $isDelivered ? Dispatch::DELIVERED : Dispatch::APPROVED]
                + ($isDelivered && $before['delivered_date'] !== $after['delivered_date'] ? $this->deliveredBy($user) : [])
                + (! $isDelivered ? ['delivered_recorded_by' => null, 'delivered_recorded_by_name' => null, 'delivered_recorded_at' => null] : []));
            $dispatch->log($user, 'updated', 'Dispatch details corrected: '.implode('; ', $changes).'.', ['before' => $before, 'after' => $after]);
            DispatchLedger::apply($order);

            return [$dispatch, $changes];
        });

        if ($changes) {
            $this->notify($dispatch, $user, "updated dispatch #{$dispatch->dispatch_no}: ".implode('; ', $changes));
        }

        return $this->respond($dispatch, $changes ? 'Dispatch details saved.' : 'Nothing changed.');
    }

    public function deliver(Request $request, Dispatch $dispatch): JsonResponse
    {
        $this->ensureCompany($dispatch->order);
        $data = $request->validate(['delivered_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today']], [
            'delivered_date.required' => 'Delivered Date is required.',
            'delivered_date.before_or_equal' => 'Delivered Date cannot be in the future. Leave delivery pending until the goods arrive.',
        ]);
        $dispatch = DB::transaction(function () use ($dispatch, $request, $data) {
            $dispatch = Dispatch::query()->whereKey($dispatch->id)->lockForUpdate()->firstOrFail();
            abort_unless($dispatch->status === Dispatch::APPROVED, 409, $dispatch->status === Dispatch::DELIVERED
                ? 'Delivery has already been recorded for this dispatch.' : 'Delivery can be recorded only after the dispatch is approved.');
            if ($dispatch->approved_dispatch_date && $data['delivered_date'] < $dispatch->approved_dispatch_date->format('Y-m-d')) {
                throw ValidationException::withMessages(['delivered_date' => 'Delivered Date cannot be before the dispatch date ('.$this->date($dispatch->approved_dispatch_date).').']);
            }
            $dispatch->update(['status' => Dispatch::DELIVERED, 'delivered_date' => $data['delivered_date']] + $this->deliveredBy($request->user()));
            $dispatch->log($request->user(), 'delivered', 'Delivered on '.$this->date($data['delivered_date']).'.');

            return $dispatch;
        });

        $this->notify($dispatch, $request->user(), "recorded delivery of dispatch #{$dispatch->dispatch_no} on {$this->date($dispatch->delivered_date)}");

        return $this->respond($dispatch, 'Delivery recorded.');
    }

    // ── validation ──────────────────────────────────────────────────────────

    private function submissionRules(): array
    {
        return [
            'kind' => ['required', Rule::in(Dispatch::KINDS)],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.line_key' => ['required', 'string', 'max:100'],
            'lines.*.lot_key' => ['nullable', 'string', 'max:100'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'transporter_name' => ['required', 'string', 'max:255'],
            'transporter_contact' => ['nullable', 'string', 'max:50', self::PHONE],
            'proposed_dispatch_date' => ['required', 'date_format:Y-m-d'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ];
    }

    private function documentationRules(): array
    {
        return [
            'approved_dispatch_date' => ['required', 'date_format:Y-m-d'],
            'transporter_name' => ['required', 'string', 'max:255'],
            'transporter_contact' => ['nullable', 'string', 'max:50', self::PHONE],
            'document_type' => ['required', Rule::in(array_keys(Dispatch::DOCUMENT_TYPES))],
            'document_number' => ['nullable', 'required_if:document_type,tax_invoice,delivery_challan', 'string', 'max:100'],
            'document_date' => ['nullable', 'required_if:document_type,tax_invoice,delivery_challan', 'date_format:Y-m-d'],
            'other_document_description' => ['nullable', 'required_if:document_type,other', 'string', 'max:255'],
            'eway_bill_no' => ['nullable', 'string', 'max:50'],
            'lr_number' => ['required', 'string', 'max:100'],
            'lr_date' => ['required', 'date_format:Y-m-d'],
            'delivery_status' => ['required', Rule::in(['pending', 'delivered'])],
            'delivered_date' => ['nullable', 'required_if:delivery_status,delivered', 'date_format:Y-m-d', 'before_or_equal:today'],
        ];
    }

    private function messages(): array
    {
        $isChallan = request('document_type') === 'delivery_challan';

        return [
            'kind.required' => 'Choose Full Order Dispatched or Partially Dispatched.',
            'lines.required' => 'Enter a quantity for at least one item.',
            'lines.*.quantity.gt' => 'Dispatched quantity must be greater than zero.',
            'transporter_name.required' => 'Transporter Name is required.',
            'proposed_dispatch_date.required' => 'Date of Dispatch is required.',
            'approved_dispatch_date.required' => 'Date of Dispatch is required.',
            'document_type.required' => 'Choose a Document Type.',
            'document_number.required_if' => $isChallan ? 'Delivery Challan Number is required.' : 'Tax Invoice Number is required.',
            'document_date.required_if' => $isChallan ? 'Delivery Challan Date is required.' : 'Tax Invoice Date is required.',
            'other_document_description.required_if' => 'Describe the document when Other is selected.',
            'lr_number.required' => 'Transporter Document / LR Number is required.',
            'lr_date.required' => 'Transporter Document / LR Date is required.',
            'delivered_date.required_if' => 'Delivered Date is required when delivery is confirmed.',
            'delivered_date.before_or_equal' => 'Delivered Date cannot be in the future. Leave delivery pending until the goods arrive.',
            'transporter_contact.regex' => 'Contact number may contain only digits, spaces and + - ( ) / , characters.',
        ];
    }

    private function assertDatesValid(Order $order, array $data): void
    {
        $errors = [];
        $orderDate = $order->order_date->format('Y-m-d');
        if ($data['approved_dispatch_date'] < $orderDate) {
            $errors['approved_dispatch_date'] = 'Date of Dispatch cannot be before the order date ('.$this->date($orderDate).').';
        }
        if (($data['delivery_status'] ?? null) === 'delivered' && ! empty($data['delivered_date']) && $data['delivered_date'] < $data['approved_dispatch_date']) {
            $errors['delivered_date'] = 'Delivered Date cannot be before the Date of Dispatch.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function lockOrderForDispatch(int $orderId): Order
    {
        $order = Order::query()->whereKey($orderId)->lockForUpdate()->firstOrFail();
        abort_if(in_array($order->status, ['Cancelled', 'Hold'], true), 409, "This order is {$order->status}; it cannot be dispatched.");
        abort_if($order->status === 'Released', 409, 'Accept the order before submitting a dispatch.');

        return $order;
    }

    private function lockDispatch(int $id, array $allowed, string $message): Dispatch
    {
        $dispatch = Dispatch::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        abort_unless(in_array($dispatch->status, $allowed, true), 409, $message);

        return $dispatch;
    }

    private function submissionValues(array $data): array
    {
        return [
            'kind' => $data['kind'], 'transporter_name' => trim($data['transporter_name']), 'transporter_contact' => $this->clean($data['transporter_contact'] ?? null),
            'proposed_dispatch_date' => $data['proposed_dispatch_date'], 'remarks' => $this->clean($data['remarks'] ?? null),
        ];
    }

    private function saveLines(Dispatch $dispatch, array $lines): void
    {
        foreach ($lines as $line) {
            $dispatch->items()->create(collect($line)->only(['order_item_id', 'line_key', 'lot_key', 'lot_number', 'product_code', 'description', 'unit', 'quantity'])->all());
        }
    }

    private function documentationValues(array $data): array
    {
        $type = $data['document_type'];

        return [
            'approved_dispatch_date' => $data['approved_dispatch_date'], 'transporter_name' => trim($data['transporter_name']),
            'transporter_contact' => $this->clean($data['transporter_contact'] ?? null), 'document_type' => $type,
            'document_number' => $this->clean($data['document_number'] ?? null), 'document_date' => $type === 'other' ? null : ($data['document_date'] ?? null),
            'other_document_description' => $type === 'other' ? $this->clean($data['other_document_description'] ?? null) : null,
            'eway_bill_no' => $this->clean($data['eway_bill_no'] ?? null), 'lr_number' => $this->clean($data['lr_number']), 'lr_date' => $data['lr_date'],
            'delivered_date' => $data['delivery_status'] === 'delivered' ? $data['delivered_date'] : null,
        ];
    }

    private function deliveredBy(User $user): array
    {
        return ['delivered_recorded_by' => $user->id, 'delivered_recorded_by_name' => $user->full_name, 'delivered_recorded_at' => now()];
    }

    private function comparable(Dispatch|array $source): array
    {
        $out = [];
        foreach (array_keys(self::EDIT_LABELS) as $key) {
            $v = $source instanceof Dispatch ? $source->getAttribute($key) : ($source[$key] ?? null);
            if ($v instanceof \DateTimeInterface) {
                $v = $v->format('Y-m-d');
            }
            $out[$key] = $v === '' ? null : $v;
        }

        return $out;
    }

    private function describeChanges(array $before, array $after): array
    {
        $show = fn (string $key, mixed $v) => match (true) {
            $v === null => '—',
            str_ends_with($key, '_date') => $this->date($v),
            $key === 'document_type' => Dispatch::DOCUMENT_TYPES[$v] ?? $v,
            default => (string) $v,
        };
        $changes = [];
        foreach (self::EDIT_LABELS as $key => $label) {
            if ($before[$key] !== $after[$key]) {
                $changes[] = "{$label} {$show($key, $before[$key])} → {$show($key, $after[$key])}";
            }
        }

        return $changes;
    }

    private function describeSubmission(Dispatch $d): string
    {
        $kind = $d->kind === 'full' ? 'Full Order Dispatched' : 'Partially Dispatched';

        return "{$kind} – {$d->itemSummary(5)}; date of dispatch {$this->date($d->proposed_dispatch_date)}; via {$d->transporter_name}";
    }

    private function describeDocumentation(Dispatch $d): string
    {
        $doc = match ($d->document_type) {
            'tax_invoice' => "Tax Invoice {$d->document_number} dated {$this->date($d->document_date)}",
            'delivery_challan' => "Delivery Challan {$d->document_number} dated {$this->date($d->document_date)}",
            default => $d->other_document_description.($d->document_number ? " {$d->document_number}" : ''),
        };

        return "via {$d->transporter_name}; {$doc}; LR {$d->lr_number} dated {$this->date($d->lr_date)}"
            .($d->eway_bill_no ? "; E-Way Bill {$d->eway_bill_no}" : '').($d->delivered_date ? '' : '; delivery pending');
    }

    private function stateMessage(Dispatch $d, string $verb): string
    {
        return match ($d->status) {
            Dispatch::APPROVED, Dispatch::DELIVERED => 'This dispatch has already been approved.',
            Dispatch::REJECTED => 'This dispatch was rejected and is waiting for the factory to correct it.',
            Dispatch::WITHDRAWN => 'This dispatch was withdrawn by the factory.',
            default => "This dispatch cannot be {$verb}.",
        };
    }

    private function respond(Dispatch $dispatch, string $message, int $status = 200): JsonResponse
    {
        return response()->json(['data' => DispatchController::rowFor($dispatch->fresh(['items', 'events', 'order']), true), 'message' => $message], $status);
    }

    private function notify(Dispatch $dispatch, User $actor, string $text, string $priority = 'medium'): void
    {
        OrderNotifier::send($dispatch->order()->first(), $actor, 'dispatch', $text, 'dispatches', $priority);
    }

    private function ensureCompany(?Order $order): void
    {
        $this->ensureOrder($order);
    }

    private function date(mixed $date): string
    {
        if (! $date) {
            return '—';
        }

        return ($date instanceof \DateTimeInterface ? Carbon::instance($date) : Carbon::parse($date))->format('d-M-Y');
    }

    private function clean(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
