/**
 * Data shapes used by the packing list and PDF code ported from OrderFlow.
 * The packing list, lots and export details are stored in this shape on the
 * order; `adapter.ts` builds the order/company/customer views from ERP data.
 */

export interface Company {
    id: string;
    name: string;
    prefix: string;
    gstNo?: string;
    address?: string;
    email?: string;
    phone?: string;
    /** A data: URL, so jsPDF can draw it without a network request. */
    logoUrl?: string;
    active: boolean;
}

export interface Customer {
    id: string;
    name: string;
    address: string;
    phone?: string;
    email?: string;
    gstNo?: string;
    vatNo?: string;
    panNo?: string;
    stateCode?: string;
    state?: string;
    city?: string;
    contactPerson?: string;
    type?: 'Domestic' | 'Export';
    country?: string;
}

export interface OrderItem {
    id: string;
    productCode: string;
    description: string;
    material: string;
    quantity: number;
    unit: string;
    specialRemarks?: string;
    primerRequired: boolean;
    primerQty?: number;
}

export interface PackingItem {
    itemId: string;
    productCode: string;
    numberOfBoxes: number;
    piecesPerBox: number;
    boxLength: number;
    boxBreadth: number;
    boxHeight: number;
    netWeightPerBox: number;
    grossWeightPerBox: number;
}

export interface PackingBoxContent {
    itemId: string; // OrderItem.id (line key), or `primer:<line key>` for primer rows
    productCode: string;
    description: string;
    quantity: number;
    unit: string;
    isPrimer: boolean;
    netWeight?: number; // kg
    grossWeight?: number; // kg
}

export interface PackingBox {
    id: string;
    boxNumber: number;
    length: number; // cm
    breadth: number;
    height: number;
    netWeight: number; // kg (legacy box-level)
    grossWeight: number;
    contents: PackingBoxContent[];
}

export interface Pallet {
    id: string;
    length: number;
    breadth: number;
    height: number;
    emptyWeight: number;
    boxIds: string[];
    boxCount: number;
}

export interface PackingList {
    id: string;
    companyId?: string;
    orderId: string;
    items: PackingItem[];
    boxes?: PackingBox[];
    pallets: Pallet[];
    usePallets: boolean;
    createdAt: string;
    updatedAt?: string;
}

export interface DispatchLot {
    id: string;
    companyId?: string;
    lotNumber: number;
    items: { itemId: string; quantity: number }[];
    dispatchDate?: string;
    actualDispatchDate?: string;
    status: string;
    invoiceNo?: string;
    challanNo?: string;
    remarks?: string;
    packingList?: PackingList;
}

export interface ExportInvoiceRef {
    invoiceNo: string;
    invoiceDate: string;
}

export interface ExportPackingDetails {
    invoiceNo: string;
    invoiceDate: string;
    exportLicenseNo: string;
    consignee: string;
    buyer: string;
    buyerTaxDetails: string;
    countryOfOrigin: string;
    countryOfFinalDestination: string;
    portOfLoading: string;
    portOfDischarge: string;
    preCarriageBy: string;
    placeOfReceipt: string;
    vesselFlightNo: string;
    finalDestination: string;
    deliveryTerms: string;
    packageKind: string;
    jurisdiction: string;
    hsnCodes: Record<string, string>;
    lotInvoices?: Record<string, ExportInvoiceRef>;
}

export interface Order {
    id: string;
    companyId?: string;
    orderNo: string;
    orderDate: string;
    releasedBy: string;
    factoryId: string;
    factoryName?: string;
    orderType: 'Domestic' | 'Export';
    status: string;
    readyDate?: string;
    items: OrderItem[];
    lots: DispatchLot[];
    customerName: string;
    customerDisplayName?: string;
    billTo?: string;
    projectSiteName?: string;
    shipTo?: string;
    poNo?: string;
    poDate?: string;
    piNo?: string;
    piDate?: string;
    invoiceNos: string[];
    quotationNo?: string;
    quotationDate?: string;
    packingList?: PackingList;
    exportDetails?: ExportPackingDetails;
    updatedAt?: string;
}
