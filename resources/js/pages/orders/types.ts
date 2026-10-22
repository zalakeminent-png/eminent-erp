import type { SalesCompanyRef } from '@/pages/sales/types';

export interface OrderSummary {
    id: number;
    order_no: string;
    order_date: string | null;
    order_type: 'Domestic' | 'Export';
    status: string;
    customer_name: string;
    project_site_name: string | null;
    po_no: string | null;
    pi_no: string | null;
    factory_name: string | null;
    ready_date: string | null;
    released_by: string | null;
    sales_company: SalesCompanyRef | null;
    items_count: number | null;
    is_imported: boolean;
}

export interface OrderItem {
    id: number;
    line_key: string;
    sku_id: number | null;
    product_code: string;
    description: string | null;
    material: string | null;
    quantity: string;
    unit: string | null;
    special_remarks: string | null;
    primer_required: boolean;
    primer_qty: string | null;
    sku: { id: number; sku: string; product_name: string; image_url: string | null } | null;
}

export interface Lot {
    id: string;
    lotNumber: number;
    status?: string;
    items: { itemId: string; quantity: number }[];
    shippedDate?: string;
    actualDispatchDate?: string;
    packingList?: PackingList;
}

export interface PackingBox {
    id: string;
    boxNumber: number;
    length?: number;
    breadth?: number;
    height?: number;
    netWeight?: number;
    grossWeight?: number;
    contents: { itemId: string; productCode: string; description?: string; quantity: number; unit?: string; isPrimer?: boolean; netWeight?: number; grossWeight?: number }[];
}

export interface PackingList {
    id?: string;
    boxes?: PackingBox[];
    createdAt?: string;
}

export interface TimelineEvent {
    id: number;
    action: string;
    description: string;
    actor_name: string;
    actor_role: string | null;
    created_at: string | null;
}

export interface Dispatch {
    id: number;
    dispatch_no: number;
    kind: string;
    status: string;
    is_legacy: boolean;
    order: { id: number; order_no: string; customer_name: string } | null;
    transporter_name: string | null;
    transporter_contact: string | null;
    proposed_dispatch_date: string | null;
    approved_dispatch_date: string | null;
    remarks: string | null;
    submitted_by_name: string | null;
    approved_by_name: string | null;
    rejected_by_name: string | null;
    rejection_reason: string | null;
    document_type: string | null;
    document_number: string | null;
    document_date: string | null;
    other_document_description: string | null;
    eway_bill_no: string | null;
    lr_number: string | null;
    lr_date: string | null;
    delivered_date: string | null;
    items: { id: number; line_key: string; lot_key: string | null; lot_number: number | null; product_code: string; description: string | null; unit: string | null; quantity: string }[];
    events?: TimelineEvent[];
}

export interface RawMaterialRequest {
    id: number;
    number: string;
    requested_by: number | null;
    status: string;
    entries: { id: string; material: string; specification?: string; quantity: number; unit: string }[];
    remarks: string | null;
    requested_by_name: string;
    created_at: string | null;
    cancelled_by_name: string | null;
    cancellation_reason: string | null;
    order: { id: number; order_no: string; customer_name: string } | null;
    purchase: {
        no_details_required: boolean; expected_arrival_date: string | null; vendor_name: string | null; vendor_contact: string | null;
        transporter_name: string | null; transporter_contact: string | null; freight_payment_type: string | null; ordered_by_name: string | null;
    } | null;
    events?: TimelineEvent[];
}

export interface OrderDetails extends OrderSummary {
    released_at: string | null;
    customer: {
        id: number; name: string; type: string; gstin: string | null; pan: string | null; state: string | null; state_code: string | null; city: string | null;
        country: string | null; address: string | null; contact_person: string | null; phone: string | null; email: string | null; vat_no: string | null;
    } | null;
    export_history?: { id: number; order_date: string | null; updated_at: string | null; export_details: Record<string, unknown> }[];
    customer_id: number | null;
    factory_id: number | null;
    can: { update: boolean; production: boolean; delete: boolean; comment: boolean; packing?: boolean; dispatch_create?: boolean; dispatch_approve?: boolean; rmr_create?: boolean; rmr_order?: boolean; rmr_cancel?: boolean };
    sales_company: (SalesCompanyRef & { gstin: string | null; address: string | null; email: string | null; phone: string | null; logo_url: string | null }) | null;
    bill_to: string | null;
    ship_to: string | null;
    po_date: string | null;
    pi_date: string | null;
    quotation_no: string | null;
    quotation_date: string | null;
    invoice_nos: (string | { invoiceNo?: string; invoiceDate?: string })[];
    comments_from_factory: string | null;
    dispatch_date: string | null;
    lr_no: string | null;
    pod: string | null;
    items: OrderItem[];
    lots: Lot[];
    packing_list: PackingList | null;
    export_details: Record<string, unknown> | null;
    dispatch_summary: { items?: Record<string, number>; lots?: Record<string, unknown> } | null;
    comments: { id: number; user_name: string; user_role: string | null; thread: string; message: string; created_at: string | null }[];
    documents: { id: number; name: string; original_name: string; mime_type: string | null; size: number | null; uploaded_by_name: string | null; updated_by_name: string | null; uploaded_at: string | null; updated_at: string | null }[] | null;
    dispatches: Dispatch[] | null;
    raw_material_requests: RawMaterialRequest[] | null;
    updated_at: string | null;
}

export type Tone = 'neutral' | 'success' | 'warning' | 'danger' | 'info' | 'brand';

export function statusTone(status: string): Tone {
    switch (status) {
        case 'Released': case 'Pending Approval': case 'Pending': return 'info';
        case 'In Production': case 'In Process': case 'Ordered': return 'brand';
        case 'Ready for Dispatch': case 'Partially Dispatched': return 'warning';
        case 'Fully Dispatched': case 'Completed': case 'Approved': case 'Delivered': case 'Received': return 'success';
        case 'Cancelled': case 'Hold': case 'Delayed': case 'Rejected': return 'danger';
        default: return 'neutral';
    }
}

/** "2026-06-26" → "26 Jun 2026" */
export function formatDate(value: string | null | undefined): string {
    if (!value) return '—';
    const d = new Date(value.length === 10 ? `${value}T00:00:00` : value);
    return Number.isNaN(d.getTime()) ? value : d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
}

export function formatDateTime(value: string | null | undefined): string {
    if (!value) return '—';
    const d = new Date(value);
    return Number.isNaN(d.getTime()) ? value : d.toLocaleString('en-GB', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

/** "1500.000" → "1,500" */
export function formatNumber(value: string | number | null | undefined): string {
    if (value === null || value === undefined || value === '') return '—';
    const n = Number(value);
    return Number.isNaN(n) ? String(value) : n.toLocaleString('en-IN', { maximumFractionDigits: 3 });
}
