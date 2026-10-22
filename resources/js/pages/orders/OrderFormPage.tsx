import { useEffect, useMemo, useState, type FormEvent } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { ArrowLeft, Plus, Trash2 } from 'lucide-react';
import { useAuth } from '@/auth/AuthContext';
import { useApi } from '@/hooks/useApi';
import { Card, CardBody, CardHeader } from '@/components/ui/Card';
import { Alert, Badge, PageHeader } from '@/components/ui/Feedback';
import { Button } from '@/components/ui/Button';
import { Checkbox, SelectInput, TextInput, TextareaInput } from '@/components/ui/Form';
import { LoadingBlock } from '@/components/ui/Spinner';
import { useToast } from '@/components/ui/Toast';
import { api, errorMessage, fieldErrors } from '@/lib/api';
import { SearchPicker } from '@/pages/stock/components';
import type { Sku } from '@/pages/stock/types';
import { FIELD_LABELS, type Customer } from '@/pages/sales/types';
import { formatNumber, type Lot, type OrderDetails } from './types';

interface FormOptions {
    sales_companies: { id: number; name: string; prefix: string }[];
    factories: { id: number; code: string; name: string }[];
    released_by: string[];
    units: string[];
    materials: string[];
}

interface Line {
    key: string; // local React key
    line_key: string | null;
    sku: Pick<Sku, 'id' | 'sku' | 'product_name' | 'unit' | 'material'> | null;
    product_code: string;
    description: string;
    material: string;
    quantity: string;
    unit: string;
    special_remarks: string;
    primer_required: boolean;
    primer_qty: string;
}

type CustomerPick = Pick<Customer, 'id' | 'name'> & Partial<Pick<Customer, 'missing_fields' | 'address' | 'gstin' | 'country' | 'city' | 'state'>>;

const today = () => new Date().toISOString().slice(0, 10);
let counter = 0;
const newLine = (): Line => ({ key: `n${++counter}`, line_key: null, sku: null, product_code: '', description: '', material: '', quantity: '', unit: '', special_remarks: '', primer_required: false, primer_qty: '' });

export default function OrderFormPage() {
    const { id } = useParams();
    const editing = id !== undefined;
    const existing = useApi<{ data: OrderDetails }>(editing ? `/orders/${id}` : null);
    const options = useApi<{ data: FormOptions }>('/orders/form-options');

    if (existing.error) return <Alert tone="danger">{existing.error}</Alert>;
    if ((editing && !existing.data) || !options.data) return <LoadingBlock />;
    return <OrderForm order={existing.data?.data ?? null} options={options.data.data} />;
}

