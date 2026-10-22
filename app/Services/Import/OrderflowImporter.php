<?php

namespace App\Services\Import;

use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\Factory;
use App\Models\Orders\Dispatch;
use App\Models\Orders\Order;
use App\Models\Orders\OrderComment;
use App\Models\Orders\OrderDocument;
use App\Models\Orders\OrderItem;
use App\Models\Orders\RawMaterialRequest;
use App\Models\Sales\Customer;
use App\Models\Sales\CustomerDocument;
use App\Models\Sales\SalesCompany;
use App\Models\Stock\Sku;
use App\Models\Stock\SkuDrawing;
use App\Support\Gst;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Copies OrderFlow records into the ERP. Safe to re-run: rows are matched by
 * their OrderFlow id (legacy_uuid). Until switch-over OrderFlow is the source,
 * so imported companies and customers are refreshed from it on every run.
 * SKUs are the ERP's shared product master: an existing SKU (same code, or
 * imported before) only gets its blank fields filled and is never overwritten.
 */
class OrderflowImporter
{
    public const STEPS = ['companies', 'customers', 'products', 'orders', 'dispatches', 'raw-materials', 'history'];

    /** Steps that need imported orders to link to. */
    private const NEEDS_ORDERS = ['dispatches', 'raw-materials'];

    /** @var array<string, array{created: int, updated: int, linked: int, skipped: int}> */
    public array $stats = [];

    /** @var list<string> */
    public array $warnings = [];

    /** @var array<string, int> OrderFlow company uuid => sales_companies.id */
    private array $companyMap = [];

    /** @var array<string, int> OrderFlow order uuid => orders.id */
    private array $orderMap = [];

    public function __construct(
        private readonly ConnectionInterface $source,
        private readonly LegacyFiles $files,
    ) {}

    /** @param list<string> $steps */
    public function run(array $steps): void
    {
        abort_unless(Company::current(), 500, 'The ERP company is not configured. Run the database seeder first.');
        foreach (self::STEPS as $step) {
            // Later steps need the company map even when companies are not re-imported.
            if ($step === 'companies' && ! in_array('companies', $steps, true)) {
                $this->loadCompanyMap();

                continue;
            }
            if (in_array($step, self::NEEDS_ORDERS, true) && ! in_array('orders', $steps, true) && ! $this->orderMap) {
                $this->orderMap = Order::query()->whereNotNull('legacy_uuid')->pluck('id', 'legacy_uuid')->all();
            }
            if (in_array($step, $steps, true)) {
                $this->{Str::camel($step)}();
            }
        }
        $this->warnings = array_merge($this->warnings, $this->files->warnings);
    }

    private function companies(): void
    {
        foreach ($this->source->table('companies')->orderBy('created_at')->get() as $row) {
            $prefix = strtoupper(trim($row->prefix));
            $company = SalesCompany::query()->where('legacy_uuid', $row->id)->first();
            $action = $company ? 'updated' : 'created';
            if (! $company && ($company = SalesCompany::query()->forCurrentCompany()->whereNull('legacy_uuid')->where('prefix', $prefix)->first())) {
                $action = 'linked';
            }
            $company ??= new SalesCompany;
            $gstin = Gst::normalize($row->gst_no);
            if ($gstin && ! Gst::isValid($gstin)) {
                $this->warnings[] = "Company {$row->name}: GST number \"{$row->gst_no}\" is not a valid GSTIN and was left empty.";
                $gstin = null;
            }
            $company->fill([
                'name' => trim($row->name), 'prefix' => $prefix, 'gstin' => $gstin, 'address' => $this->clean($row->address),
                'email' => $this->clean($row->email), 'phone' => $this->clean($row->phone), 'is_active' => (bool) $row->active,
            ]);
            $company->legacy_uuid = $row->id;
            if (! $company->logo_path && ($logo = $this->files->store($row->logo_url, SalesCompany::LOGO_DISK, 'sales-company-logos', "Logo of {$row->name}"))) {
                $company->logo_path = $logo['path'];
            }
            $this->saveWithTimestamps($company, $row->created_at, $row->updated_at);
            $this->companyMap[$row->id] = $company->id;
            $this->count('companies', $action);
        }
    }

