<?php

namespace App\Models\Orders;

use Illuminate\Database\Eloquent\Model;

/** Append-only history of a raw material request. */
class RawMaterialRequestEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['action', 'description', 'changes', 'actor_id', 'actor_name', 'actor_role', 'created_at'];

    protected function casts(): array
    {
        return ['changes' => 'array', 'created_at' => 'datetime'];
    }
}
