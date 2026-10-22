import { useState } from 'react';
import { Link } from 'react-router-dom';
import { CheckCircle2, PackageCheck, Pencil, RotateCcw, Truck, Undo2, XCircle } from 'lucide-react';
import { useAuth } from '@/auth/AuthContext';
import { RawMaterialCancelDialog, RawMaterialOrderingDialog, RawMaterialRequestDialog } from './RawMaterialDialogs';
import { Badge } from '@/components/ui/Feedback';
import { Button } from '@/components/ui/Button';
import { DispatchDocumentsDialog, DispatchReasonDialog, DispatchSubmitDialog } from './DispatchDialogs';
import { formatDate, formatDateTime, formatNumber, statusTone, type Dispatch, type RawMaterialRequest, type TimelineEvent } from './types';

function Timeline({ events }: { events?: TimelineEvent[] }) {
    if (!events?.length) return null;
    return (
        <details className="mt-3 text-sm">
            <summary className="cursor-pointer text-xs font-medium text-slate-500">History ({events.length})</summary>
            <ol className="mt-2 space-y-1 border-l border-slate-200 pl-3">
                {events.map((e) => (
                    <li key={e.id} className="text-xs text-slate-600"><span className="text-slate-400">{formatDateTime(e.created_at)}</span> · <span className="font-medium">{e.actor_name}</span>: {e.description}</li>
                ))}
            </ol>
        </details>
    );
}

function Row({ label, value }: { label: string; value?: string | null }) {
    if (!value) return null;
    return <div><dt className="text-xs text-slate-500">{label}</dt><dd className="text-slate-900">{value}</dd></div>;
}

type DispatchAction = 'approve' | 'edit' | 'reject' | 'deliver' | 'withdraw' | 'resubmit';

export function DispatchCard({ dispatch: d, showOrder = false, can, onChanged }: {
    dispatch: Dispatch; showOrder?: boolean; can?: { create?: boolean; approve?: boolean }; onChanged?: () => void;
}) {
    const [action, setAction] = useState<DispatchAction | null>(null);
    const done = () => { setAction(null); onChanged?.(); };
    const actions: { key: DispatchAction; label: string; icon: JSX.Element; variant?: 'primary' | 'secondary' | 'ghost' }[] = [];
    if (can?.approve && d.status === 'Pending Approval') actions.push({ key: 'approve', label: 'Approve', icon: <CheckCircle2 className="h-4 w-4" />, variant: 'primary' }, { key: 'reject', label: 'Return to factory', icon: <XCircle className="h-4 w-4" /> });
    if (can?.approve && d.status === 'Approved') actions.push({ key: 'deliver', label: 'Record delivery', icon: <Truck className="h-4 w-4" /> });
    if (can?.approve && (d.status === 'Approved' || d.status === 'Delivered') && !d.is_legacy) actions.push({ key: 'edit', label: 'Edit details', icon: <Pencil className="h-4 w-4" /> });
    if (can?.create && d.status === 'Rejected') actions.push({ key: 'resubmit', label: 'Correct and resubmit', icon: <RotateCcw className="h-4 w-4" />, variant: 'primary' });
    if (can?.create && (d.status === 'Pending Approval' || d.status === 'Rejected')) actions.push({ key: 'withdraw', label: 'Withdraw', icon: <Undo2 className="h-4 w-4" />, variant: 'ghost' });
    const doc = d.document_type ? [d.document_type, d.document_number, d.document_date ? formatDate(d.document_date) : null, d.other_document_description].filter(Boolean).join(' · ') : null;
    return (
        <div className="rounded-md border border-slate-200 p-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="font-medium text-slate-900">
                    Dispatch #{d.dispatch_no} <span className="text-sm font-normal text-slate-500">({d.kind === 'full' ? 'full order' : 'partial'})</span>
                    {showOrder && d.order && <> · <Link to={`/orders/${d.order.id}`} className="text-brand-700 hover:underline">{d.order.order_no}</Link> <span className="text-sm font-normal text-slate-500">{d.order.customer_name}</span></>}
                </span>
                <span className="flex gap-1">{d.is_legacy && <Badge>Recorded before approvals</Badge>}<Badge tone={statusTone(d.status)}>{d.status}</Badge></span>
            </div>
            <dl className="mt-2 grid grid-cols-2 gap-2 text-sm sm:grid-cols-4">
                <Row label="Dispatch date" value={d.approved_dispatch_date ? formatDate(d.approved_dispatch_date) : d.proposed_dispatch_date ? `${formatDate(d.proposed_dispatch_date)} (proposed)` : null} />
                <Row label="Transporter" value={[d.transporter_name, d.transporter_contact].filter(Boolean).join(' · ') || null} />
                <Row label="Document" value={doc} />
                <Row label="LR" value={d.lr_number ? `${d.lr_number}${d.lr_date ? ` · ${formatDate(d.lr_date)}` : ''}` : null} />
                <Row label="E-Way bill" value={d.eway_bill_no} />
                <Row label="Delivered" value={d.delivered_date ? formatDate(d.delivered_date) : null} />
                <Row label="Submitted by" value={d.submitted_by_name} />
                <Row label="Approved by" value={d.approved_by_name} />
            </dl>
            {d.rejection_reason && <p className="mt-2 text-sm text-red-700">Rejected{d.rejected_by_name ? ` by ${d.rejected_by_name}` : ''}: {d.rejection_reason}</p>}
            {d.remarks && <p className="mt-2 text-sm text-slate-600">{d.remarks}</p>}
            <ul className="mt-2 divide-y divide-slate-100 rounded border border-slate-100 text-sm">
                {d.items.map((i) => (
                    <li key={i.id} className="flex justify-between gap-3 px-2 py-1">
                        <span className="truncate"><span className="font-mono text-xs">{i.product_code}</span>{i.lot_number ? ` · Lot ${i.lot_number}` : ''} — {i.description}</span>
                        <span className="shrink-0 tabular-nums">{formatNumber(i.quantity)} {i.unit}</span>
                    </li>
                ))}
            </ul>
            <Timeline events={d.events} />
            {actions.length > 0 && (
                <div className="mt-3 flex flex-wrap gap-2 border-t border-slate-100 pt-3">
                    {actions.map((a) => <Button key={a.key} size="sm" variant={a.variant ?? 'secondary'} icon={a.icon} onClick={() => setAction(a.key)}>{a.label}</Button>)}
                </div>
            )}
            {(action === 'approve' || action === 'edit') && <DispatchDocumentsDialog dispatch={d} mode={action} onClose={() => setAction(null)} onSaved={done} />}
            {(action === 'reject' || action === 'withdraw' || action === 'deliver') && <DispatchReasonDialog dispatch={d} action={action} onClose={() => setAction(null)} onSaved={done} />}
            {action === 'resubmit' && d.order && <DispatchSubmitDialog orderId={d.order.id} dispatch={d} onClose={() => setAction(null)} onSaved={done} />}
        </div>
    );
}