    private function customers(): void
    {
        foreach ($this->source->table('customers')->orderBy('created_at')->get() as $row) {
            $customer = Customer::query()->where('legacy_uuid', $row->id)->first();
            $action = $customer ? 'updated' : 'created';
            $customer ??= new Customer;
            $type = strcasecmp((string) $row->type, 'Export') === 0 ? Customer::EXPORT : Customer::DOMESTIC;
            $gstin = $type === Customer::DOMESTIC ? Gst::normalize($row->gst_no) : null;
            if ($gstin && ! Gst::isValid($gstin)) {
                $this->warnings[] = "Customer {$row->name}: GST number \"{$row->gst_no}\" is not a valid GSTIN".(strlen($gstin) > 15 ? ' and was left empty.' : '; kept as entered.');
                $gstin = strlen($gstin) > 15 ? null : $gstin;
            }
            $derived = Gst::derive($gstin);
            [$category, $categoryOther] = $this->category($row->category, $row->category_other);
            if ($row->company_id && ! isset($this->companyMap[$row->company_id])) {
                $this->warnings[] = "Customer {$row->name}: its selling company was not found; imported without one.";
            }

            $customer->fill([
                'sales_company_id' => $this->companyMap[$row->company_id] ?? null,
                'type' => $type, 'name' => trim($row->name), 'address' => $this->clean($row->address), 'gstin' => $gstin,
                'pan' => $derived['pan'] ?? ($type === Customer::DOMESTIC ? Str::limit((string) $this->clean($row->pan_no), 10, '') ?: null : null),
                'state_code' => $derived['state_code'] ?? ($type === Customer::DOMESTIC ? Str::limit((string) $this->clean($row->state_code), 2, '') ?: null : null),
                'state' => $derived['state'] ?? ($type === Customer::DOMESTIC ? $this->clean($row->state) : null),
                'vat_no' => $type === Customer::EXPORT ? $this->clean($row->vat_no) : null,
                'city' => $this->clean($row->city), 'country' => $type === Customer::DOMESTIC ? ($this->clean($row->country) ?? 'India') : $this->clean($row->country),
                'contact_person' => $this->clean($row->contact_person), 'phone' => $this->clean($row->phone), 'email' => $this->clean($row->email),
                'payment_terms' => $this->clean($row->payment_terms), 'category' => $category, 'category_other' => $categoryOther,
            ]);
            $customer->is_active ??= true;
            $customer->legacy_uuid = $row->id;
            $this->saveWithTimestamps($customer, $row->created_at, $row->last_modified_at ?? $row->updated_at);
            $this->count('customers', $action);

            foreach ($this->source->table('customer_documents')->where('customer_id', $row->id)->get() as $doc) {
                if (CustomerDocument::query()->where('legacy_uuid', $doc->id)->exists()) {
                    $this->count('customer documents', 'skipped');

                    continue;
                }
                $file = $this->files->store($doc->file_url, CustomerDocument::DISK, "customer-documents/{$customer->id}", "Document {$doc->file_name} of {$row->name}");
                if (! $file) {
                    $this->count('customer documents', 'skipped');

                    continue;
                }
                $document = new CustomerDocument([
                    'type' => in_array($doc->type, Customer::DOCUMENT_TYPES, true) ? $doc->type : 'Other',
                    'label' => in_array($doc->type, Customer::DOCUMENT_TYPES, true) ? $this->clean($doc->label) : trim("{$doc->type} {$doc->label}"),
                    'file_name' => Str::limit($doc->file_name ?: $file['name'], 255, ''), 'path' => $file['path'],
                    'mime_type' => $doc->mime_type ?: $file['mime'], 'size' => $file['size'], 'uploaded_by_name' => $this->clean($doc->uploaded_by),
                ]);
                $document->customer_id = $customer->id;
                $document->legacy_uuid = $doc->id;
                $this->saveWithTimestamps($document, $doc->uploaded_at ?? $doc->created_at, $doc->updated_at);
                $this->count('customer documents', 'created');
            }
        }
    }

