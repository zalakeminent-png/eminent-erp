<?php

namespace App\Models\Orders;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A dispatch of goods against an order: submitted by the factory, approved by the office. */
class Dispatch extends Model
{
    public const PENDING = 'Pending Approval';

    public const APPROVED = 'Approved';

    public const REJECTED = 'Rejected';

    public const DELIVERED = 'Delivered';

    public const WITHDRAWN = 'Withdrawn';

    public const STATUSES = [self::PENDING, self::APPROVED, self::REJECTED, self::DELIVERED, self::WITHDRAWN];

    /** Count as shipped: the order's quantities and status follow these. */
    public const SHIPPED = [self::APPROVED, self::DELIVERED];

    /** Reserve quantity so two submissions cannot claim the same goods. */
    public const HOLDING = [self::PENDING, self::APPROVED, self::DELIVERED];

    public const KINDS = ['full', 'partial'];

    public const DOCUMENT_TYPES = ['tax_invoice' => 'Tax Invoice', 'delivery_challan' => 'Delivery Challan', 'other' => 'Other'];

    protected $guarded = ['id', 'legacy_uuid'];

    protected function casts(): array
    {
        return [
            'is_legacy' => 'boolean', 'proposed_dispatch_date' => 'date', 'approved_dispatch_date' => 'date', 'document_date' => 'date',
            'lr_date' => 'date', 'delivered_date' => 'date', 'submitted_at' => 'datetime', 'approved_at' => 'datetime',
            'rejected_at' => 'datetime', 'delivered_recorded_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(DispatchItem::class)->orderBy('id');
    }

    /** Appends a history entry. */
    public function log(?User $actor, string $action, string $description, ?array $changes = null): void
    {
        $this->events()->create([
            'action' => $action, 'description' => $description, 'changes' => $changes, 'actor_id' => $actor?->id,
            'actor_name' => $actor?->full_name ?? 'System', 'actor_role' => $actor ? ($actor->can('dispatch.approve') ? 'office' : 'factory') : null,
        ]);
    }

    /** "ET-WTS022 × 1,500 Pcs, ET-ITT019 × 20 Pcs" */
    public function itemSummary(int $limit = 3): string
    {
        $items = $this->items;
        $text = $items->take($limit)->map(fn (DispatchItem $i) => "{$i->product_code}".($i->lot_number ? " (Lot {$i->lot_number})" : '').' × '.self::formatQty($i->quantity).($i->unit ? " {$i->unit}" : ''))->implode(', ');

        return $items->count() > $limit ? $text.' and '.($items->count() - $limit).' more' : $text;
    }

    public static function formatQty(float|string|null $qty): string
    {
        $n = (float) $qty;

        return floor($n) == $n ? number_format($n) : rtrim(rtrim(number_format($n, 3), '0'), '.');
    }

    public function events(): HasMany
    {
        return $this->hasMany(DispatchEvent::class)->orderBy('created_at')->orderBy('id');
    }
}
