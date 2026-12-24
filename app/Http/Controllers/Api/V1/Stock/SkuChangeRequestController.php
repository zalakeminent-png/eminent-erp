<?php

namespace App\Http\Controllers\Api\V1\Stock;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Sales\SalesCompany;
use App\Models\Stock\Sku;
use App\Models\Stock\SkuChangeRequest;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * SKU changes proposed by Factory Managers / Store Keepers (skus.propose) wait
 * here until an admin (skus.approve) approves or rejects them. Approving
 * applies only the fields that were proposed, so edits made in the meantime
 * to other fields are never overwritten.
 */
class SkuChangeRequestController extends Controller
{
    private const LABELS = [
        'sku' => 'SKU', 'product_name' => 'Product name', 'category' => 'Category', 'material' => 'Material', 'size' => 'Size',
        'unit' => 'Unit', 'reorder_level' => 'Reorder level', 'sales_company_id' => 'Selling company',
    ];

    public function __construct(private readonly ActivityLogger $activity) {}

    /** Called by SkuController when the user may propose but not save directly. */
    public static function propose(User $user, ?Sku $sku, array $data, ActivityLogger $activity): JsonResponse
    {
        $pending = SkuChangeRequest::query()->forCurrentCompany()->where('status', SkuChangeRequest::PENDING);
        if ($sku) {
            $before = $sku->only(array_keys($data));
            $changes = array_filter($data, fn ($v, $k) => $before[$k] != $v, ARRAY_FILTER_USE_BOTH);
            if (! $changes) {
                return response()->json(['message' => 'Nothing was changed.', 'errors' => ['sku' => ['Nothing was changed.']]], 422);
            }
            if ((clone $pending)->where('sku_id', $sku->id)->exists()) {
                return response()->json(['message' => "A change to {$sku->sku} is already waiting for approval.", 'errors' => ['sku' => ["A change to {$sku->sku} is already waiting for approval."]]], 422);
            }
            $before = array_intersect_key($before, $changes);
        } else {
            $changes = $data;
            $before = null;
            if ((clone $pending)->where('type', 'create')->whereRaw('LOWER(sku_code) = ?', [mb_strtolower($data['sku'])])->exists()) {
                return response()->json(['message' => 'A request to add this SKU is already waiting for approval.', 'errors' => ['sku' => ['A request to add this SKU is already waiting for approval.']]], 422);
            }
        }

        $request = SkuChangeRequest::create([
            'sku_id' => $sku?->id, 'type' => $sku ? 'update' : 'create', 'sku_code' => $data['sku'],
            'before' => $before, 'changes' => $changes, 'status' => SkuChangeRequest::PENDING, 'requested_by' => $user->id,
        ]);
        $activity->log('sku.change-requested', $sku, ['request_id' => $request->id, 'type' => $request->type, 'sku' => $data['sku'], 'changes' => $changes],
            ($sku ? 'Requested a change to SKU ' : 'Requested new SKU ')."{$data['sku']}", $user);

        return response()->json(['pending_approval' => true, 'message' => 'Sent for approval. The change will be applied once an admin approves it.'], 202);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $status = in_array($request->query('status'), ['pending', 'approved', 'rejected', 'cancelled', 'all'], true) ? $request->query('status') : 'pending';
        $query = SkuChangeRequest::query()->forCurrentCompany()->with('requester', 'reviewer')->latest('id');
        if (! $user->can('skus.approve')) {
            $query->where('requested_by', $user->id); // proposers only see their own
        }
        $pendingCount = (clone $query)->where('status', SkuChangeRequest::PENDING)->count();
        if ($status !== 'all') {
            $query->where('status', $status);
        }
        $rows = $query->limit(100)->get();
        $companies = SalesCompany::query()->whereIn('id', $rows->flatMap(fn ($r) => [$r->changes['sales_company_id'] ?? null, $r->before['sales_company_id'] ?? null])->filter()->unique())->pluck('name', 'id');

        return response()->json(['data' => $rows->map(fn (SkuChangeRequest $r) => $this->row($r, $companies)), 'pending_count' => $pendingCount]);
    }

