<?php

namespace App\Models\Stock;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\TracksAuthors;
use App\Models\Sales\SalesCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/** SKU Master: a stocked product. Deactivated SKUs keep their history. */
class Sku extends Model
{
    use BelongsToCompany, TracksAuthors;

    public const IMAGE_DISK = 'public';

    /** Units offered in forms (free text is still accepted). */
    public const UNITS = ['Nos', 'Pcs', 'Sq Ft', 'Mtr', 'Kg', 'Ltr', 'Set', 'Roll'];

    /** Materials offered in forms (free text is still accepted). */
    public const MATERIALS = ['SS 304', 'SS 316', 'MS', 'Hot Dipped Galvanized', 'Polyurethane', 'TPE', 'Concrete', 'Aluminium', 'Other'];

    protected $fillable = ['sales_company_id', 'sku', 'product_name', 'category', 'material', 'size', 'unit', 'reorder_level', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'reorder_level' => 'decimal:3'];
    }

    public function salesCompany(): BelongsTo
    {
        return $this->belongsTo(SalesCompany::class);
    }

    public function drawings(): HasMany
    {
        return $this->hasMany(SkuDrawing::class)->orderBy('created_at');
    }

    public function imageUrl(): ?string
    {
        return $this->image_path ? Storage::disk(self::IMAGE_DISK)->url($this->image_path) : null;
    }

    public function mappings(): HasMany
    {
        return $this->hasMany(VendorSku::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(StockDocument::class);
    }
}
