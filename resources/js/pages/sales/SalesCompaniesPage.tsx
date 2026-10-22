import { useState, type FormEvent } from 'react';
import { Building2, ImageOff, Pencil, Plus, Power, Upload } from 'lucide-react';
import { useAuth } from '@/auth/AuthContext';
import { useApi, useDebouncedValue } from '@/hooks/useApi';
import { Card } from '@/components/ui/Card';
import { Alert, EmptyState, PageHeader, StatusBadge } from '@/components/ui/Feedback';
import { Button } from '@/components/ui/Button';
import { ConfirmDialog, Modal } from '@/components/ui/Modal';
import { Table, Td, Th } from '@/components/ui/Table';
import { LoadingBlock } from '@/components/ui/Spinner';
import { TextInput, TextareaInput } from '@/components/ui/Form';
import { useToast } from '@/components/ui/Toast';
import { api, errorMessage, fieldErrors } from '@/lib/api';
import { SearchInput, filterInputClass } from '@/pages/structure/components/ListControls';
import { HeaderActions, StockFilters } from '@/pages/stock/components';
import type { SalesCompany } from './types';

export default function SalesCompaniesPage() {
    const { can } = useAuth();
    const toast = useToast();
    const [search, setSearch] = useState('');
    const [status, setStatus] = useState('');
    const debounced = useDebouncedValue(search);
    const { data, loading, error, reload } = useApi<{ data: SalesCompany[] }>('/sales-companies', { search: debounced, status });
    const [editing, setEditing] = useState<SalesCompany | 'new' | null>(null);
    const [statusTarget, setStatusTarget] = useState<SalesCompany | null>(null);
    const [busy, setBusy] = useState(false);

    const changeStatus = async () => {
        if (!statusTarget) return;
        setBusy(true);
        try {
            const { data: res } = await api.patch<{ message: string }>(`/sales-companies/${statusTarget.id}/status`, { is_active: !statusTarget.is_active });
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
            <PageHeader title="Selling Companies" description="The companies that sell and issue orders. Each one has its own order-number prefix, GST number and logo."
                actions={can('sales-companies.create') && (
                    <HeaderActions><Button icon={<Plus className="h-4 w-4" />} onClick={() => setEditing('new')}>Add company</Button></HeaderActions>
                )} />
            <Card>
                <StockFilters>
                    <SearchInput value={search} onChange={setSearch} placeholder="Search name, prefix or GSTIN" />
                    <select aria-label="Filter by status" value={status} onChange={(e) => setStatus(e.target.value)} className={filterInputClass}>
                        <option value="">All statuses</option>
                        <option value="active">Active</option>
                        <option value="inactive">Inactive</option>
                    </select>
                </StockFilters>
                {error ? <div className="p-4"><Alert tone="danger">{error}</Alert></div> : loading && !data ? <LoadingBlock /> : data && data.data.length === 0 ? (
                    <EmptyState icon={<Building2 className="h-6 w-6" />} title={search || status ? 'No companies match your filters' : 'No selling companies yet'}
                        description={search || status ? undefined : 'Add the companies that issue your orders, e.g. Eminent Overseas (EO).'} />
                ) : data ? (
                    <Table>
                        <thead>
                            <tr>
                                <Th>Company</Th>
                                <Th>Prefix</Th>
                                <Th className="hidden md:table-cell">GSTIN</Th>
                                <Th className="hidden lg:table-cell">Contact</Th>
                                <Th className="hidden text-right sm:table-cell">Customers</Th>
                                <Th>Status</Th>
                                <Th className="text-right"><span className="sr-only">Actions</span></Th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 bg-white">
                            {data.data.map((c) => (
                                <tr key={c.id} className="hover:bg-slate-50">
                                    <Td>
                                        <div className="flex items-center gap-3">
                                            {c.logo_url
                                                ? <img src={c.logo_url} alt="" className="h-9 w-9 shrink-0 rounded border border-slate-200 bg-white object-contain" />
                                                : <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded bg-slate-100 text-slate-400"><Building2 className="h-4 w-4" /></span>}
                                            <span className="font-medium text-slate-900">{c.name}</span>
                                        </div>
                                    </Td>
                                    <Td className="font-mono text-xs font-semibold">{c.prefix}</Td>
                                    <Td className="hidden font-mono text-xs md:table-cell">{c.gstin ?? '—'}</Td>
                                    <Td className="hidden text-xs lg:table-cell">{[c.email, c.phone].filter(Boolean).join(' · ') || '—'}</Td>
                                    <Td className="hidden text-right tabular-nums sm:table-cell">{c.customers_count ?? 0}</Td>
                                    <Td><StatusBadge active={c.is_active} /></Td>
                                    <Td className="whitespace-nowrap text-right">
                                        {can('sales-companies.update') && <Button variant="ghost" size="sm" aria-label={`Edit ${c.name}`} icon={<Pencil className="h-4 w-4" />} onClick={() => setEditing(c)} />}
                                        {can(c.is_active ? 'sales-companies.deactivate' : 'sales-companies.update') && (
                                            <Button variant="ghost" size="sm" aria-label={`${c.is_active ? 'Deactivate' : 'Activate'} ${c.name}`} onClick={() => setStatusTarget(c)}
                                                icon={<Power className={`h-4 w-4 ${c.is_active ? 'text-red-500' : 'text-emerald-600'}`} />} />
                                        )}
                                    </Td>
                                </tr>
                            ))}
                        </tbody>
                    </Table>
                ) : null}
            </Card>

            {editing && <SalesCompanyForm company={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); reload(); }} />}
            {statusTarget && (
                <ConfirmDialog open loading={busy} tone={statusTarget.is_active ? 'danger' : 'primary'} confirmLabel={statusTarget.is_active ? 'Deactivate' : 'Activate'}
                    title={`${statusTarget.is_active ? 'Deactivate' : 'Activate'} company`} onCancel={() => setStatusTarget(null)} onConfirm={changeStatus}
                    message={statusTarget.is_active
                        ? <>Deactivate <strong>{statusTarget.name}</strong>? Its customers and history are kept, but it can no longer be chosen for new customers or orders.</>
                        : <>Activate <strong>{statusTarget.name}</strong> so it can be used again?</>} />
            )}
        </>
    );
}

