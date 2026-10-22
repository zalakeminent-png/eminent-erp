import { useState } from 'react';
import { useApi } from '@/hooks/useApi';
import { Alert } from '@/components/ui/Feedback';
import { Button } from '@/components/ui/Button';
import { Modal } from '@/components/ui/Modal';
import { SelectInput, TextInput, TextareaInput } from '@/components/ui/Form';
import { LoadingBlock } from '@/components/ui/Spinner';
import { useToast } from '@/components/ui/Toast';
import { api, errorMessage, fieldErrors } from '@/lib/api';
import { cx } from '@/lib/format';
import { formatNumber, type Dispatch } from './types';

interface DispatchLine {
    key: string;
    line_key: string;
    lot_key: string | null;
    lot_number: number | null;
    product_code: string;
    description: string | null;
    unit: string | null;
    planned: number;
    shipped: number;
    pending: number;
    remaining: number;
}

const today = () => new Date().toISOString().slice(0, 10);

function useSubmit(onDone: () => void) {
    const toast = useToast();
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const run = async (request: () => Promise<{ data: { message: string } }>) => {
        setSaving(true);
        setErrors({});
        try {
            const { data } = await request();
            toast.success(data.message);
            onDone();
        } catch (err) {
            const fe = fieldErrors(err);
            setErrors(fe);
            toast.error(Object.values(fe)[0] ?? errorMessage(err));
        } finally {
            setSaving(false);
        }
    };
    return { errors, saving, run };
}

