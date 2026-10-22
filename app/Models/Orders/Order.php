<?php

namespace App\Models\Orders;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\TracksAuthors;
use App\Models\Factory;
use App\Models\Sales\Customer;
use App\Models\Sales\SalesCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An order released to a factory by a selling company. */
class Order extends Model
{
    use BelongsToCompany, TracksAuthors;

    public const STATUSES = [
        'Released', 'In Production', 'Ready for Dispatch', 'Partially Dispatched', 'Fully Dispatched',
        'Completed', 'Delayed', 'Hold', 'Cancelled', 'In Process', 'Pending',
    ];

    public const TYPES = ['Domestic', 'Export'];

    protected $fillable = [
        'sales_company_id', 'order_no', 'order_date', 'order_type', 'status', 'released_by', 'factory_id', 'factory_name', 'ready_date',
        'customer_id', 'customer_name', 'customer_display_name', 'bill_to', 'project_site_name', 'ship_to', 'po_no', 'po_date', 'pi_no', 'pi_date',
        'quotation_no', 'quotation_date', 'invoice_nos', 'comments_from_factory', 'dispatch_date', 'lr_no', 'pod',
        'lots', 'packing_list', 'export_details', 'dispatch_summary',
    ];

    protected static function booted(): void
    {
        // The release instant is kept by the server; ordinary edits do not restart it.
        static::saving(function (Order $order) {
            if ($order->status === 'Released' && $order->isDirty('status') && ! $order->isDirty('released_at')) {
                $order->released_at = now();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'order_date' => 'date', 'ready_date' => 'date', 'po_date' => 'date', 'pi_date' => 'date', 'quotation_date' => 'date', 'dispatch_date' => 'date',
            'released_at' => 'datetime', 'documents_updated_at' => 'datetime',
            'invoice_nos' => 'array', 'lots' => 'array', 'packing_list' => 'array', 'export_details' => 'array', 'dispatch_summary' => 'array',
        ];
    }

    public function salesCompany(): BelongsTo
    {
        return $this->belongsTo(SalesCompany::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function factory(): BelongsTo
    {
        return $this->belongsTo(Factory::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('position')->orderBy('id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(OrderComment::class)->orderBy('created_at')->orderBy('id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(OrderDocument::class)->orderBy('created_at');
    }

    public function dispatches(): HasMany
    {
        return $this->hasMany(Dispatch::class)->orderBy('dispatch_no');
    }

    public function rawMaterialRequests(): HasMany
    {
        return $this->hasMany(RawMaterialRequest::class)->orderBy('request_no');
    }
}
