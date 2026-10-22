<?php

namespace App\Models\Sales;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A KYC or commercial document for a customer, stored on the private disk. */
class CustomerDocument extends Model
{
    public const DISK = 'local';

    protected $fillable = ['type', 'label', 'file_name', 'path', 'mime_type', 'size', 'uploaded_by', 'uploaded_by_name'];

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
