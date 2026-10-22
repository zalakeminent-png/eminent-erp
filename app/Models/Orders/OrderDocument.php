<?php

namespace App\Models\Orders;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A file attached to an order (private disk). */
class OrderDocument extends Model
{
    public const DISK = 'local';

    protected $fillable = ['name', 'path', 'original_name', 'mime_type', 'extension', 'size', 'uploaded_by', 'uploaded_by_name', 'updated_by', 'updated_by_name'];

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
