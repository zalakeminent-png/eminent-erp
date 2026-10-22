<?php

namespace App\Models\Stock;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A revisioned engineering drawing for a SKU, stored on the private disk. */
class SkuDrawing extends Model
{
    public const DISK = 'local';

    protected $fillable = ['revision', 'file_name', 'path', 'mime_type', 'size', 'uploaded_by', 'updated_by', 'uploaded_by_name'];

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }

    public function sku(): BelongsTo
    {
        return $this->belongsTo(Sku::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
