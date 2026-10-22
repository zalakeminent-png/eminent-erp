<?php

namespace App\Models\Sales;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\TracksAuthors;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer of one selling company. Domestic customers are identified by
 * GSTIN (PAN and state are derived from it); export customers by name + country.
 */
class Customer extends Model
{
    use BelongsToCompany, TracksAuthors;

    public const DOMESTIC = 'domestic';

    public const EXPORT = 'export';

    public const TYPES = [self::DOMESTIC => 'Domestic', self::EXPORT => 'Export'];

    /** Details every customer must have before it is complete, in form order. */
    public const REQUIRED = [
        self::DOMESTIC => ['name', 'gstin', 'address', 'contact_person', 'phone', 'email'],
        self::EXPORT => ['name', 'country', 'address', 'contact_person', 'phone', 'email'],
    ];

    public const CATEGORIES = [
        'Limited Company', 'Private Limited Company', 'Partnership Firm', 'Proprietorship Firm', 'LLP',
        'Government Department', 'PSU', 'Trust / NGO', 'Other',
    ];

    public const DOCUMENT_TYPES = [
        'GST Certificate', 'PAN Card', 'TAN Certificate', 'Company Registration', 'VAT Certificate', 'Import Export License', 'Other',
    ];

    protected $fillable = [
        'sales_company_id', 'type', 'name', 'address', 'gstin', 'pan', 'vat_no', 'state_code', 'state', 'city', 'country',
        'contact_person', 'phone', 'email', 'payment_terms', 'category', 'category_other', 'is_active',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function salesCompany(): BelongsTo
    {
        return $this->belongsTo(SalesCompany::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(CustomerDocument::class)->orderBy('created_at');
    }

    /** @return list<string> required fields that are still blank */
    public function missingFields(): array
    {
        return array_values(array_filter(self::REQUIRED[$this->type] ?? self::REQUIRED[self::DOMESTIC],
            fn (string $field) => trim((string) $this->getAttribute($field)) === ''));
    }
}
