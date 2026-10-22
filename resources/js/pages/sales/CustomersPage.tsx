import { useState, type FormEvent } from 'react';
import { Download, Eye, FileText, Pencil, Plus, Power, Upload, UserRound } from 'lucide-react';
import { useAuth } from '@/auth/AuthContext';
import { useApi, useDebouncedValue } from '@/hooks/useApi';
import { Card } from '@/components/ui/Card';
import { Alert, Badge, EmptyState, PageHeader, StatusBadge } from '@/components/ui/Feedback';
import { Button } from '@/components/ui/Button';
import { ConfirmDialog, Modal } from '@/components/ui/Modal';
import { Pagination, SortableTh, Table, Td, Th } from '@/components/ui/Table';
import { LoadingBlock } from '@/components/ui/Spinner';
import { SelectInput, TextInput, TextareaInput } from '@/components/ui/Form';
import { useToast } from '@/components/ui/Toast';
import { api, errorMessage, fieldErrors } from '@/lib/api';
import { downloadFile } from '@/lib/download';
import { COUNTRIES } from '@/lib/countries';
import { cx } from '@/lib/format';
import type { PaginationMeta } from '@/types';
import { SearchInput, filterInputClass, useListParams } from '@/pages/structure/components/ListControls';
import { DeleteButton, ExportButton, HeaderActions, ImportDialog, StockFilters } from '@/pages/stock/components';
import {
    CATEGORIES, CUSTOMER_TYPES, DOCUMENT_TYPES, FIELD_LABELS, REQUIRED_FIELDS, deriveFromGst, formatBytes,
    type Customer, type CustomerDetails, type CustomerField, type CustomerType, type SalesCompanyRef,
} from './types';

interface CustomerList {
    data: Customer[];
    meta: PaginationMeta;
}

function useSalesCompanyOptions() {
    return useApi<{ data: SalesCompanyRef[] }>('/sales-companies/options');
}