function SalesCompanyForm({ company, onClose, onSaved }: { company: SalesCompany | null; onClose: () => void; onSaved: () => void }) {
    const toast = useToast();
    const [form, setForm] = useState({
        name: company?.name ?? '', prefix: company?.prefix ?? '', gstin: company?.gstin ?? '', address: company?.address ?? '',
        email: company?.email ?? '', phone: company?.phone ?? '',
    });
    const [logo, setLogo] = useState<File | null>(null);
    const [removeLogo, setRemoveLogo] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const set = (k: keyof typeof form, v: string) => setForm((f) => ({ ...f, [k]: v }));

    const submit = async (e?: FormEvent) => {
        e?.preventDefault();
        const client: Record<string, string> = {};
        if (!form.name.trim()) client.name = 'Name is required.';
        if (!form.prefix.trim()) client.prefix = 'Prefix is required.';
        setErrors(client);
        if (Object.keys(client).length) return;
        setSaving(true);
        try {
            const { data } = company
                ? await api.put<{ data: SalesCompany; message: string }>(`/sales-companies/${company.id}`, form)
                : await api.post<{ data: SalesCompany; message: string }>('/sales-companies', form);
            const id = data.data.id;
            try {
                if (logo) {
                    const body = new FormData();
                    body.append('logo', logo);
                    await api.post(`/sales-companies/${id}/logo`, body);
                } else if (removeLogo && company?.logo_url) {
                    await api.delete(`/sales-companies/${id}/logo`);
                }
            } catch (err) {
                toast.error(`Saved, but the logo was not updated: ${fieldErrors(err).logo ?? errorMessage(err)}`);
            }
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

    const currentLogo = logo ? URL.createObjectURL(logo) : removeLogo ? null : company?.logo_url;

    return (
        <Modal open size="lg" title={company ? `Edit ${company.name}` : 'Add selling company'} onClose={onClose}
            footer={<><Button variant="secondary" onClick={onClose}>Cancel</Button><Button loading={saving} onClick={() => submit()}>{company ? 'Save changes' : 'Create company'}</Button></>}>
            <form onSubmit={submit} noValidate className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div className="sm:col-span-2">
                    <TextInput label="Company name" required value={form.name} onChange={(e) => set('name', e.target.value)} error={errors.name} maxLength={255} autoFocus />
                </div>
                <TextInput label="Order prefix" required value={form.prefix} onChange={(e) => set('prefix', e.target.value.toUpperCase())} error={errors.prefix} maxLength={30}
                    className="font-mono uppercase" hint="Starts this company's order numbers, e.g. EO or EEPL." />
                <TextInput label="GSTIN" value={form.gstin} onChange={(e) => set('gstin', e.target.value.toUpperCase().replace(/\s/g, ''))} error={errors.gstin} maxLength={15}
                    className="font-mono uppercase" placeholder="24ABCDE1234F1Z5" />
                <TextInput label="Email" type="email" value={form.email} onChange={(e) => set('email', e.target.value)} error={errors.email} />
                <TextInput label="Phone" value={form.phone} onChange={(e) => set('phone', e.target.value)} error={errors.phone} />
                <TextareaInput label="Registered address" wrapperClassName="sm:col-span-2" value={form.address} onChange={(e) => set('address', e.target.value)} error={errors.address} />
                <div className="sm:col-span-2">
                    <span className="mb-1.5 block text-sm font-medium text-slate-700">Logo</span>
                    <div className="flex flex-wrap items-center gap-3">
                        {currentLogo
                            ? <img src={currentLogo} alt="Logo preview" className="h-14 w-14 rounded border border-slate-200 bg-white object-contain" />
                            : <span className="flex h-14 w-14 items-center justify-center rounded border border-dashed border-slate-300 text-slate-400"><ImageOff className="h-5 w-5" /></span>}
                        <label className="inline-flex cursor-pointer items-center gap-2 rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
                            <Upload className="h-4 w-4" /> {currentLogo ? 'Replace' : 'Upload'}
                            <input type="file" accept="image/png,image/jpeg,image/webp" className="sr-only" aria-label="Logo file"
                                onChange={(e) => { setLogo(e.target.files?.[0] ?? null); setRemoveLogo(false); }} />
                        </label>
                        {currentLogo && <Button variant="ghost" size="sm" onClick={() => { setLogo(null); setRemoveLogo(true); }}>Remove</Button>}
                    </div>
                    <p className="mt-1.5 text-xs text-slate-500">PNG, JPG or WebP. Printed on order documents.</p>
                </div>
            </form>
        </Modal>
    );
}
