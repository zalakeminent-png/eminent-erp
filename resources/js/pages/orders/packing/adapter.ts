import type { Lot, OrderDetails } from '../types';
import type { Company, Customer, DispatchLot, ExportPackingDetails, Order, PackingList } from './legacyTypes';

/** The order in the shape the ported packing/PDF code expects. */
export function toLegacyOrder(o: OrderDetails): Order {
    return {
        id: String(o.id),
        companyId: o.sales_company ? String(o.sales_company.id) : undefined,
        orderNo: o.order_no,
        orderDate: o.order_date ?? '',
        releasedBy: o.released_by ?? '',
        factoryId: o.factory_id ? String(o.factory_id) : '',
        factoryName: o.factory_name ?? undefined,
        orderType: o.order_type,
        status: o.status,
        readyDate: o.ready_date ?? undefined,
        items: o.items.map((i) => ({
            id: i.line_key, productCode: i.product_code, description: i.description ?? '', material: i.material ?? '',
            quantity: Number(i.quantity), unit: i.unit ?? '', specialRemarks: i.special_remarks ?? undefined,
            primerRequired: i.primer_required, primerQty: i.primer_qty !== null ? Number(i.primer_qty) : undefined,
        })),
        lots: (o.lots ?? []).map(toLegacyLot),
        customerName: o.customer?.name ?? o.customer_name,
        customerDisplayName: o.customer_name,
        billTo: o.bill_to ?? undefined,
        projectSiteName: o.project_site_name ?? undefined,
        shipTo: o.ship_to ?? undefined,
        poNo: o.po_no ?? undefined,
        poDate: o.po_date ?? undefined,
        piNo: o.pi_no ?? undefined,
        piDate: o.pi_date ?? undefined,
        invoiceNos: o.invoice_nos.map((i) => (typeof i === 'string' ? i : i.invoiceNo ?? '')).filter(Boolean),
        quotationNo: o.quotation_no ?? undefined,
        quotationDate: o.quotation_date ?? undefined,
        packingList: (o.packing_list as PackingList | null) ?? undefined,
        exportDetails: (o.export_details as unknown as ExportPackingDetails | null) ?? undefined,
        updatedAt: o.updated_at ?? undefined,
    };
}

export function toLegacyLot(lot: Lot): DispatchLot {
    return {
        id: lot.id, lotNumber: lot.lotNumber, items: lot.items, status: lot.status ?? 'Pending',
        actualDispatchDate: (lot as Lot & { actualDispatchDate?: string }).actualDispatchDate ?? lot.shippedDate,
        packingList: (lot as Lot & { packingList?: PackingList }).packingList,
    };
}

export function toLegacyCustomer(o: OrderDetails): Customer[] {
    const c = o.customer;
    if (!c) return [];
    return [{
        id: String(c.id), name: c.name, address: c.address ?? '', phone: c.phone ?? undefined, email: c.email ?? undefined, gstNo: c.gstin ?? undefined,
        vatNo: c.vat_no ?? undefined, panNo: c.pan ?? undefined, stateCode: c.state_code ?? undefined, state: c.state ?? undefined, city: c.city ?? undefined,
        contactPerson: c.contact_person ?? undefined, type: c.type === 'export' ? 'Export' : 'Domestic', country: c.country ?? undefined,
    }];
}

/** Earlier export orders of the same company, as orders with only their export details. */
export function toHistoryOrders(o: OrderDetails): Order[] {
    return (o.export_history ?? []).map((h) => ({
        id: String(h.id), companyId: o.sales_company ? String(o.sales_company.id) : undefined, orderNo: '', orderDate: h.order_date ?? '', releasedBy: '',
        factoryId: '', orderType: 'Export', status: '', items: [], lots: [], customerName: '', invoiceNos: [],
        exportDetails: h.export_details as unknown as ExportPackingDetails, updatedAt: h.updated_at ?? undefined,
    }));
}

/** The selling company with its logo loaded as a data: URL (jsPDF cannot fetch URLs). */
export async function loadLegacyCompany(o: OrderDetails): Promise<Company | undefined> {
    const c = o.sales_company;
    if (!c) return undefined;
    let logoUrl: string | undefined;
    if (c.logo_url) {
        try {
            const blob = await (await fetch(c.logo_url, { credentials: 'same-origin' })).blob();
            logoUrl = await new Promise<string>((resolve, reject) => {
                const reader = new FileReader();
                reader.onload = () => resolve(String(reader.result));
                reader.onerror = reject;
                reader.readAsDataURL(blob);
            });
        } catch {
            logoUrl = undefined; // print without the logo rather than fail
        }
    }
    return { id: String(c.id), name: c.name, prefix: c.prefix, gstNo: c.gstin ?? undefined, address: c.address ?? undefined, email: c.email ?? undefined, phone: c.phone ?? undefined, logoUrl, active: true };
}
