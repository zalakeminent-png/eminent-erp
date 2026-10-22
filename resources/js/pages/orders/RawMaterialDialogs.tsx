import { useState } from 'react';
import { Plus, Trash2 } from 'lucide-react';
import { useApi } from '@/hooks/useApi';
import { Alert } from '@/components/ui/Feedback';
import { Button } from '@/components/ui/Button';
import { Modal } from '@/components/ui/Modal';
import { Checkbox, SelectInput, TextInput, TextareaInput } from '@/components/ui/Form';
import { useToast } from '@/components/ui/Toast';
import { api, errorMessage, fieldErrors } from '@/lib/api';
import type { RawMaterialRequest } from './types';

interface Options {
    units: string[];
    materials: string[];
    vendors: string[];
    transporters: string[];
    freight_types: Record<string, string>;
}

function useOptions() {
    return useApi<{ data: Options }>('/raw-material-requests/form-options').data?.data;
}

function useSave(onSaved: () => void) {
    const toast = useToast();
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const run = async (request: () => Promise<{ data: { message: string } }>) => {
        setSaving(true);
        setErrors({});
        try {
            const { data } = await request();
            toast.success(data.message);
            onSaved();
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

interface Entry { key: string; id?: string; material: string; specification: string; quantity: string; unit: string }
let n = 0;
const blank = (): Entry => ({ key: `e${++n}`, material: '', specification: '', quantity: '', unit: 'Kgs' });

/** Factory: raise a request for an order, or change a pending one. */
export function RawMaterialRequestDialog({ orderId, request, onClose, onSaved }: { orderId?: number; request?: RawMaterialRequest; onClose: () => void; onSaved: () => void }) {
    const options = useOptions();
    const { errors, saving, run } = useSave(onSaved);
    const [entries, setEntries] = useState<Entry[]>(() => request?.entries.length
        ? request.entries.map((e) => ({ key: e.id, id: e.id, material: e.material, specification: e.specification ?? '', quantity: String(e.quantity), unit: e.unit }))
        : [blank()]);
    const [remarks, setRemarks] = useState(request?.remarks ?? '');
    const update = (key: string, patch: Partial<Entry>) => setEntries((es) => es.map((e) => (e.key === key ? { ...e, ...patch } : e)));
    const submit = () => {
        const payload = { entries: entries.map(({ id, material, specification, quantity, unit }) => ({ id, material, specification, quantity, unit })), remarks };
        run(() => request ? api.put(`/raw-material-requests/${request.id}`, payload) : api.post(`/orders/${orderId}/raw-material-requests`, payload));
    };

    return (
        <Modal open size="lg" title={request ? `Change ${request.number}` : 'Request raw material'} onClose={onClose}
            footer={<><Button variant="secondary" onClick={onClose}>Cancel</Button><Button loading={saving} onClick={submit}>{request ? 'Save changes' : 'Send request'}</Button></>}>
            <div className="space-y-3">
                {errors.entries && <Alert tone="danger">{errors.entries}</Alert>}
                {entries.map((e, i) => (
                    <div key={e.key} className="grid grid-cols-2 items-end gap-2 rounded-md border border-slate-200 p-3 sm:grid-cols-[2fr_2fr_1fr_1fr_auto]">
                        <TextInput label="Material" required list="rmr-materials" value={e.material} onChange={(ev) => update(e.key, { material: ev.target.value })} error={errors[`entries.${i}.material`]} placeholder="e.g. SS 304" />
                        <TextInput label="Specification" value={e.specification} onChange={(ev) => update(e.key, { specification: ev.target.value })} placeholder="e.g. 2MM sheet" />
                        <TextInput label="Quantity" required inputMode="decimal" value={e.quantity} onChange={(ev) => update(e.key, { quantity: ev.target.value })} error={errors[`entries.${i}.quantity`]} />
                        <SelectInput label="Unit" required value={e.unit} onChange={(ev) => update(e.key, { unit: ev.target.value })} error={errors[`entries.${i}.unit`]}>
                            {(options?.units ?? ['Kgs']).map((u) => <option key={u} value={u}>{u}</option>)}
                        </SelectInput>
                        <Button variant="ghost" size="sm" aria-label={`Remove material ${i + 1}`} disabled={entries.length === 1} icon={<Trash2 className="h-4 w-4 text-red-500" />}
                            onClick={() => setEntries((es) => es.filter((x) => x.key !== e.key))} />
                    </div>
                ))}
                <Button variant="secondary" size="sm" icon={<Plus className="h-4 w-4" />} onClick={() => setEntries((es) => [...es, blank()])}>Add material</Button>
                <TextareaInput label="Remarks" rows={2} value={remarks} onChange={(e) => setRemarks(e.target.value)} error={errors.remarks} />
                <datalist id="rmr-materials">{options?.materials.map((m) => <option key={m} value={m} />)}</datalist>
            </div>
        </Modal>
    );
}

/** Office: record (or change) how the material was ordered. */
export function RawMaterialOrderingDialog({ request, onClose, onSaved }: { request: RawMaterialRequest; onClose: () => void; onSaved: () => void }) {
    const options = useOptions();
    const { errors, saving, run } = useSave(onSaved);
    const p = request.purchase;
    const [form, setForm] = useState({
        no_details_required: p?.no_details_required ?? false, expected_arrival_date: p?.expected_arrival_date ?? '',
        vendor_name: p?.vendor_name ?? '', vendor_contact: p?.vendor_contact ?? '', transporter_name: p?.transporter_name ?? '',
        transporter_contact: p?.transporter_contact ?? '', freight_payment_type: p?.freight_payment_type ?? '',
    });
    const set = (k: keyof typeof form, v: string | boolean) => setForm((f) => ({ ...f, [k]: v }));
    const submit = () => run(() => api.put(`/raw-material-requests/${request.id}/ordering`, { ...form, freight_payment_type: form.freight_payment_type || null }));

    return (
        <Modal open size="lg" title={p ? `Ordering details of ${request.number}` : `Mark ${request.number} as ordered`} onClose={onClose}
            footer={<><Button variant="secondary" onClick={onClose}>Cancel</Button><Button loading={saving} onClick={submit}>{p ? 'Save changes' : 'Mark as ordered'}</Button></>}>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <TextInput label="Expected date of arrival" type="date" required value={form.expected_arrival_date} onChange={(e) => set('expected_arrival_date', e.target.value)} error={errors.expected_arrival_date} />
                <Checkbox className="self-end pb-2" label="No details required" description="Vendor, transport and freight are not recorded." checked={form.no_details_required} onChange={(e) => set('no_details_required', e.target.checked)} />
                {!form.no_details_required && <>
                    <TextInput label="Vendor" list="rmr-vendors" value={form.vendor_name} onChange={(e) => set('vendor_name', e.target.value)} error={errors.vendor_name} />
                    <TextInput label="Vendor contact" value={form.vendor_contact} onChange={(e) => set('vendor_contact', e.target.value)} error={errors.vendor_contact} />
                    <TextInput label="Transporter" list="rmr-transporters" value={form.transporter_name} onChange={(e) => set('transporter_name', e.target.value)} error={errors.transporter_name} />
                    <TextInput label="Transporter contact" value={form.transporter_contact} onChange={(e) => set('transporter_contact', e.target.value)} error={errors.transporter_contact} />
                    <SelectInput label="Freight" value={form.freight_payment_type} onChange={(e) => set('freight_payment_type', e.target.value)} error={errors.freight_payment_type}>
                        <option value="">Not set</option>
                        {Object.entries(options?.freight_types ?? {}).map(([k, label]) => <option key={k} value={k}>{label}</option>)}
                    </SelectInput>
                </>}
                <datalist id="rmr-vendors">{options?.vendors.map((v) => <option key={v} value={v} />)}</datalist>
                <datalist id="rmr-transporters">{options?.transporters.map((t) => <option key={t} value={t} />)}</datalist>
            </div>
        </Modal>
    );
}

export function RawMaterialCancelDialog({ request, onClose, onSaved }: { request: RawMaterialRequest; onClose: () => void; onSaved: () => void }) {
    const { errors, saving, run } = useSave(onSaved);
    const [reason, setReason] = useState('');
    return (
        <Modal open title={`Cancel ${request.number}`} onClose={onClose}
            footer={<><Button variant="secondary" onClick={onClose}>Keep request</Button><Button variant="danger" loading={saving} onClick={() => run(() => api.post(`/raw-material-requests/${request.id}/cancel`, { reason }))}>Cancel request</Button></>}>
            <TextareaInput label="Reason (optional)" value={reason} onChange={(e) => setReason(e.target.value)} error={errors.reason} autoFocus />
        </Modal>
    );
}
