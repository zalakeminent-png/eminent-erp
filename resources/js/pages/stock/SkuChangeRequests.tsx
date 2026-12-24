import { useState } from 'react';
import { useAuth } from '@/auth/AuthContext';
import { useApi } from '@/hooks/useApi';
import { Alert, Badge, EmptyState } from '@/components/ui/Feedback';
import { Button } from '@/components/ui/Button';
import { Modal } from '@/components/ui/Modal';
import { TextareaInput } from '@/components/ui/Form';
import { LoadingBlock } from '@/components/ui/Spinner';
import { useToast } from '@/components/ui/Toast';
import { api, errorMessage, fieldErrors } from '@/lib/api';
import { formatDateTime } from '@/lib/format';

export interface SkuChangeRequest {
    id: number;
    type: 'create' | 'update';
    status: 'pending' | 'approved' | 'rejected' | 'cancelled';
    sku_code: string;
    changes: { field: string; label: string; from: string | null; to: string | null }[];
    requested_by: string | null;
    requested_by_id: number | null;
    requested_at: string | null;
    reviewed_by: string | null;
    reviewed_at: string | null;
    review_note: string | null;
}

interface Result { data: SkuChangeRequest[]; pending_count: number }

const tones = { pending: 'warning', approved: 'success', rejected: 'danger', cancelled: 'neutral' } as const;

/** Pending count for the SKU Master header button. */
export function usePendingSkuRequests() {
    const { can } = useAuth();
    const enabled = can('skus.approve') || can('skus.propose');
    return useApi<Result>(enabled ? '/sku-change-requests' : null, { status: 'pending' });
}

export function SkuChangeRequestsDialog({ onClose, onChanged }: { onClose: () => void; onChanged: () => void }) {
    const { can, user } = useAuth();
    const toast = useToast();
    const reviewer = can('skus.approve');
    const [status, setStatus] = useState<'pending' | 'all'>('pending');
    const { data, loading, error, reload } = useApi<Result>('/sku-change-requests', { status });
    const [rejecting, setRejecting] = useState<SkuChangeRequest | null>(null);
    const [note, setNote] = useState('');
    const [noteError, setNoteError] = useState<string>();
    const [busy, setBusy] = useState<number | null>(null);

    const act = async (r: SkuChangeRequest, action: 'approve' | 'reject' | 'cancel', body?: object) => {
        setBusy(r.id);
        try {
            const { data: res } = await api.post<{ message: string }>(`/sku-change-requests/${r.id}/${action}`, body);
            toast.success(res.message);
            setRejecting(null);
            setNote('');
            reload();
            onChanged();
        } catch (err) {
            const fe = fieldErrors(err);
            if (action === 'reject' && fe.note) setNoteError(fe.note);
            else toast.error(errorMessage(err));
        } finally {
            setBusy(null);
        }
    };

    return (
        <Modal open size="lg" title={reviewer ? 'SKU change requests' : 'My SKU change requests'} onClose={onClose} footer={<Button variant="secondary" onClick={onClose}>Close</Button>}>
            <div className="mb-3 flex gap-2">
                <Button size="sm" variant={status === 'pending' ? 'primary' : 'secondary'} onClick={() => setStatus('pending')}>Waiting for approval</Button>
                <Button size="sm" variant={status === 'all' ? 'primary' : 'secondary'} onClick={() => setStatus('all')}>All</Button>
            </div>
            {error ? <Alert tone="danger">{error}</Alert> : loading && !data ? <LoadingBlock /> : data && data.data.length === 0 ? (
                <EmptyState title={status === 'pending' ? 'Nothing is waiting for approval' : 'No change requests yet'} />
            ) : (
                <ul className="space-y-3">
                    {data?.data.map((r) => (
                        <li key={r.id} className="rounded-md border border-slate-200 p-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <p className="font-medium text-slate-900">
                                    <span className="font-mono text-xs font-semibold">{r.sku_code}</span>
                                    <span className="ml-2 text-sm text-slate-600">{r.type === 'create' ? 'New SKU' : 'Change'}</span>
                                </p>
                                <Badge tone={tones[r.status]}>{r.status[0].toUpperCase() + r.status.slice(1)}</Badge>
                            </div>
                            <p className="text-xs text-slate-500">Requested by {r.requested_by ?? 'unknown'} · {formatDateTime(r.requested_at)}</p>
                            <table className="mt-2 w-full text-sm">
                                <tbody className="divide-y divide-slate-100">
                                    {r.changes.map((c) => (
                                        <tr key={c.field}>
                                            <td className="w-32 py-1 pr-2 text-slate-500">{c.label}</td>
                                            <td className="py-1">
                                                {r.type === 'update' && <span className="mr-2 text-slate-400 line-through">{c.from ?? '—'}</span>}
                                                <span className="font-medium text-slate-900">{c.to ?? '—'}</span>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                            {r.status !== 'pending' && r.reviewed_at && (
                                <p className="mt-2 text-xs text-slate-500">{r.status === 'cancelled' ? 'Cancelled' : `${r.status === 'approved' ? 'Approved' : 'Rejected'} by ${r.reviewed_by ?? 'admin'}`} · {formatDateTime(r.reviewed_at)}{r.review_note ? ` — ${r.review_note}` : ''}</p>
                            )}
                            {r.status === 'pending' && (
                                <div className="mt-3 flex justify-end gap-2">
                                    {r.requested_by_id === user?.id && <Button size="sm" variant="secondary" loading={busy === r.id} onClick={() => act(r, 'cancel')}>Cancel request</Button>}
                                    {reviewer && <Button size="sm" variant="secondary" onClick={() => { setRejecting(r); setNote(''); setNoteError(undefined); }}>Reject</Button>}
                                    {reviewer && <Button size="sm" loading={busy === r.id && !rejecting} onClick={() => act(r, 'approve')}>Approve</Button>}
                                </div>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {rejecting && (
                <Modal open size="md" title={`Reject ${rejecting.sku_code}`} onClose={() => setRejecting(null)}
                    footer={<><Button variant="secondary" onClick={() => setRejecting(null)}>Back</Button><Button variant="danger" loading={busy === rejecting.id} onClick={() => act(rejecting, 'reject', { note })}>Reject</Button></>}>
                    <TextareaInput label="Reason" required value={note} onChange={(e) => setNote(e.target.value)} error={noteError} rows={3} maxLength={500} hint="Shown to the person who asked for the change." />
                </Modal>
            )}
        </Modal>
    );
}