    public function approve(Request $request, SkuChangeRequest $changeRequest): JsonResponse
    {
        $this->ensureCompany($changeRequest);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        $result = DB::transaction(function () use ($changeRequest, $request, $data) {
            $cr = SkuChangeRequest::query()->lockForUpdate()->findOrFail($changeRequest->id);
            if ($cr->status !== SkuChangeRequest::PENDING) {
                return response()->json(['message' => 'This request has already been '.$cr->status.'.'], 409);
            }
            $changes = $cr->changes;
            $companyId = Company::current()?->id;
            if (! empty($changes['sales_company_id']) && ! SalesCompany::query()->where('company_id', $companyId)->whereKey($changes['sales_company_id'])->exists()) {
                return response()->json(['message' => 'The selling company in this request no longer exists. Reject the request and ask for a new one.'], 422);
            }
            $codeTaken = fn (string $code, ?int $ignore) => Sku::query()->forCurrentCompany()->whereRaw('LOWER(sku) = ?', [mb_strtolower($code)])->when($ignore, fn ($q) => $q->where('id', '!=', $ignore))->exists();

            if ($cr->type === 'create') {
                if ($codeTaken($changes['sku'], null)) {
                    return response()->json(['message' => "SKU {$changes['sku']} now exists. Reject this request."], 422);
                }
                $sku = Sku::create($changes + ['is_active' => true]);
                $this->activity->log('sku.created', $sku, ['sku' => $sku->sku, 'request_id' => $cr->id, 'requested_by' => $cr->requested_by], "Created SKU {$sku->sku} (approved request)");
            } else {
                $sku = $cr->sku;
                if (! $sku || $sku->company_id !== $companyId) {
                    return response()->json(['message' => 'This SKU no longer exists. Reject the request.'], 409);
                }
                if (isset($changes['sku']) && $codeTaken($changes['sku'], $sku->id)) {
                    return response()->json(['message' => "SKU code {$changes['sku']} is now used by another SKU. Reject this request."], 422);
                }
                $before = $sku->only(array_keys($changes));
                $sku->update($changes);
                if ($diff = $this->activity->diff($before, $sku->only(array_keys($changes)))) {
                    $this->activity->log('sku.updated', $sku, ['changes' => $diff, 'request_id' => $cr->id, 'requested_by' => $cr->requested_by], "Updated SKU {$sku->sku} (approved request)");
                }
            }
            $cr->update(['status' => SkuChangeRequest::APPROVED, 'sku_id' => $sku->id, 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'review_note' => $data['note'] ?? null]);
            $this->activity->log('sku.change-approved', $sku, ['request_id' => $cr->id, 'requested_by' => $cr->requested_by], "Approved change request for SKU {$sku->sku}");

            return null;
        });

        return $result ?? response()->json(['message' => "Approved. SKU {$changeRequest->fresh()->sku_code} is updated."]);
    }

    public function reject(Request $request, SkuChangeRequest $changeRequest): JsonResponse
    {
        $this->ensureCompany($changeRequest);
        $data = $request->validate(['note' => ['required', 'string', 'max:500']], ['note.required' => 'Tell the requester why it is rejected.']);
        if ($changeRequest->status !== SkuChangeRequest::PENDING) {
            return response()->json(['message' => 'This request has already been '.$changeRequest->status.'.'], 409);
        }
        $changeRequest->update(['status' => SkuChangeRequest::REJECTED, 'reviewed_by' => $request->user()->id, 'reviewed_at' => now(), 'review_note' => $data['note']]);
        $this->activity->log('sku.change-rejected', $changeRequest->sku, ['request_id' => $changeRequest->id, 'requested_by' => $changeRequest->requested_by, 'note' => $data['note']], "Rejected change request for SKU {$changeRequest->sku_code}");

        return response()->json(['message' => 'Request rejected.']);
    }

    public function cancel(Request $request, SkuChangeRequest $changeRequest): JsonResponse
    {
        $this->ensureCompany($changeRequest);
        abort_unless($changeRequest->requested_by === $request->user()->id, 403);
        if ($changeRequest->status !== SkuChangeRequest::PENDING) {
            return response()->json(['message' => 'This request has already been '.$changeRequest->status.'.'], 409);
        }
        $changeRequest->update(['status' => SkuChangeRequest::CANCELLED]);
        $this->activity->log('sku.change-cancelled', $changeRequest->sku, ['request_id' => $changeRequest->id], "Cancelled change request for SKU {$changeRequest->sku_code}");

        return response()->json(['message' => 'Request cancelled.']);
    }

    private function ensureCompany(SkuChangeRequest $r): void
    {
        abort_unless($r->company_id === Company::current()?->id, 404);
    }

    /** @param Collection<int|string, string> $companies */
    private function row(SkuChangeRequest $r, $companies): array
    {
        $show = fn (string $field, $v) => $v === null || $v === '' ? null : ($field === 'sales_company_id' ? ($companies[$v] ?? "#{$v}") : (string) $v);

        return [
            'id' => $r->id, 'type' => $r->type, 'status' => $r->status, 'sku_id' => $r->sku_id, 'sku_code' => $r->sku_code,
            'changes' => collect($r->changes)->map(fn ($to, $field) => [
                'field' => $field, 'label' => self::LABELS[$field] ?? $field,
                'from' => $r->type === 'create' ? null : $show($field, $r->before[$field] ?? null), 'to' => $show($field, $to),
            ])->values(),
            'requested_by' => $r->requester?->full_name, 'requested_by_id' => $r->requested_by, 'requested_at' => $r->created_at?->toIso8601String(),
            'reviewed_by' => $r->reviewer?->full_name, 'reviewed_at' => $r->reviewed_at?->toIso8601String(), 'review_note' => $r->review_note,
        ];
    }
}