export function RawMaterialCard({ request: r, showOrder = false, can, onChanged }: {
    request: RawMaterialRequest; showOrder?: boolean; can?: { order?: boolean; cancel?: boolean }; onChanged?: () => void;
}) {
    const { user } = useAuth();
    const [action, setAction] = useState<'edit' | 'cancel' | 'order' | null>(null);
    const done = () => { setAction(null); onChanged?.(); };
    const p = r.purchase;
    const mine = user !== null && r.requested_by === user.id;
    const pending = r.status === 'Pending';
    return (
        <div className="rounded-md border border-slate-200 p-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="font-medium text-slate-900">
                    {r.number}
                    {showOrder && r.order && <> · <Link to={`/orders/${r.order.id}`} className="text-brand-700 hover:underline">{r.order.order_no}</Link> <span className="text-sm font-normal text-slate-500">{r.order.customer_name}</span></>}
                </span>
                <Badge tone={statusTone(r.status)}>{r.status}</Badge>
            </div>
            <p className="mt-1 text-xs text-slate-500">Requested by {r.requested_by_name} on {formatDateTime(r.created_at)}</p>
            <ul className="mt-2 divide-y divide-slate-100 rounded border border-slate-100 text-sm">
                {r.entries.map((e) => (
                    <li key={e.id} className="flex justify-between gap-3 px-2 py-1"><span>{e.material}{e.specification ? ` (${e.specification})` : ''}</span><span className="tabular-nums">{formatNumber(e.quantity)} {e.unit}</span></li>
                ))}
            </ul>
            {r.remarks && <p className="mt-2 text-sm text-slate-600">{r.remarks}</p>}
            {p && (
                <dl className="mt-2 grid grid-cols-2 gap-2 text-sm sm:grid-cols-4">
                    <Row label="Expected arrival" value={formatDate(p.expected_arrival_date)} />
                    <Row label="Vendor" value={p.no_details_required ? 'No details required' : [p.vendor_name, p.vendor_contact].filter(Boolean).join(' · ') || null} />
                    <Row label="Transporter" value={[p.transporter_name, p.transporter_contact].filter(Boolean).join(' · ') || null} />
                    <Row label="Freight" value={p.freight_payment_type} />
                    <Row label="Ordered by" value={p.ordered_by_name} />
                </dl>
            )}
            {r.cancellation_reason && <p className="mt-2 text-sm text-red-700">Cancelled{r.cancelled_by_name ? ` by ${r.cancelled_by_name}` : ''}: {r.cancellation_reason}</p>}
            <Timeline events={r.events} />
            {((mine && pending) || (can?.order && r.status !== 'Cancelled') || (can?.cancel && pending)) && (
                <div className="mt-3 flex flex-wrap gap-2 border-t border-slate-100 pt-3">
                    {can?.order && r.status !== 'Cancelled' && <Button size="sm" variant={p ? 'secondary' : 'primary'} icon={<PackageCheck className="h-4 w-4" />} onClick={() => setAction('order')}>{p ? 'Edit ordering details' : 'Mark as ordered'}</Button>}
                    {mine && pending && <Button size="sm" variant="secondary" icon={<Pencil className="h-4 w-4" />} onClick={() => setAction('edit')}>Change</Button>}
                    {(mine || can?.cancel) && pending && <Button size="sm" variant="ghost" icon={<XCircle className="h-4 w-4" />} onClick={() => setAction('cancel')}>Cancel request</Button>}
                </div>
            )}
            {action === 'edit' && <RawMaterialRequestDialog request={r} onClose={() => setAction(null)} onSaved={done} />}
            {action === 'order' && <RawMaterialOrderingDialog request={r} onClose={() => setAction(null)} onSaved={done} />}
            {action === 'cancel' && <RawMaterialCancelDialog request={r} onClose={() => setAction(null)} onSaved={done} />}
        </div>
    );
}
