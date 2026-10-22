<?php

namespace App\Models\Orders;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Raw material the factory needs for an order (RMR-00001); the office records the purchase. */
class RawMaterialRequest extends Model
{
    public const PENDING = 'Pending';

    public const ORDERED = 'Ordered';

    public const CANCELLED = 'Cancelled';

    public const STATUSES = [self::PENDING, self::ORDERED, self::CANCELLED];

    public const UNITS = ['Kgs', 'MT', 'Ltr', 'ML', 'Nos', 'Pcs', 'Mtr', 'Sq Ft', 'Box', 'Roll', 'Set'];

    public const FREIGHT_TYPES = ['prepaid' => 'Prepaid', 'to_pay' => 'To Pay'];

    protected $fillable = ['request_no', 'requested_by', 'requested_by_name', 'entries', 'remarks', 'status', 'cancelled_at', 'cancelled_by', 'cancelled_by_name', 'cancellation_reason'];

    protected function casts(): array
    {
        return ['entries' => 'array', 'cancelled_at' => 'datetime', 'request_no' => 'integer'];
    }

    public function number(): string
    {
        return 'RMR-'.str_pad((string) $this->request_no, 5, '0', STR_PAD_LEFT);
    }

    public function log(?User $actor, string $action, string $description, ?array $changes = null): void
    {
        $this->events()->create([
            'action' => $action, 'description' => $description, 'changes' => $changes, 'actor_id' => $actor?->id,
            'actor_name' => $actor?->full_name ?? 'System', 'actor_role' => $actor ? ($actor->can('raw-material-requests.update') ? 'office' : 'factory') : null,
        ]);
    }

    /** "SS 304 (2MM) – 500 Kgs, …" */
    public static function describeEntries(array $entries): string
    {
        return collect($entries)->map(fn ($e) => $e['material'].(! empty($e['specification']) ? " ({$e['specification']})" : '').' – '
            .Dispatch::formatQty($e['quantity'])." {$e['unit']}")->implode(', ');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function purchase(): HasOne
    {
        return $this->hasOne(RawMaterialOrder::class, 'request_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(RawMaterialRequestEvent::class, 'request_id')->orderBy('created_at')->orderBy('id');
    }
}