export default function CustomersPage() {
    const { can } = useAuth();
    const toast = useToast();
    const list = useListParams({ sort: 'name' });
    const [search, setSearch] = useState(list.get('search'));
    const debounced = useDebouncedValue(search);
    const params = { search: debounced, type: list.get('type'), sales_company_id: list.get('sales_company_id'), status: list.get('status'), sort: list.sort, direction: list.direction };
    const { data, loading, error, reload } = useApi<CustomerList>('/customers', { ...params, page: list.page, per_page: 25 });
    const companies = useSalesCompanyOptions();
    const [editing, setEditing] = useState<Customer | 'new' | null>(null);
    const [viewing, setViewing] = useState<Customer | null>(null);
    const [statusTarget, setStatusTarget] = useState<Customer | null>(null);
    const [importing, setImporting] = useState(false);
    const [busy, setBusy] = useState(false);

    const changeStatus = async () => {
        if (!statusTarget) return;
        setBusy(true);
        try {
            const { data: res } = await api.patch<{ message: string }>(`/customers/${statusTarget.id}/status`, { is_active: !statusTarget.is_active });
            toast.success(res.message);
            reload();
        } catch (err) {
            toast.error(errorMessage(err));
        } finally {
            setBusy(false);
            setStatusTarget(null);
        }
    };

    return (
        <>
            <PageHeader title="Customers" description="Domestic customers are identified by GSTIN (PAN and state are filled in from it); export customers by name and country."
                actions={
                    <HeaderActions>
                        {can('customers.export') && <ExportButton url="/customers" params={params} name="customers" />}
                        {can('customers.import') && <Button variant="secondary" icon={<Upload className="h-4 w-4" />} onClick={() => setImporting(true)}>Import</Button>}
                        {can('customers.create') && <Button icon={<Plus className="h-4 w-4" />} onClick={() => setEditing('new')}>Add customer</Button>}
                    </HeaderActions>
                } />
            <Card>
                <StockFilters>
                    <SearchInput value={search} onChange={(v) => { setSearch(v); list.update({ search: v }); }} placeholder="Search name, GSTIN, city or contact" />
                    <select aria-label="Filter by selling company" value={list.get('sales_company_id')} onChange={(e) => list.update({ sales_company_id: e.target.value })} className={filterInputClass}>
                        <option value="">All selling companies</option>
                        {companies.data?.data.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                    </select>
                    <select aria-label="Filter by type" value={list.get('type')} onChange={(e) => list.update({ type: e.target.value })} className={filterInputClass}>
                        <option value="">Domestic and export</option>
                        <option value="domestic">Domestic</option>
                        <option value="export">Export</option>
                    </select>
                    <select aria-label="Filter by status" value={list.get('status')} onChange={(e) => list.update({ status: e.target.value })} className={filterInputClass}>
                        <option value="">All statuses</option>
                        <option value="active">Active</option>
                        <option value="inactive">Inactive</option>
                    </select>
                </StockFilters>
                {error ? <div className="p-4"><Alert tone="danger">{error}</Alert></div> : loading && !data ? <LoadingBlock /> : data && data.data.length === 0 ? (
                    <EmptyState icon={<UserRound className="h-6 w-6" />} title={list.hasFilters ? 'No customers match your filters' : 'No customers yet'}
                        description={list.hasFilters ? undefined : 'Add customers one by one or import them from a CSV file.'} />
                ) : data ? (
                    <div className={loading ? 'opacity-60' : undefined}>
                        <Table>
                            <thead>
                                <tr>
                                    <SortableTh label="Customer" field="name" sort={list.sort} direction={list.direction} onSort={list.onSort} />
                                    <Th className="hidden md:table-cell">Selling company</Th>
                                    <Th className="hidden lg:table-cell">GSTIN / Country</Th>
                                    <SortableTh label="City / State" field="state" sort={list.sort} direction={list.direction} onSort={list.onSort} className="hidden sm:table-cell" />
                                    <Th className="hidden xl:table-cell">Contact</Th>
                                    <Th>Status</Th>
                                    <Th className="text-right"><span className="sr-only">Actions</span></Th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 bg-white">
                                {data.data.map((c) => (
                                    <tr key={c.id} className="hover:bg-slate-50">
                                        <Td className="min-w-[14rem]">
                                            <div className="font-medium text-slate-900">{c.name}</div>
                                            <div className="mt-0.5 flex flex-wrap gap-1">
                                                <Badge tone={c.type === 'export' ? 'info' : 'neutral'}>{CUSTOMER_TYPES[c.type]}</Badge>
                                                {c.missing_fields.length > 0 && <Badge tone="warning">Incomplete</Badge>}
                                            </div>
                                        </Td>
                                        <Td className="hidden md:table-cell">{c.sales_company ? <span title={c.sales_company.name}>{c.sales_company.prefix}</span> : '—'}</Td>
                                        <Td className="hidden font-mono text-xs lg:table-cell">{c.type === 'export' ? <span className="font-sans text-sm">{c.country ?? '—'}</span> : c.gstin ?? '—'}</Td>
                                        <Td className="hidden sm:table-cell">{[c.city, c.type === 'export' ? null : c.state].filter(Boolean).join(', ') || '—'}</Td>
                                        <Td className="hidden text-xs xl:table-cell">{c.contact_person ?? '—'}{c.phone ? <div className="text-slate-500">{c.phone}</div> : null}</Td>
                                        <Td><StatusBadge active={c.is_active} /></Td>
                                        <Td className="whitespace-nowrap text-right">
                                            <Button variant="ghost" size="sm" aria-label={`View ${c.name}`} icon={<Eye className="h-4 w-4" />} onClick={() => setViewing(c)} />
                                            {can('customers.update') && <Button variant="ghost" size="sm" aria-label={`Edit ${c.name}`} icon={<Pencil className="h-4 w-4" />} onClick={() => setEditing(c)} />}
                                            {can('customers.delete') && (
                                                <DeleteButton url={`/customers/${c.id}`} label={c.name} onDeleted={reload}
                                                    message={<>Permanently delete <strong>{c.name}</strong> and its documents? To keep its history, deactivate it instead.</>} />
                                            )}
                                            {can(c.is_active ? 'customers.deactivate' : 'customers.update') && (
                                                <Button variant="ghost" size="sm" aria-label={`${c.is_active ? 'Deactivate' : 'Activate'} ${c.name}`} onClick={() => setStatusTarget(c)}
                                                    icon={<Power className={`h-4 w-4 ${c.is_active ? 'text-red-500' : 'text-emerald-600'}`} />} />
                                            )}
                                        </Td>
                                    </tr>
                                ))}
                            </tbody>
                        </Table>
                        <Pagination meta={data.meta} onPage={(p) => list.update({ page: String(p) })} />
                    </div>
                ) : null}
            </Card>

            {editing && <CustomerForm customer={editing === 'new' ? null : editing} companies={companies.data?.data ?? []}
                onClose={() => setEditing(null)} onSaved={() => { setEditing(null); reload(); }} />}
            {viewing && <CustomerView customer={viewing} onClose={() => setViewing(null)} onEdit={can('customers.update') ? () => { setEditing(viewing); setViewing(null); } : undefined} />}
            {importing && <CustomerImport companies={companies.data?.data ?? []} onClose={() => setImporting(false)} onImported={reload} />}
            {statusTarget && (
                <ConfirmDialog open loading={busy} tone={statusTarget.is_active ? 'danger' : 'primary'} confirmLabel={statusTarget.is_active ? 'Deactivate' : 'Activate'}
                    title={`${statusTarget.is_active ? 'Deactivate' : 'Activate'} customer`} onCancel={() => setStatusTarget(null)} onConfirm={changeStatus}
                    message={statusTarget.is_active
                        ? <>Deactivate <strong>{statusTarget.name}</strong>? Its history is kept, but it can no longer be chosen for new orders.</>
                        : <>Activate <strong>{statusTarget.name}</strong> so it can be used again?</>} />
            )}
        </>
    );
}

function CustomerImport({ companies, onClose, onImported }: { companies: SalesCompanyRef[]; onClose: () => void; onImported: () => void }) {
    const [type, setType] = useState<CustomerType>('domestic');
    const [companyId, setCompanyId] = useState(companies.length === 1 ? String(companies[0].id) : '');
    const columns = type === 'domestic'
        ? 'Company Name*, GST Number*, Registered (Bill To) Address*, Contact Person*, Phone*, Email*, City, Payment Terms, Category'
        : 'Company Name*, Country*, Registered (Bill To) Address*, Contact Person*, Phone*, Email*, City, VAT / Tax ID, Payment Terms, Category';
    return (
        <ImportDialog title="Import customers" endpoint="/customers/import" templateUrl="/customers/template" templateParams={{ type }} columns={columns}
            fields={{ type, sales_company_id: companyId }} ready={companyId !== ''} onClose={onClose} onImported={onImported}
            options={
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <SelectInput label="Selling company" required value={companyId} onChange={(e) => setCompanyId(e.target.value)}>
                        <option value="">Choose…</option>
                        {companies.map((c) => <option key={c.id} value={c.id}>{c.name} ({c.prefix})</option>)}
                    </SelectInput>
                    <SelectInput label="Customer type" required value={type} onChange={(e) => setType(e.target.value as CustomerType)}>
                        <option value="domestic">Domestic (GST)</option>
                        <option value="export">Export</option>
                    </SelectInput>
                </div>
            } />
    );
}

type FormState = Record<CustomerField | 'city' | 'vat_no' | 'payment_terms' | 'category' | 'category_other' | 'sales_company_id', string> & { type: CustomerType };

function CustomerForm({ customer, companies, onClose, onSaved }: { customer: Customer | null; companies: SalesCompanyRef[]; onClose: () => void; onSaved: () => void }) {
    const toast = useToast();
    const [form, setForm] = useState<FormState>({
        type: customer?.type ?? 'domestic',
        sales_company_id: customer?.sales_company_id ? String(customer.sales_company_id) : companies.length === 1 ? String(companies[0].id) : '',
        name: customer?.name ?? '', gstin: customer?.gstin ?? '', country: customer?.country && customer.type === 'export' ? customer.country : '',
        address: customer?.address ?? '', contact_person: customer?.contact_person ?? '', phone: customer?.phone ?? '', email: customer?.email ?? '',
        city: customer?.city ?? '', vat_no: customer?.vat_no ?? '', payment_terms: customer?.payment_terms ?? '',
        category: customer?.category ?? '', category_other: customer?.category_other ?? '',
    });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const set = (k: keyof FormState, v: string) => setForm((f) => ({ ...f, [k]: v }));
    const derived = form.type === 'domestic' ? deriveFromGst(form.gstin) : null;
    // A customer's current (possibly inactive) company stays selectable.
    const companyOptions = customer?.sales_company && !companies.some((c) => c.id === customer.sales_company?.id) ? [...companies, customer.sales_company] : companies;

    const submit = async (e?: FormEvent) => {
        e?.preventDefault();
        const client: Record<string, string> = {};
        if (!form.sales_company_id) client.sales_company_id = 'Choose the selling company.';
        for (const f of REQUIRED_FIELDS[form.type]) {
            if (!form[f].trim()) client[f] = `${FIELD_LABELS[f]} is required.`;
        }
        if (form.type === 'domestic' && form.gstin && !derived) client.gstin = 'Enter a valid 15-character GSTIN, e.g. 24ABCDE1234F1Z5.';
        if (form.category === 'Other' && !form.category_other.trim()) client.category_other = 'Describe the category.';
        setErrors(client);
        if (Object.keys(client).length) return;
        setSaving(true);
        try {
            const { data } = customer ? await api.put<{ message: string }>(`/customers/${customer.id}`, form) : await api.post<{ message: string }>('/customers', form);
            toast.success(data.message);
            onSaved();
        } catch (err) {
            const fe = fieldErrors(err);
            setErrors(fe);
            if (!Object.keys(fe).length) toast.error(errorMessage(err));
        } finally {
            setSaving(false);
        }
    };

    const required = (f: CustomerField) => REQUIRED_FIELDS[form.type].includes(f);

    return (
        <Modal open size="lg" title={customer ? `Edit ${customer.name}` : 'Add customer'} onClose={onClose}
            footer={<><Button variant="secondary" onClick={onClose}>Cancel</Button><Button loading={saving} onClick={() => submit()}>{customer ? 'Save changes' : 'Create customer'}</Button></>}>
            <form onSubmit={submit} noValidate className="space-y-5">
                {customer && customer.missing_fields.length > 0 && (
                    <Alert tone="warning">Complete the missing details before saving: {customer.missing_fields.map((f) => FIELD_LABELS[f]).join(', ')}.</Alert>
                )}
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <span className="mb-1.5 block text-sm font-medium text-slate-700">Customer type<span className="ml-0.5 text-red-500" aria-hidden="true">*</span></span>
                        <div role="radiogroup" aria-label="Customer type" className="inline-flex rounded-md border border-slate-300 p-0.5">
                            {(Object.keys(CUSTOMER_TYPES) as CustomerType[]).map((t) => (
                                <button key={t} type="button" role="radio" aria-checked={form.type === t} onClick={() => set('type', t)}
                                    className={cx('rounded px-4 py-1.5 text-sm font-medium', form.type === t ? 'bg-brand-600 text-white' : 'text-slate-600 hover:bg-slate-100')}>
                                    {CUSTOMER_TYPES[t]}
                                </button>
                            ))}
                        </div>
                    </div>
                    <SelectInput label="Selling company" required value={form.sales_company_id} onChange={(e) => set('sales_company_id', e.target.value)} error={errors.sales_company_id}>
                        <option value="">Choose…</option>
                        {companyOptions.map((c) => <option key={c.id} value={c.id}>{c.name} ({c.prefix})</option>)}
                    </SelectInput>
                </div>

                <fieldset className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <legend className="mb-2 text-sm font-semibold text-slate-900">Required details</legend>
                    <TextInput label={FIELD_LABELS.name} required wrapperClassName="sm:col-span-2" value={form.name} onChange={(e) => set('name', e.target.value)} error={errors.name} maxLength={255} autoFocus />
                    {form.type === 'domestic' ? (
                        <TextInput label={FIELD_LABELS.gstin} required value={form.gstin} maxLength={15} className="font-mono uppercase tracking-wider" placeholder="24ABCDE1234F1Z5"
                            onChange={(e) => set('gstin', e.target.value.toUpperCase().replace(/[^A-Z0-9]/g, ''))} error={errors.gstin}
                            hint={derived ? <>PAN <span className="font-mono">{derived.pan}</span> · State <b>{derived.state}</b> ({derived.stateCode})</> : 'PAN and state are filled in from a valid GSTIN.'} />
                    ) : (
                        <TextInput label={FIELD_LABELS.country} required value={form.country} list="customer-countries" placeholder="Start typing, e.g. Oman"
                            onChange={(e) => set('country', e.target.value)} error={errors.country} />
                    )}
                    <TextInput label={FIELD_LABELS.contact_person} required={required('contact_person')} value={form.contact_person} onChange={(e) => set('contact_person', e.target.value)} error={errors.contact_person} />
                    <TextInput label={FIELD_LABELS.phone} required={required('phone')} value={form.phone} onChange={(e) => set('phone', e.target.value)} error={errors.phone} />
                    <TextInput label={FIELD_LABELS.email} required={required('email')} type="email" value={form.email} onChange={(e) => set('email', e.target.value)} error={errors.email} />
                    <TextareaInput label={FIELD_LABELS.address} required={required('address')} wrapperClassName="sm:col-span-2" value={form.address} onChange={(e) => set('address', e.target.value)} error={errors.address} />
                </fieldset>

                <fieldset className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <legend className="mb-2 text-sm font-semibold text-slate-900">Other details</legend>
                    <TextInput label="City" value={form.city} onChange={(e) => set('city', e.target.value)} error={errors.city} />
                    {form.type === 'export' && <TextInput label="VAT / Tax registration ID" value={form.vat_no} onChange={(e) => set('vat_no', e.target.value)} error={errors.vat_no} />}
                    <TextInput label="Payment terms" value={form.payment_terms} onChange={(e) => set('payment_terms', e.target.value)} error={errors.payment_terms} placeholder="e.g. 30 days from invoice" />
                    <SelectInput label="Category" value={form.category} onChange={(e) => set('category', e.target.value)} error={errors.category}>
                        <option value="">Not set</option>
                        {CATEGORIES.map((c) => <option key={c} value={c}>{c}</option>)}
                    </SelectInput>
                    {form.category === 'Other' && <TextInput label="Describe category" required value={form.category_other} onChange={(e) => set('category_other', e.target.value)} error={errors.category_other} />}
                </fieldset>
                <datalist id="customer-countries">{COUNTRIES.map((c) => <option key={c} value={c} />)}</datalist>
            </form>
        </Modal>
    );
}

function CustomerView({ customer, onClose, onEdit }: { customer: Customer; onClose: () => void; onEdit?: () => void }) {
    const { data, loading, reload } = useApi<{ data: CustomerDetails }>(`/customers/${customer.id}`);
    const d = data?.data;
    const item = (label: string, value: string | null | undefined, wide = false) => (
        <div className={wide ? 'col-span-2 sm:col-span-3' : undefined}><dt className="text-xs text-slate-500">{label}</dt><dd className="whitespace-pre-line text-slate-900">{value || '—'}</dd></div>
    );
    return (
        <Modal open size="lg" title={customer.name} onClose={onClose}
            footer={<>{onEdit && <Button variant="secondary" icon={<Pencil className="h-4 w-4" />} onClick={onEdit}>Edit</Button>}<Button variant="secondary" onClick={onClose}>Close</Button></>}>
            {loading && !d ? <LoadingBlock /> : d ? (
                <div className="space-y-5">
                    {d.missing_fields.length > 0 && <Alert tone="warning">Missing required details: {d.missing_fields.map((f) => FIELD_LABELS[f]).join(', ')}.</Alert>}
                    <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                        {item('Type', CUSTOMER_TYPES[d.type])}
                        {item('Selling company', d.sales_company ? `${d.sales_company.name} (${d.sales_company.prefix})` : null)}
                        <div><dt className="text-xs text-slate-500">Status</dt><dd><StatusBadge active={d.is_active} /></dd></div>
                        {d.type === 'domestic' ? <>{item('GSTIN', d.gstin)}{item('PAN', d.pan)}{item('State', d.state ? `${d.state} (${d.state_code})` : null)}</>
                            : <>{item('Country', d.country)}{item('VAT / Tax ID', d.vat_no)}</>}
                        {item('City', d.city)}
                        {item('Contact person', d.contact_person)}
                        {item('Phone', d.phone)}
                        {item('Email', d.email)}
                        {item('Payment terms', d.payment_terms)}
                        {item('Category', d.category === 'Other' && d.category_other ? `Other: ${d.category_other}` : d.category)}
                        {item('Registered (Bill To) address', d.address, true)}
                    </dl>
                    {d.documents !== null && <CustomerDocuments customer={d} onChanged={reload} />}
                    <p className="text-xs text-slate-500">
                        {d.created_by ? `Created by ${d.created_by}` : 'Created'}{d.created_at ? ` on ${new Date(d.created_at).toLocaleDateString()}` : ''}
                        {d.updated_by && d.updated_at ? ` · Last changed by ${d.updated_by} on ${new Date(d.updated_at).toLocaleDateString()}` : ''}
                    </p>
                </div>
            ) : null}
        </Modal>
    );
}

function CustomerDocuments({ customer, onChanged }: { customer: CustomerDetails; onChanged: () => void }) {
    const { can } = useAuth();
    const toast = useToast();
    const [type, setType] = useState(DOCUMENT_TYPES[0]);
    const [label, setLabel] = useState('');
    const [file, setFile] = useState<File | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [uploading, setUploading] = useState(false);
    const docs = customer.documents ?? [];

    const upload = async () => {
        if (!file) return;
        setUploading(true);
        setError(null);
        try {
            const body = new FormData();
            body.append('type', type);
            if (label.trim()) body.append('label', label.trim());
            body.append('file', file);
            const { data } = await api.post<{ message: string }>(`/customers/${customer.id}/documents`, body);
            toast.success(data.message);
            setFile(null);
            setLabel('');
            onChanged();
        } catch (err) {
            const fe = fieldErrors(err);
            setError(Object.values(fe)[0] ?? errorMessage(err));
        } finally {
            setUploading(false);
        }
    };

    return (
        <div>
            <p className="mb-2 text-sm font-semibold text-slate-900">Documents</p>
            {docs.length === 0 ? <p className="text-sm text-slate-500">No documents uploaded.</p> : (
                <ul className="divide-y divide-slate-100 rounded-md border border-slate-200">
                    {docs.map((doc) => (
                        <li key={doc.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
                            <span className="flex min-w-0 items-center gap-2">
                                <FileText className="h-4 w-4 shrink-0 text-slate-400" />
                                <span className="min-w-0">
                                    <span className="block font-medium text-slate-900">{doc.type}{doc.label ? ` — ${doc.label}` : ''}</span>
                                    <span className="block truncate text-xs text-slate-500">{doc.file_name} {formatBytes(doc.size)}{doc.uploaded_by ? ` · ${doc.uploaded_by}` : ''}</span>
                                </span>
                            </span>
                            <span className="flex shrink-0">
                                <Button variant="ghost" size="sm" aria-label={`Download ${doc.file_name}`} icon={<Download className="h-4 w-4" />}
                                    onClick={() => downloadFile(`/customer-documents/${doc.id}/download`, undefined, doc.file_name).catch((err) => toast.error(errorMessage(err, 'Download failed.')))} />
                                {can('customer-documents.delete') && (
                                    <DeleteButton url={`/customer-documents/${doc.id}`} label={doc.file_name} onDeleted={onChanged} message={<>Delete <strong>{doc.file_name}</strong>?</>} />
                                )}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {can('customer-documents.create') && (
                <div className="mt-3 grid grid-cols-1 items-end gap-3 rounded-md border border-dashed border-slate-300 p-3 sm:grid-cols-[1fr_1fr_auto]">
                    <SelectInput label="Document type" value={type} onChange={(e) => setType(e.target.value)}>
                        {DOCUMENT_TYPES.map((t) => <option key={t} value={t}>{t}</option>)}
                    </SelectInput>
                    <TextInput label={type === 'Other' ? 'Description' : 'Label (optional)'} required={type === 'Other'} value={label} onChange={(e) => setLabel(e.target.value)} maxLength={150} />
                    <label className="inline-flex h-10 cursor-pointer items-center gap-2 rounded-md border border-slate-300 bg-white px-3 text-sm font-medium text-slate-700 hover:bg-slate-50">
                        <Upload className="h-4 w-4" /> <span className="max-w-[10rem] truncate">{file ? file.name : 'Choose file'}</span>
                        <input type="file" accept=".pdf,.jpg,.jpeg,.png" className="sr-only" aria-label="Document file" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
                    </label>
                    <div className="sm:col-span-3 flex items-center justify-between gap-3">
                        <span className="text-xs text-slate-500">PDF, JPG or PNG, up to 10 MB.</span>
                        <Button size="sm" disabled={!file || (type === 'Other' && !label.trim())} loading={uploading} onClick={upload}>Upload</Button>
                    </div>
                    {error && <Alert tone="danger" className="sm:col-span-3">{error}</Alert>}
                </div>
            )}
        </div>
    );
}
