<?php

namespace App\Models\Orders;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DispatchItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['order_item_id', 'line_key', 'lot_key', 'lot_number', 'product_code', 'description', 'unit', 'quantity'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'lot_number' => 'integer'];
    }

    public function dispatch(): BelongsTo
    {
        return $this->belongsTo(Dispatch::class);
    }
}
