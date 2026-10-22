<?php

namespace App\Models\Orders;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A message between the office and the factory on an order. */
class OrderComment extends Model
{
    public const THREADS = ['admin_to_factory', 'factory_to_admin'];

    protected $fillable = ['user_id', 'user_name', 'user_role', 'thread', 'message'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