function OrderForm({ order, options }: { order: OrderDetails | null; options: FormOptions }) {
    const { user } = useAuth();
    const toast = useToast();
    const navigate = useNavigate();
    const [form, setForm] = useState({
        sales_company_id: order?.sales_company?.id ? String(order.sales_company.id) : options.sales_companies.length === 1 ? String(options.sales_companies[0].id) : '',
        order_date: order?.order_date ?? today(),
        order_type: order?.order_type ?? 'Domestic',
        released_by: order?.released_by ?? user?.full_name ?? '',
        factory_id: order?.factory_id ? String(order.factory_id) : options.factories.length === 1 ? String(options.factories[0].id) : '',
        ready_date: order?.ready_date ?? '',
        project_site_name: order?.project_site_name ?? '',
        ship_to: order?.ship_to ?? '',
        bill_to: order?.bill_to ?? '',
        po_no: order?.po_no ?? '', po_date: order?.po_date ?? '',
        pi_no: order?.pi_no ?? '', pi_date: order?.pi_date ?? '',
        quotation_no: order?.quotation_no ?? '', quotation_date: order?.quotation_date ?? '',
    });
    const [customer, setCustomer] = useState<CustomerPick | null>(order?.customer ? { id: order.customer.id, name: order.customer.name, address: order.customer.address ?? null } : null);
    const [sameSite, setSameSite] = useState(!order);
    const [lines, setLines] = useState<Line[]>(() => order?.items.length ? order.items.map((i) => ({
        key: `e${i.id}`, line_key: i.line_key, sku: i.sku ? { id: i.sku.id, sku: i.sku.sku, product_name: i.sku.product_name, unit: i.unit, material: i.material } : null,
        product_code: i.product_code, description: i.description ?? '', material: i.material ?? '', quantity: String(Number(i.quantity)), unit: i.unit ?? '',
        special_remarks: i.special_remarks ?? '', primer_required: i.primer_required, primer_qty: i.primer_qty ? String(Number(i.primer_qty)) : '',
    })) : [newLine()]);
    const [splitLots, setSplitLots] = useState(false);
    const [lotCount, setLotCount] = useState('2');
    const [lots, setLots] = useState<Lot[]>(order?.lots ?? []);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const set = (k: keyof typeof form, v: string) => setForm((f) => ({ ...f, [k]: v }));
    const company = options.sales_companies.find((c) => String(c.id) === form.sales_company_id);
    const preview = useApi<{ data: { order_no: string } }>(!order && form.sales_company_id ? '/orders/next-number' : null, { sales_company_id: form.sales_company_id, order_date: form.order_date });

    // A customer belongs to one selling company.
    useEffect(() => {
        if (!order && customer) setCustomer(null);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [form.sales_company_id]);

    const updateLine = (key: string, patch: Partial<Line>) => setLines((ls) => ls.map((l) => (l.key === key ? { ...l, ...patch } : l)));
    const pickSku = (key: string, sku: Line['sku']) => updateLine(key, sku
        ? { sku, product_code: sku.sku, description: sku.product_name, unit: sku.unit ?? '', material: sku.material ?? '' }
        : { sku: null });

    const missing = customer?.missing_fields ?? [];

    const submit = async (e?: FormEvent) => {
        e?.preventDefault();
        const client: Record<string, string> = {};
        if (!order && !form.sales_company_id) client.sales_company_id = 'Choose the selling company.';
        if (!form.factory_id) client.factory_id = 'Choose the factory.';
        if (!form.released_by.trim()) client.released_by = 'Enter who released the order.';
        if (!customer) client.customer_id = 'Choose the customer.';
        else if (missing.length) client.customer_id = `Complete the customer's details first: ${missing.map((f) => FIELD_LABELS[f]).join(', ')}.`;
        lines.forEach((l, i) => {
            if (!l.product_code.trim()) client[`items.${i}.product_code`] = 'Choose a product.';
            if (!(Number(l.quantity) > 0)) client[`items.${i}.quantity`] = 'Enter a quantity.';
            if (l.primer_required && l.primer_qty === '') client[`items.${i}.primer_qty`] = 'Enter the primer quantity.';
        });
        setErrors(client);
        if (Object.keys(client).length) {
            toast.error('Please correct the highlighted fields.');
            return;
        }
        const payload: Record<string, unknown> = {
            ...form,
            ...(order ? { sales_company_id: undefined } : {}),
            customer_id: customer!.id,
            project_site_name: sameSite ? '' : form.project_site_name,
            ship_to: sameSite ? '' : form.ship_to,
            items: lines.map((l) => ({
                line_key: l.line_key, sku_id: l.sku?.id ?? null, product_code: l.product_code, description: l.description, material: l.material,
                quantity: l.quantity, unit: l.unit, special_remarks: l.special_remarks, primer_required: l.primer_required, primer_qty: l.primer_required ? l.primer_qty : null,
            })),
        };
        if (!order && splitLots) payload.lot_count = Number(lotCount);
        if (order) payload.lots = lots.map((lot) => ({ id: lot.id, items: lot.items.filter((li) => lines.some((l) => l.line_key === li.itemId)) }));
        setSaving(true);
        try {
            const { data } = order
                ? await api.put<{ data: { id: number }; message: string }>(`/orders/${order.id}`, payload)
                : await api.post<{ data: { id: number }; message: string }>('/orders', payload);
            toast.success(data.message);
            navigate(`/orders/${data.data.id}`);
        } catch (err) {
            const fe = fieldErrors(err);
            setErrors(fe);
            toast.error(Object.values(fe)[0] ?? errorMessage(err));
        } finally {
            setSaving(false);
        }
    };

    return (
        <form onSubmit={submit} noValidate>
            <PageHeader
                breadcrumb={<Link to={order ? `/orders/${order.id}` : '/orders'} className="inline-flex items-center gap-1 hover:text-slate-700"><ArrowLeft className="h-4 w-4" />{order ? order.order_no : 'Order Sheet'}</Link>}
                title={order ? `Edit ${order.order_no}` : 'New order'}
                description={order ? 'Changes are recorded in the activity log.' : <>Order number: <span className="font-mono font-semibold text-slate-900">{preview.data?.data.order_no ?? (company ? '…' : 'choose a selling company')}</span> (assigned when you save)</>}
                actions={<div className="flex gap-2"><Button variant="secondary" type="button" onClick={() => navigate(order ? `/orders/${order.id}` : '/orders')}>Cancel</Button><Button type="submit" loading={saving}>{order ? 'Save changes' : 'Release order'}</Button></div>} />

            <div className="space-y-4">
                <Card>
                    <CardHeader title="Order" />
                    <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        {order ? (
                            <TextInput label="Selling company" value={order.sales_company ? `${order.sales_company.name} (${order.sales_company.prefix})` : '—'} disabled />
                        ) : (
                            <SelectInput label="Selling company" required value={form.sales_company_id} onChange={(e) => set('sales_company_id', e.target.value)} error={errors.sales_company_id}>
                                <option value="">Choose…</option>
                                {options.sales_companies.map((c) => <option key={c.id} value={c.id}>{c.name} ({c.prefix})</option>)}
                            </SelectInput>
                        )}
                        <TextInput label="Order date" type="date" required value={form.order_date} onChange={(e) => set('order_date', e.target.value)} error={errors.order_date} />
                        <SelectInput label="Order type" required value={form.order_type} onChange={(e) => set('order_type', e.target.value as 'Domestic' | 'Export')} error={errors.order_type}>
                            <option value="Domestic">Domestic</option>
                            <option value="Export">Export</option>
                        </SelectInput>
                        <SelectInput label="Factory" required value={form.factory_id} onChange={(e) => set('factory_id', e.target.value)} error={errors.factory_id}
                            hint={options.factories.length === 0 ? <>No factories yet. Add one in <Link to="/factory-setup/factories" className="text-brand-700 underline">Factory Setup</Link>.</> : undefined}>
                            <option value="">Choose…</option>
                            {options.factories.map((f) => <option key={f.id} value={f.id}>{f.name}</option>)}
                            {order?.factory_id && !options.factories.some((f) => f.id === order.factory_id) && <option value={order.factory_id}>{order.factory_name}</option>}
                        </SelectInput>
                        <TextInput label="Released by" required value={form.released_by} onChange={(e) => set('released_by', e.target.value)} error={errors.released_by} list="released-by" />
                        <TextInput label="Ready by" type="date" value={form.ready_date} onChange={(e) => set('ready_date', e.target.value)} error={errors.ready_date} />
                        <datalist id="released-by">{options.released_by.map((r) => <option key={r} value={r} />)}</datalist>
                    </CardBody>
                </Card>

                <Card>
                    <CardHeader title="Customer and delivery" />
                    <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div className="sm:col-span-2">
                            <SearchPicker<CustomerPick & { sales_company?: unknown }>
                                label="Customer" required endpoint="/customers/options" params={{ sales_company_id: order?.sales_company?.id ?? form.sales_company_id }}
                                value={customer} onChange={setCustomer} error={errors.customer_id} disabled={!order && !form.sales_company_id}
                                placeholder={!order && !form.sales_company_id ? 'Choose the selling company first' : 'Search customer name, GSTIN or city'}
                                render={(c) => (
                                    <span className="flex items-start justify-between gap-2">
                                        <span><span className="font-medium text-slate-900">{c.name}</span><span className="block text-xs text-slate-500">{[c.gstin, c.city, c.state ?? c.country].filter(Boolean).join(' · ')}</span></span>
                                        {(c.missing_fields?.length ?? 0) > 0 && <Badge tone="warning">Incomplete</Badge>}
                                    </span>
                                )}
                                renderSelected={(c) => <span className="font-medium">{c.name}</span>} />
                            {errors.customer_id && <p className="mt-1.5 text-xs text-red-600">{errors.customer_id}</p>}
                            {customer && missing.length > 0 && !errors.customer_id && (
                                <Alert tone="warning" className="mt-2">This customer is missing: {missing.map((f) => FIELD_LABELS[f]).join(', ')}. <Link to="/sales/customers" className="underline">Complete it in Customers</Link> before releasing the order.</Alert>
                            )}
                        </div>
                        <Checkbox className="sm:col-span-2" label="Deliver to the customer's registered address" description="Project / site name and ship-to address are taken from the customer." checked={sameSite} onChange={(e) => setSameSite(e.target.checked)} />
                        {!sameSite && <>
                            <TextInput label="Project / site name" value={form.project_site_name} onChange={(e) => set('project_site_name', e.target.value)} error={errors.project_site_name} />
                            <TextareaInput label="Ship to" value={form.ship_to} onChange={(e) => set('ship_to', e.target.value)} error={errors.ship_to} />
                        </>}
                        <TextareaInput label="Bill to (if different)" wrapperClassName="sm:col-span-2" value={form.bill_to} onChange={(e) => set('bill_to', e.target.value)} error={errors.bill_to} rows={2} />
                    </CardBody>
                </Card>

                <Card>
                    <CardHeader title="References" />
                    <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <TextInput label="PO number" value={form.po_no} onChange={(e) => set('po_no', e.target.value)} error={errors.po_no} />
                        <TextInput label="PO date" type="date" value={form.po_date} onChange={(e) => set('po_date', e.target.value)} error={errors.po_date} />
                        <span className="hidden lg:block" />
                        <TextInput label="PI number" value={form.pi_no} onChange={(e) => set('pi_no', e.target.value)} error={errors.pi_no} />
                        <TextInput label="PI date" type="date" value={form.pi_date} onChange={(e) => set('pi_date', e.target.value)} error={errors.pi_date} />
                        <span className="hidden lg:block" />
                        <TextInput label="Quotation number" value={form.quotation_no} onChange={(e) => set('quotation_no', e.target.value)} error={errors.quotation_no} />
                        <TextInput label="Quotation date" type="date" value={form.quotation_date} onChange={(e) => set('quotation_date', e.target.value)} error={errors.quotation_date} />
                    </CardBody>
                </Card>

                <Card>
                    <CardHeader title="Items" actions={<Button type="button" variant="secondary" size="sm" icon={<Plus className="h-4 w-4" />} onClick={() => setLines((ls) => [...ls, newLine()])}>Add item</Button>} />
                    <CardBody className="space-y-4">
                        {errors.items && <Alert tone="danger">{errors.items}</Alert>}
                        {lines.map((l, i) => (
                            <div key={l.key} className="rounded-md border border-slate-200 p-3">
                                <div className="mb-2 flex items-center justify-between">
                                    <span className="text-sm font-semibold text-slate-700">Item {i + 1}</span>
                                    {lines.length > 1 && <Button type="button" variant="ghost" size="sm" aria-label={`Remove item ${i + 1}`} icon={<Trash2 className="h-4 w-4 text-red-500" />} onClick={() => setLines((ls) => ls.filter((x) => x.key !== l.key))} />}
                                </div>
                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-6">
                                    <div className="sm:col-span-2 lg:col-span-3">
                                        <SearchPicker<NonNullable<Line['sku']>> label="Product" required endpoint="/skus/options" value={l.sku} onChange={(s) => pickSku(l.key, s)}
                                            error={errors[`items.${i}.product_code`]} placeholder="Search SKU code or product name"
                                            render={(s) => <span><span className="font-mono text-xs font-semibold text-slate-900">{s.sku}</span><span className="block text-xs text-slate-600">{s.product_name}</span></span>}
                                            renderSelected={(s) => <><span className="font-mono text-xs font-semibold">{s.sku}</span> <span className="text-slate-600">{s.product_name}</span></>} />
                                        {!l.sku && l.product_code && <p className="mt-1 text-xs text-amber-700">{l.product_code} is not in the SKU Master.</p>}
                                    </div>
                                    <TextInput label="Quantity" required inputMode="decimal" value={l.quantity} onChange={(e) => updateLine(l.key, { quantity: e.target.value })} error={errors[`items.${i}.quantity`]} />
                                    <TextInput label="Unit" value={l.unit} onChange={(e) => updateLine(l.key, { unit: e.target.value })} list="order-units" error={errors[`items.${i}.unit`]} />
                                    <TextInput label="Material" value={l.material} onChange={(e) => updateLine(l.key, { material: e.target.value })} list="order-materials" error={errors[`items.${i}.material`]} />
                                    <TextInput label="Description" wrapperClassName="sm:col-span-2 lg:col-span-3" value={l.description} onChange={(e) => updateLine(l.key, { description: e.target.value })} error={errors[`items.${i}.description`]} />
                                    <TextInput label="Special remarks" wrapperClassName="sm:col-span-2 lg:col-span-3" value={l.special_remarks} onChange={(e) => updateLine(l.key, { special_remarks: e.target.value })} placeholder="e.g. Black anodized" />
                                    <Checkbox className="self-end pb-2 lg:col-span-2" label="Primer required" checked={l.primer_required} onChange={(e) => updateLine(l.key, { primer_required: e.target.checked })} />
                                    {l.primer_required && <TextInput label="Primer quantity (ml)" inputMode="decimal" value={l.primer_qty} onChange={(e) => updateLine(l.key, { primer_qty: e.target.value })} error={errors[`items.${i}.primer_qty`]} />}
                                </div>
                            </div>
                        ))}
                        <datalist id="order-units">{options.units.map((u) => <option key={u} value={u} />)}</datalist>
                        <datalist id="order-materials">{options.materials.map((m) => <option key={m} value={m} />)}</datalist>
                    </CardBody>
                </Card>

                <Card>
                    <CardHeader title="Dispatch lots" description="Split the order into lots when it ships in parts on planned dates." />
                    <CardBody>
                        {!order ? (
                            <div className="flex flex-wrap items-end gap-4">
                                <Checkbox label="Dispatch in lots" description="Quantities are split evenly; you can adjust them after saving." checked={splitLots} onChange={(e) => setSplitLots(e.target.checked)} />
                                {splitLots && <TextInput label="Number of lots" type="number" min={2} max={50} value={lotCount} onChange={(e) => setLotCount(e.target.value)} error={errors.lot_count} wrapperClassName="w-40" />}
                            </div>
                        ) : (
                            <LotEditor lots={lots} setLots={setLots} lines={lines} error={errors.lots} />
                        )}
                    </CardBody>
                </Card>
            </div>
        </form>
    );
}

function LotEditor({ lots, setLots, lines, error }: { lots: Lot[]; setLots: (lots: Lot[]) => void; lines: Line[]; error?: string }) {
    const saved = lines.filter((l) => l.line_key);
    const qty = (lot: Lot, key: string) => lot.items.find((li) => li.itemId === key)?.quantity ?? 0;
    const setQty = (lotIndex: number, key: string, value: string) => setLots(lots.map((lot, i) => i !== lotIndex ? lot : {
        ...lot, items: [...lot.items.filter((li) => li.itemId !== key), { itemId: key, quantity: Number(value) || 0 }],
    }));
    const totals = useMemo(() => Object.fromEntries(saved.map((l) => [l.line_key!, lots.reduce((s, lot) => s + qty(lot, l.line_key!), 0)])), [lots, saved]);

    if (!saved.length) return <p className="text-sm text-slate-500">Save the order first, then plan its lots.</p>;
    return (
        <div className="space-y-3">
            {error && <Alert tone="danger">{error}</Alert>}
            {lots.length === 0 ? <p className="text-sm text-slate-500">This order ships in one go.</p> : (
                <div className="overflow-x-auto rounded-md border border-slate-200">
                    <table className="min-w-full text-sm">
                        <thead className="bg-slate-50 text-left text-xs text-slate-500">
                            <tr><th className="px-3 py-2">Lot</th>{saved.map((l) => <th key={l.key} className="px-3 py-2 font-mono">{l.product_code}</th>)}<th /></tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {lots.map((lot, i) => (
                                <tr key={lot.id}>
                                    <td className="px-3 py-2 font-medium">Lot {i + 1}{lot.status && lot.status !== 'Pending' && <Badge className="ml-2">{lot.status}</Badge>}</td>
                                    {saved.map((l) => (
                                        <td key={l.key} className="px-3 py-2">
                                            <input aria-label={`Lot ${i + 1} ${l.product_code}`} inputMode="decimal" value={qty(lot, l.line_key!)} onChange={(e) => setQty(i, l.line_key!, e.target.value)}
                                                className="h-9 w-24 rounded-md border border-slate-300 px-2 text-right tabular-nums" />
                                        </td>
                                    ))}
                                    <td className="px-3 py-2 text-right">
                                        <Button type="button" variant="ghost" size="sm" aria-label={`Remove lot ${i + 1}`} disabled={lot.status !== undefined && lot.status !== 'Pending'}
                                            icon={<Trash2 className="h-4 w-4 text-red-500" />} onClick={() => setLots(lots.filter((_, n) => n !== i))} />
                                    </td>
                                </tr>
                            ))}
                            <tr className="bg-slate-50 text-xs">
                                <td className="px-3 py-2 font-medium">Planned / ordered</td>
                                {saved.map((l) => {
                                    const off = Math.abs((totals[l.line_key!] ?? 0) - Number(l.quantity)) > 0.0005;
                                    return <td key={l.key} className={`px-3 py-2 tabular-nums ${off ? 'text-amber-700' : 'text-slate-600'}`}>{formatNumber(totals[l.line_key!])} / {formatNumber(l.quantity)}</td>;
                                })}
                                <td />
                            </tr>
                        </tbody>
                    </table>
                </div>
            )}
            <Button type="button" variant="secondary" size="sm" icon={<Plus className="h-4 w-4" />}
                onClick={() => setLots([...lots, { id: `new_${Date.now()}`, lotNumber: lots.length + 1, status: 'Pending', items: saved.map((l) => ({ itemId: l.line_key!, quantity: 0 })) }])}>
                Add lot
            </Button>
            <p className="text-xs text-slate-500">New items appear here after saving. Lots that have shipped keep their status.</p>
        </div>
    );
}
