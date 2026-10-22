export interface SalesCompanyRef {
    id: number;
    name: string;
    prefix: string;
}

export interface SalesCompany extends SalesCompanyRef {
    gstin: string | null;
    address: string | null;
    email: string | null;
    phone: string | null;
    logo_url: string | null;
    is_active: boolean;
    customers_count: number | null;
}

export type CustomerType = 'domestic' | 'export';

export type CustomerField = 'name' | 'gstin' | 'country' | 'address' | 'contact_person' | 'phone' | 'email';

export interface Customer {
    id: number;
    type: CustomerType;
    name: string;
    gstin: string | null;
    pan: string | null;
    vat_no: string | null;
    state_code: string | null;
    state: string | null;
    city: string | null;
    country: string | null;
    address: string | null;
    contact_person: string | null;
    phone: string | null;
    email: string | null;
    payment_terms: string | null;
    category: string | null;
    category_other: string | null;
    is_active: boolean;
    sales_company_id: number | null;
    sales_company: SalesCompanyRef | null;
    missing_fields: CustomerField[];
    created_at: string | null;
}

export interface CustomerDocument {
    id: number;
    type: string;
    label: string | null;
    file_name: string;
    mime_type: string | null;
    size: number | null;
    uploaded_by: string | null;
    uploaded_at: string | null;
}

export interface CustomerDetails extends Customer {
    created_by: string | null;
    updated_by: string | null;
    updated_at: string | null;
    documents: CustomerDocument[] | null;
}

export const CUSTOMER_TYPES: Record<CustomerType, string> = { domestic: 'Domestic', export: 'Export' };

export const FIELD_LABELS: Record<CustomerField, string> = {
    name: 'Company name',
    gstin: 'GST number',
    country: 'Country',
    address: 'Registered (Bill To) address',
    contact_person: 'Contact person',
    phone: 'Phone',
    email: 'Email',
};

export const REQUIRED_FIELDS: Record<CustomerType, CustomerField[]> = {
    domestic: ['name', 'gstin', 'address', 'contact_person', 'phone', 'email'],
    export: ['name', 'country', 'address', 'contact_person', 'phone', 'email'],
};

export const CATEGORIES = [
    'Limited Company', 'Private Limited Company', 'Partnership Firm', 'Proprietorship Firm', 'LLP',
    'Government Department', 'PSU', 'Trust / NGO', 'Other',
];

export const DOCUMENT_TYPES = ['GST Certificate', 'PAN Card', 'TAN Certificate', 'Company Registration', 'VAT Certificate', 'Import Export License', 'Other'];

/** GSTIN state codes (first two digits). Mirrors App\Support\Gst. */
export const GST_STATES: Record<string, string> = {
    '01': 'Jammu and Kashmir', '02': 'Himachal Pradesh', '03': 'Punjab', '04': 'Chandigarh', '05': 'Uttarakhand', '06': 'Haryana',
    '07': 'Delhi', '08': 'Rajasthan', '09': 'Uttar Pradesh', '10': 'Bihar', '11': 'Sikkim', '12': 'Arunachal Pradesh', '13': 'Nagaland',
    '14': 'Manipur', '15': 'Mizoram', '16': 'Tripura', '17': 'Meghalaya', '18': 'Assam', '19': 'West Bengal', '20': 'Jharkhand',
    '21': 'Odisha', '22': 'Chhattisgarh', '23': 'Madhya Pradesh', '24': 'Gujarat', '26': 'Dadra and Nagar Haveli and Daman and Diu',
    '27': 'Maharashtra', '29': 'Karnataka', '30': 'Goa', '31': 'Lakshadweep', '32': 'Kerala', '33': 'Tamil Nadu', '34': 'Puducherry',
    '35': 'Andaman and Nicobar Islands', '36': 'Telangana', '37': 'Andhra Pradesh', '38': 'Ladakh', '97': 'Other Territory', '99': 'Other Country',
};

const GSTIN_PATTERN = /^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][0-9A-Z]Z[0-9A-Z]$/;

/** PAN and state from a valid GSTIN, or null. */
export function deriveFromGst(gstin: string): { pan: string; stateCode: string; state: string } | null {
    const value = gstin.trim().toUpperCase();
    if (!GSTIN_PATTERN.test(value) || !GST_STATES[value.slice(0, 2)]) return null;
    return { pan: value.slice(2, 12), stateCode: value.slice(0, 2), state: GST_STATES[value.slice(0, 2)] };
}

export function formatBytes(size: number | null): string {
    if (!size) return '';
    if (size < 1024 * 1024) return `${Math.max(1, Math.round(size / 1024))} KB`;
    return `${(size / 1024 / 1024).toFixed(1)} MB`;
}
