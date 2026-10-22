<?php

namespace App\Models\Orders;

use Illuminate\Database\Eloquent\Model;

/** The office's purchase details for a raw material request. */
class RawMaterialOrder extends Model
{
    protected $guarded = ['id', 'legacy_uuid'];

    protected function casts(): array
    {
        return ['no_details_required' => 'boolean', 'expected_arrival_date' => 'date', 'ordered_at' => 'datetime'];
    }
}
