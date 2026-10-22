<?php

namespace App\Models\Sales;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\TracksAuthors;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * A legal entity that sells and issues orders (e.g. Eminent Overseas, EO).
 * The prefix starts its order numbers. Belongs to the ERP's operating company.
 */
class SalesCompany extends Model
{
    use BelongsToCompany, TracksAuthors;

    public const LOGO_DISK = 'public';

    protected $fillable = ['name', 'prefix', 'gstin', 'address', 'email', 'phone', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public function logoUrl(): ?string
    {
        return $this->logo_path ? Storage::disk(self::LOGO_DISK)->url($this->logo_path) : null;
    }
}
