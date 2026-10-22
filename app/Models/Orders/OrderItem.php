<?php

namespace App\Models\Orders;

use App\Models\Stock\Sku;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A product line on an order. line_key is the id lots and packing lists refer to. */
class OrderItem extends Model
{
    protected $fillable = ['line_key', 'position', 'sku_id', 'product_code', 'description', 'material', 'quantity', 'unit', 'special_remarks', 'primer_required', 'primer_qty'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'primer_qty' => 'decimal:3', 'primer_required' => 'boolean', 'position' => 'integer'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function sku(): BelongsTo
    {
        return $this->belongsTo(Sku::class);
    }
}