/** Factory: submit a new dispatch, or correct and resubmit a rejected one. */
export function DispatchSubmitDialog({ orderId, dispatch, onClose, onSaved }: { orderId: number; dispatch?: Dispatch; onClose: () => void; onSaved: () => void }) {
    const { data, loading } = useApi<{ data: { lines: DispatchLine[]; has_lots: boolean; transporters: { name: string; contact: string | null }[] } }>(`/orders/${orderId}/dispatch-lines`);
    const { errors, saving, run } = useSubmit(onSaved);
    const [kind, setKind] = useState<'partial' | 'full'>((dispatch?.kind as 'partial' | 'full') ?? 'partial');
    const [qty, setQty] = useState<Record<string, string>>(() => Object.fromEntries((dispatch?.items ?? []).map((i) => [`${i.lot_key ?? ''}|${i.line_key}`, String(Number(i.quantity))])));
    const [form, setForm] = useState({
        transporter_name: dispatch?.transporter_name ?? '', transporter_contact: dispatch?.transporter_contact ?? '',
        proposed_dispatch_date: dispatch?.proposed_dispatch_date ?? today(), remarks: dispatch?.remarks ?? '',
    });
    const lines = data?.data.lines ?? [];
    // When correcting, this dispatch's own quantities are available to it again.
    const own = (key: string) => (dispatch?.items ?? []).filter((i) => `${i.lot_key ?? ''}|${i.line_key}` === key).reduce((s, i) => s + Number(i.quantity), 0);
    const available = (l: DispatchLine) => Math.max(0, l.remaining + (dispatch?.status === 'Rejected' ? 0 : own(l.key)));
    const value = (l: DispatchLine) => (kind === 'full' ? String(available(l)) : qty[l.key] ?? '');

    const submit = () => {
        const chosen = lines.map((l) => ({ line_key: l.line_key, lot_key: l.lot_key, quantity: Number(value(l)) })).filter((l) => l.quantity > 0);
        const payload = { kind, lines: chosen, ...form };
        run(() => dispatch ? api.put(`/dispatches/${dispatch.id}`, payload) : api.post(`/orders/${orderId}/dispatches`, payload));
    };

    return (
        <Modal open size="xl" title={dispatch ? `Correct dispatch #${dispatch.dispatch_no}` : 'Submit dispatch for approval'} onClose={onClose}
            footer={<><Button variant="secondary" onClick={onClose}>Cancel</Button><Button loading={saving} onClick={submit} disabled={loading}>{dispatch ? 'Resubmit' : 'Submit for approval'}</Button></>}>
            {loading && !data ? <LoadingBlock /> : (
                <div className="space-y-4">
                    {dispatch?.rejection_reason && <Alert tone="warning">Returned by the office: {dispatch.rejection_reason}</Alert>}
                    <div role="radiogroup" aria-label="Dispatch type" className="inline-flex rounded-md border border-slate-300 p-0.5">
                        {([['partial', 'Partially Dispatched'], ['full', 'Full Order Dispatched']] as const).map(([k, label]) => (
                            <button key={k} type="button" role="radio" aria-checked={kind === k} onClick={() => setKind(k)}
                                className={cx('rounded px-4 py-1.5 text-sm font-medium', kind === k ? 'bg-brand-600 text-white' : 'text-slate-600 hover:bg-slate-100')}>{label}</button>
                        ))}
                    </div>
                    {errors.kind && <Alert tone="danger">{errors.kind}</Alert>}
                    {errors.lines && <Alert tone="danger">{errors.lines}</Alert>}
                    <div className="overflow-x-auto rounded-md border border-slate-200">
                        <table className="min-w-full text-sm">
                            <thead className="bg-slate-50 text-left text-xs text-slate-500">
                                <tr><th className="px-3 py-2">Item</th>{data?.data.has_lots && <th className="px-3 py-2">Lot</th>}<th className="px-3 py-2 text-right">Planned</th><th className="px-3 py-2 text-right">Shipped</th><th className="px-3 py-2 text-right">Awaiting approval</th><th className="px-3 py-2 text-right">Dispatch now</th></tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {lines.map((l, i) => (
                                    <tr key={l.key}>
                                        <td className="px-3 py-2"><span className="font-mono text-xs font-semibold">{l.product_code}</span><span className="block max-w-xs truncate text-xs text-slate-500">{l.description}</span></td>
                                        {data?.data.has_lots && <td className="px-3 py-2">Lot {l.lot_number}</td>}
                                        <td className="px-3 py-2 text-right tabular-nums">{formatNumber(l.planned)} {l.unit}</td>
                                        <td className="px-3 py-2 text-right tabular-nums">{formatNumber(l.shipped)}</td>
                                        <td className="px-3 py-2 text-right tabular-nums">{formatNumber(l.pending)}</td>
                                        <td className="px-3 py-2 text-right">
                                            <input aria-label={`Quantity ${l.product_code}${l.lot_number ? ` lot ${l.lot_number}` : ''}`} inputMode="decimal" disabled={kind === 'full' || available(l) === 0}
                                                value={value(l)} onChange={(e) => setQty((q) => ({ ...q, [l.key]: e.target.value }))} placeholder={`max ${formatNumber(available(l))}`}
                                                className={cx('h-9 w-28 rounded-md border px-2 text-right tabular-nums disabled:bg-slate-50', errors[`lines.${i}.quantity`] ? 'border-red-400' : 'border-slate-300')} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    {Object.entries(errors).filter(([k]) => k.startsWith('lines.')).map(([k, m]) => <p key={k} className="text-xs text-red-600">{m}</p>)}
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <TextInput label="Transporter" required list="dispatch-transporters" value={form.transporter_name} error={errors.transporter_name}
                            onChange={(e) => {
                                const known = data?.data.transporters.find((t) => t.name === e.target.value);
                                setForm((f) => ({ ...f, transporter_name: e.target.value, transporter_contact: known?.contact ?? f.transporter_contact }));
                            }} />
                        <TextInput label="Transporter contact" value={form.transporter_contact} error={errors.transporter_contact} onChange={(e) => setForm((f) => ({ ...f, transporter_contact: e.target.value }))} />
                        <TextInput label="Date of dispatch" type="date" required value={form.proposed_dispatch_date} error={errors.proposed_dispatch_date} onChange={(e) => setForm((f) => ({ ...f, proposed_dispatch_date: e.target.value }))} />
                        <TextareaInput label="Remarks" wrapperClassName="sm:col-span-3" rows={2} value={form.remarks} onChange={(e) => setForm((f) => ({ ...f, remarks: e.target.value }))} />
                    </div>
                    <datalist id="dispatch-transporters">{data?.data.transporters.map((t) => <option key={t.name} value={t.name} />)}</datalist>
                </div>
            )}
        </Modal>
    );
}

/** Office: approve with documents, or correct an approved dispatch. */
export function DispatchDocumentsDialog({ dispatch, mode, onClose, onSaved }: { dispatch: Dispatch; mode: 'approve' | 'edit'; onClose: () => void; onSaved: () => void }) {
    const { errors, saving, run } = useSubmit(onSaved);
    const [form, setForm] = useState({
        approved_dispatch_date: dispatch.approved_dispatch_date ?? dispatch.proposed_dispatch_date ?? today(),
        transporter_name: dispatch.transporter_name ?? '', transporter_contact: dispatch.transporter_contact ?? '',
        document_type: dispatch.document_type ?? 'tax_invoice', document_number: dispatch.document_number ?? '', document_date: dispatch.document_date ?? '',
        other_document_description: dispatch.other_document_description ?? '', eway_bill_no: dispatch.eway_bill_no ?? '',
        lr_number: dispatch.lr_number ?? '', lr_date: dispatch.lr_date ?? '',
        delivery_status: dispatch.delivered_date ? 'delivered' : 'pending', delivered_date: dispatch.delivered_date ?? '',
    });
    const set = (k: keyof typeof form, v: string) => setForm((f) => ({ ...f, [k]: v }));
    const docLabel = form.document_type === 'delivery_challan' ? 'Delivery Challan' : 'Tax Invoice';
    const submit = () => run(() => mode === 'approve' ? api.post(`/dispatches/${dispatch.id}/approve`, form) : api.patch(`/dispatches/${dispatch.id}`, form));

    return (
        <Modal open size="lg" title={mode === 'approve' ? `Approve dispatch #${dispatch.dispatch_no}` : `Edit dispatch #${dispatch.dispatch_no}`} onClose={onClose}
            footer={<><Button variant="secondary" onClick={onClose}>Cancel</Button><Button loading={saving} onClick={submit}>{mode === 'approve' ? 'Approve dispatch' : 'Save changes'}</Button></>}>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                {mode === 'approve' && dispatch.proposed_dispatch_date && <Alert tone="info" className="sm:col-span-2">The factory proposed {dispatch.proposed_dispatch_date} via {dispatch.transporter_name}. Correct anything that differs.</Alert>}
                <TextInput label="Date of dispatch" type="date" required value={form.approved_dispatch_date} onChange={(e) => set('approved_dispatch_date', e.target.value)} error={errors.approved_dispatch_date} />
                <TextInput label="Transporter" required value={form.transporter_name} onChange={(e) => set('transporter_name', e.target.value)} error={errors.transporter_name} />
                <TextInput label="Transporter contact" value={form.transporter_contact} onChange={(e) => set('transporter_contact', e.target.value)} error={errors.transporter_contact} />
                <SelectInput label="Document type" required value={form.document_type} onChange={(e) => set('document_type', e.target.value)} error={errors.document_type}>
                    <option value="tax_invoice">Tax Invoice</option>
                    <option value="delivery_challan">Delivery Challan</option>
                    <option value="other">Other</option>
                </SelectInput>
                {form.document_type === 'other' ? (
                    <>
                        <TextInput label="Document description" required value={form.other_document_description} onChange={(e) => set('other_document_description', e.target.value)} error={errors.other_document_description} />
                        <TextInput label="Document number" value={form.document_number} onChange={(e) => set('document_number', e.target.value)} error={errors.document_number} />
                    </>
                ) : (
                    <>
                        <TextInput label={`${docLabel} number`} required value={form.document_number} onChange={(e) => set('document_number', e.target.value)} error={errors.document_number} />
                        <TextInput label={`${docLabel} date`} type="date" required value={form.document_date} onChange={(e) => set('document_date', e.target.value)} error={errors.document_date} />
                    </>
                )}
                <TextInput label="LR / transporter document number" required value={form.lr_number} onChange={(e) => set('lr_number', e.target.value)} error={errors.lr_number} />
                <TextInput label="LR date" type="date" required value={form.lr_date} onChange={(e) => set('lr_date', e.target.value)} error={errors.lr_date} />
                <TextInput label="E-Way Bill number" value={form.eway_bill_no} onChange={(e) => set('eway_bill_no', e.target.value)} error={errors.eway_bill_no} />
                <SelectInput label="Delivery" value={form.delivery_status} onChange={(e) => set('delivery_status', e.target.value)} error={errors.delivery_status}>
                    <option value="pending">Delivery pending</option>
                    <option value="delivered">Delivered</option>
                </SelectInput>
                {form.delivery_status === 'delivered' && <TextInput label="Delivered date" type="date" required value={form.delivered_date} onChange={(e) => set('delivered_date', e.target.value)} error={errors.delivered_date} />}
            </div>
        </Modal>
    );
}

/** A short form with one field: reject reason, withdraw reason or delivered date. */
export function DispatchReasonDialog({ dispatch, action, onClose, onSaved }: { dispatch: Dispatch; action: 'reject' | 'withdraw' | 'deliver'; onClose: () => void; onSaved: () => void }) {
    const { errors, saving, run } = useSubmit(onSaved);
    const [value, setValue] = useState(action === 'deliver' ? today() : '');
    const titles = { reject: 'Return to factory', withdraw: 'Withdraw dispatch', deliver: 'Record delivery' };
    const submit = () => run(() => action === 'deliver'
        ? api.post(`/dispatches/${dispatch.id}/deliver`, { delivered_date: value })
        : api.post(`/dispatches/${dispatch.id}/${action}`, { reason: value }));
    return (
        <Modal open title={`${titles[action]} #${dispatch.dispatch_no}`} onClose={onClose}
            footer={<><Button variant="secondary" onClick={onClose}>Cancel</Button><Button variant={action === 'deliver' ? 'primary' : 'danger'} loading={saving} onClick={submit}>{titles[action]}</Button></>}>
            {action === 'deliver'
                ? <TextInput label="Delivered date" type="date" required value={value} onChange={(e) => setValue(e.target.value)} error={errors.delivered_date} />
                : <TextareaInput label={action === 'reject' ? 'What should the factory correct?' : 'Reason (optional)'} required={action === 'reject'} value={value} onChange={(e) => setValue(e.target.value)} error={errors.reason} autoFocus />}
        </Modal>
    );
}
