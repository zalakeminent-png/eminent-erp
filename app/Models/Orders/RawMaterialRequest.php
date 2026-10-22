<?php

namespace App\Models\Orders;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Raw material the factory needs for an order (RMR-00001); the office records the purchase. */
class RawMaterialRequest extends Model
{
    public const STATUSES = ['Pending', 'Ordered', 'Received', 'Cancelled'];

    protected $fillable = ['request_no', 'requested_by', 'requested_by_name', 'entries', 'remarks', 'status', 'cancelled_at', 'cancelled_by', 'cancelled_by_name', 'cancellation_reason'];

    protected function casts(): array
    {
        return ['entries' => 'array', 'cancelled_at' => 'datetime', 'request_no' => 'integer'];
    }

    public function number(): string
    {
        return 'RMR-'.str_pad((string) $this->request_no, 5, '0', STR_PAD_LEFT);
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