    private function products(): void
    {
        foreach ($this->source->table('products')->orderBy('created_at')->get() as $row) {
            $code = trim($row->code);
            $sku = Sku::query()->where('legacy_uuid', $row->id)->first();
            $action = $sku ? 'updated' : 'created';
            if (! $sku && ($sku = Sku::query()->forCurrentCompany()->whereNull('legacy_uuid')->whereRaw('LOWER(sku) = ?', [mb_strtolower($code)])->first())) {
                $action = 'linked';
            }
            $name = trim(preg_replace('/\s+/', ' ', $row->description));
            if (mb_strlen($name) > 255) {
                $this->warnings[] = "Product {$code}: description is longer than 255 characters and was shortened.";
                $name = Str::limit($name, 252);
            }
            $values = [
                'sku' => Str::limit($code, 60, ''), 'product_name' => $name, 'material' => $this->clean($row->material),
                'unit' => Str::limit((string) $this->clean($row->default_unit), 20, '') ?: null, 'sales_company_id' => $this->companyMap[$row->company_id] ?? null,
            ];

            if (! $sku) {
                $sku = new Sku($values + ['is_active' => true]);
            } else {
                foreach ($values as $field => $value) {
                    if ($sku->getAttribute($field) === null || $sku->getAttribute($field) === '') {
                        $sku->setAttribute($field, $value);
                    }
                }
            }
            $sku->legacy_uuid = $row->id;
            if (! $sku->image_path && ($image = $this->files->store($row->image_url, Sku::IMAGE_DISK, 'sku-images', "Image of product {$code}"))) {
                $sku->image_path = $image['path'];
            }
            $action === 'created' ? $this->saveWithTimestamps($sku, $row->created_at, $row->updated_at) : $sku->save();
            $this->count('products → SKUs', $action);

            foreach ($this->source->table('product_drawings')->where('product_id', $row->id)->orderBy('uploaded_at')->get() as $d) {
                if (SkuDrawing::query()->where('legacy_uuid', $d->id)->exists()) {
                    $this->count('drawings', 'skipped');

                    continue;
                }
                $file = $this->files->store($d->file_url, SkuDrawing::DISK, "sku-drawings/{$sku->id}", "Drawing {$d->file_name} of {$code}");
                if (! $file) {
                    $this->count('drawings', 'skipped');

                    continue;
                }
                $drawing = new SkuDrawing([
                    'revision' => Str::limit(trim($d->revision_number) ?: 'R0', 30, ''), 'file_name' => Str::limit($d->file_name ?: $file['name'], 255, ''),
                    'path' => $file['path'], 'mime_type' => $file['mime'], 'size' => $file['size'], 'uploaded_by_name' => $this->clean($d->last_modified_by ?: $d->uploaded_by),
                ]);
                $drawing->sku_id = $sku->id;
                $drawing->legacy_uuid = $d->id;
                $this->saveWithTimestamps($drawing, $d->uploaded_at, $d->last_modified_at);
                $this->count('drawings', 'created');
            }
        }
    }

    private function loadCompanyMap(): void
    {
        $this->companyMap = SalesCompany::query()->whereNotNull('legacy_uuid')->pluck('id', 'legacy_uuid')->all();
    }

