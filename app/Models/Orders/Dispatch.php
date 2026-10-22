<?php

namespace App\Models\Orders;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A dispatch of goods against an order: submitted by the factory, approved by the office. */
class Dispatch extends Model
{
    public const STATUSES = ['Pending Approval', 'Approved', 'Rejected', 'Delivered', 'Withdrawn'];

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

    public function events(): HasMany
    {
        return $this->hasMany(DispatchEvent::class)->orderBy('created_at')->orderBy('id');
    }
}