    private function orders(): void
    {
        $factories = Factory::query()->get(['id', 'name'])->mapWithKeys(fn (Factory $f) => [mb_strtolower(trim($f->name)) => $f->id]);
        $skus = Sku::query()->forCurrentCompany()->pluck('id', 'sku')->mapWithKeys(fn ($id, $code) => [mb_strtolower($code) => $id]);

        foreach ($this->source->table('orders')->orderBy('created_at')->get() as $row) {
            $order = Order::query()->where('legacy_uuid', $row->id)->first();
            $action = $order ? 'updated' : 'created';
            $order ??= new Order;
            $salesCompanyId = $this->companyMap[$row->company_id] ?? null;
            $type = strcasecmp((string) $row->order_type, 'Export') === 0 ? 'Export' : 'Domestic';
            $customerId = Customer::query()->forCurrentCompany()
                ->when($salesCompanyId, fn ($q) => $q->where('sales_company_id', $salesCompanyId))
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($row->customer_name))])
                ->orderByRaw('CASE WHEN type = ? THEN 0 ELSE 1 END', [strtolower($type)])->value('id');
            if (! $customerId) {
                $this->warnings[] = "Order {$row->order_no}: customer \"{$row->customer_name}\" not found in Customers; the name is kept on the order.";
            }

            $order->fill([
                'sales_company_id' => $salesCompanyId, 'order_no' => trim($row->order_no), 'order_date' => $row->order_date, 'order_type' => $type,
                'status' => in_array($row->status, Order::STATUSES, true) ? $row->status : 'Pending',
                'released_by' => $this->clean($row->released_by), 'factory_id' => $factories[mb_strtolower(trim((string) $row->factory_name))] ?? null,
                'factory_name' => $this->clean($row->factory_name), 'ready_date' => $row->ready_date, 'customer_id' => $customerId,
                'customer_name' => trim($row->customer_name), 'customer_display_name' => $this->clean($row->customer_display_name),
                'bill_to' => $this->clean($row->bill_to ?? null), 'project_site_name' => $this->clean($row->project_site_name), 'ship_to' => $this->clean($row->ship_to),
                'po_no' => $this->clean($row->po_no), 'po_date' => $row->po_date, 'pi_no' => $this->clean($row->pi_no), 'pi_date' => $row->pi_date,
                'quotation_no' => $this->clean($row->quotation_no), 'quotation_date' => $row->quotation_date,
                'invoice_nos' => $this->json($row->invoice_nos) ?: [], 'comments_from_factory' => $this->clean($row->comments_from_factory),
                'dispatch_date' => $row->dispatch_date, 'lr_no' => $this->clean($row->lr_no), 'pod' => $this->clean($row->pod),
                'lots' => $this->json($row->lots) ?: [], 'packing_list' => $this->json($row->packing_list),
                'export_details' => $this->json($row->export_details ?? null), 'dispatch_summary' => $this->json($row->dispatch_summary ?? null),
            ]);
            $order->released_at = $row->released_at ?? null;
            $order->documents_updated_at = $row->documents_updated_at ?? null;
            $order->legacy_uuid = $row->id;
            $this->saveWithTimestamps($order, $row->created_at, $row->updated_at);
            $this->orderMap[$row->id] = $order->id;
            $this->count('orders', $action);

            // Lines are matched by OrderFlow's item id so dispatch links survive a re-run.
            $keep = [];
            foreach (array_values($this->json($row->items) ?: []) as $position => $item) {
                $key = (string) ($item['id'] ?? "line-{$position}");
                $keep[] = $key;
                $code = trim((string) ($item['productCode'] ?? ''));
                if (! isset($skus[mb_strtolower($code)])) {
                    $this->warnings[] = "Order {$row->order_no}: product {$code} is not in the SKU Master; the line keeps its code and description.";
                }
                $order->items()->updateOrCreate(['line_key' => $key], [
                    'position' => $position, 'sku_id' => $skus[mb_strtolower($code)] ?? null, 'product_code' => $code ?: '—',
                    'description' => $item['description'] ?? null, 'material' => $this->clean($item['material'] ?? null),
                    'quantity' => $item['quantity'] ?? 0, 'unit' => $this->clean($item['unit'] ?? null), 'special_remarks' => $this->clean($item['specialRemarks'] ?? null),
                    'primer_required' => (bool) ($item['primerRequired'] ?? false), 'primer_qty' => $item['primerQty'] ?? null,
                ]);
            }
            $order->items()->whereNotIn('line_key', $keep ?: [''])->delete();

            foreach ($this->source->table('order_comments')->where('order_id', $row->id)->orderBy('created_at')->get() as $c) {
                $comment = OrderComment::query()->where('legacy_uuid', $c->id)->first() ?? new OrderComment;
                $isNew = ! $comment->exists;
                $comment->fill(['user_name' => $c->user_name, 'user_role' => $c->user_role, 'thread' => in_array($c->thread, OrderComment::THREADS, true) ? $c->thread : 'admin_to_factory', 'message' => $c->message]);
                $comment->order_id = $order->id;
                $comment->legacy_uuid = $c->id;
                $this->saveWithTimestamps($comment, $c->created_at, $c->updated_at ?? $c->created_at);
                $this->count('order comments', $isNew ? 'created' : 'updated');
            }

            foreach ($this->source->table('order_documents')->where('order_id', $row->id)->get() as $d) {
                if (OrderDocument::query()->where('legacy_uuid', $d->id)->exists()) {
                    $this->count('order documents', 'skipped');

                    continue;
                }
                $file = $this->files->store($d->file_path, OrderDocument::DISK, "order-documents/{$order->id}", "Document {$d->original_name} of order {$row->order_no}");
                if (! $file) {
                    $this->count('order documents', 'skipped');

                    continue;
                }
                $document = new OrderDocument([
                    'name' => $d->name, 'path' => $file['path'], 'original_name' => $d->original_name, 'mime_type' => $d->mime_type, 'extension' => $d->extension,
                    'size' => $file['size'], 'uploaded_by_name' => $d->uploaded_by_name, 'updated_by_name' => $d->updated_by_name,
                ]);
                $document->order_id = $order->id;
                $document->legacy_uuid = $d->id;
                $this->saveWithTimestamps($document, $d->created_at, $d->updated_at);
                $this->count('order documents', 'created');
            }
        }
    }

    private function dispatches(): void
    {
        foreach ($this->source->table('dispatches')->orderBy('dispatch_no')->get() as $row) {
            if (! isset($this->orderMap[$row->order_id])) {
                $this->warnings[] = "Dispatch #{$row->dispatch_no}: its order was not imported; skipped.";
                $this->count('dispatches', 'skipped');

                continue;
            }
            $dispatch = Dispatch::query()->where('legacy_uuid', $row->id)->first();
            $action = $dispatch ? 'updated' : 'created';
            $dispatch ??= new Dispatch;
            $dispatch->fill([
                'dispatch_no' => $row->dispatch_no, 'order_id' => $this->orderMap[$row->order_id], 'kind' => $row->kind, 'status' => $row->status,
                'is_legacy' => (bool) $row->is_legacy, 'transporter_name' => $row->transporter_name, 'transporter_contact' => $row->transporter_contact,
                'proposed_dispatch_date' => $row->proposed_dispatch_date, 'remarks' => $row->remarks,
                'submitted_by_name' => $row->submitted_by_name, 'submitted_at' => $row->submitted_at,
                'approved_dispatch_date' => $row->approved_dispatch_date, 'approved_by_name' => $row->approved_by_name, 'approved_at' => $row->approved_at,
                'rejected_by_name' => $row->rejected_by_name, 'rejected_at' => $row->rejected_at, 'rejection_reason' => $row->rejection_reason,
                'document_type' => $row->document_type, 'document_number' => $row->document_number, 'document_date' => $row->document_date,
                'other_document_description' => $row->other_document_description, 'eway_bill_no' => $row->eway_bill_no,
                'lr_number' => $row->lr_number, 'lr_date' => $row->lr_date, 'delivered_date' => $row->delivered_date,
                'delivered_recorded_by_name' => $row->delivered_recorded_by_name, 'delivered_recorded_at' => $row->delivered_recorded_at,
            ]);
            $dispatch->legacy_uuid = $row->id;
            $this->saveWithTimestamps($dispatch, $row->created_at, $row->updated_at);
            $this->count('dispatches', $action);

            $lines = OrderItem::query()->where('order_id', $dispatch->order_id)->pluck('id', 'line_key');
            $dispatch->items()->delete();
            foreach ($this->source->table('dispatch_items')->where('dispatch_id', $row->id)->orderBy('id')->get() as $i) {
                $dispatch->items()->create([
                    'order_item_id' => $lines[$i->order_item_id] ?? null, 'line_key' => $i->order_item_id, 'lot_key' => $i->lot_id, 'lot_number' => $i->lot_number,
                    'product_code' => $i->product_code, 'description' => $i->description, 'unit' => $i->unit, 'quantity' => $i->quantity,
                ]);
            }
            $dispatch->events()->delete();
            foreach ($this->source->table('dispatch_events')->where('dispatch_id', $row->id)->orderBy('id')->get() as $e) {
                $dispatch->events()->create(['action' => $e->action, 'description' => $e->description, 'changes' => $this->json($e->changes),
                    'actor_name' => $e->actor_name, 'actor_role' => $e->actor_role, 'created_at' => $e->created_at]);
            }
        }
    }

    private function rawMaterials(): void
    {
        foreach ($this->source->table('raw_material_requests')->orderBy('request_no')->get() as $row) {
            if (! isset($this->orderMap[$row->order_id])) {
                $this->warnings[] = "Raw material request RMR-{$row->request_no}: its order was not imported; skipped.";
                $this->count('raw material requests', 'skipped');

                continue;
            }
            $request = RawMaterialRequest::query()->where('legacy_uuid', $row->id)->first();
            $action = $request ? 'updated' : 'created';
            $request ??= new RawMaterialRequest;
            $request->fill([
                'request_no' => $row->request_no, 'requested_by_name' => $row->requested_by_name, 'entries' => $this->json($row->entries) ?: [],
                'remarks' => $row->remarks, 'status' => $row->status, 'cancelled_at' => $row->cancelled_at,
                'cancelled_by_name' => $row->cancelled_by_name, 'cancellation_reason' => $row->cancellation_reason,
            ]);
            $request->order_id = $this->orderMap[$row->order_id];
            $request->legacy_uuid = $row->id;
            $this->saveWithTimestamps($request, $row->created_at, $row->updated_at);
            $this->count('raw material requests', $action);

            if ($p = $this->source->table('raw_material_orders')->where('request_id', $row->id)->first()) {
                $purchase = $request->purchase()->firstOrNew();
                $purchase->fill([
                    'no_details_required' => (bool) $p->no_details_required, 'expected_arrival_date' => $p->expected_arrival_date,
                    'vendor_name' => $p->vendor_name, 'vendor_contact' => $p->vendor_contact, 'transporter_name' => $p->transporter_name,
                    'transporter_contact' => $p->transporter_contact, 'freight_payment_type' => $p->freight_payment_type,
                    'ordered_by_name' => $p->ordered_by_name, 'ordered_at' => $p->ordered_at, 'updated_by_name' => $p->updated_by_name,
                ]);
                $purchase->legacy_uuid = $p->id;
                $this->saveWithTimestamps($purchase, $p->created_at, $p->updated_at);
            }
            $request->events()->delete();
            foreach ($this->source->table('raw_material_request_events')->where('request_id', $row->id)->orderBy('id')->get() as $e) {
                $request->events()->create(['action' => $e->action, 'description' => $e->description, 'changes' => $this->json($e->changes),
                    'actor_name' => $e->actor_name, 'actor_role' => $e->actor_role, 'created_at' => $e->created_at]);
            }
        }
    }

    /**
     * OrderFlow's audit log (logins, logouts, document changes) becomes read-only
     * ERP activity history. Its users were not imported, so the person is kept by name.
     */
    private function history(): void
    {
        $companyId = Company::current()->id;
        $already = ActivityLog::query()->where('action', 'like', 'orderflow.%')->whereNotNull('metadata')->get(['metadata'])
            ->map(fn (ActivityLog $l) => $l->metadata['legacy_id'] ?? null)->filter()->flip();
        foreach ($this->source->table('audit_log')->orderBy('created_at')->cursor() as $row) {
            if (isset($already[$row->id])) {
                $this->count('activity history', 'skipped');

                continue;
            }
            $details = $this->json($row->session_details) ?: [];
            $label = Str::headline((string) $row->type);
            ActivityLog::query()->forceCreate([
                'company_id' => $companyId, 'actor_id' => null, 'action' => Str::limit('orderflow.'.$row->type, 100, ''),
                'description' => Str::limit(($details['description'] ?? "{$label}: {$row->user_name}").' (OrderFlow)', 250),
                'ip_address' => $row->ip_address, 'user_agent' => Str::limit((string) $row->user_agent, 500, ''),
                'metadata' => ['legacy_id' => $row->id, 'user' => $row->user_name, 'email' => $row->user_email, 'role' => $row->role, 'source' => 'orderflow'],
                'created_at' => $row->created_at,
            ]);
            $this->count('activity history', 'created');
        }
    }

    private function json(?string $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    /** @return array{0: string|null, 1: string|null} */
    private function category(?string $category, ?string $other): array
    {
        $category = $this->clean($category);
        if ($category === null) {
            return [null, null];
        }
        foreach (Customer::CATEGORIES as $known) {
            if (strcasecmp($known, $category) === 0) {
                return [$known, $known === 'Other' ? $this->clean($other) : null];
            }
        }

        return ['Other', $category];
    }

    private function clean(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' || in_array(strtoupper($value), ['NA', 'N/A', '-'], true) ? null : $value;
    }

    private function saveWithTimestamps(Model $model, ?string $createdAt, ?string $updatedAt): void
    {
        if (! $model->exists && $createdAt) {
            $model->created_at = Carbon::parse($createdAt);
        }
        if ($updatedAt) {
            $model->updated_at = Carbon::parse($updatedAt);
        }
        // Keep OrderFlow's dates when both are known; otherwise let Laravel fill them.
        $model->timestamps = ! ($model->created_at && $model->updated_at);
        $model->save();
        $model->timestamps = true;
    }

    private function count(string $entity, string $action): void
    {
        $this->stats[$entity] ??= ['created' => 0, 'updated' => 0, 'linked' => 0, 'skipped' => 0];
        $this->stats[$entity][$action]++;
    }

    public function filesWritten(): int
    {
        return $this->files->count();
    }
}
