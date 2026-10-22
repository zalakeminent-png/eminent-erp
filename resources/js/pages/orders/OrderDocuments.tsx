import { useState } from 'react';
import { Download, FileText, Pencil, Upload } from 'lucide-react';
import { Alert } from '@/components/ui/Feedback';
import { Button } from '@/components/ui/Button';
import { Modal } from '@/components/ui/Modal';
import { TextInput } from '@/components/ui/Form';
import { useToast } from '@/components/ui/Toast';
import { api, errorMessage, fieldErrors } from '@/lib/api';
import { downloadFile } from '@/lib/download';
import { formatBytes } from '@/pages/sales/types';
import { DeleteButton } from '@/pages/stock/components';
import { formatDateTime, type OrderDetails } from './types';

type Doc = NonNullable<OrderDetails['documents']>[number];
const ACCEPT = '.pdf,.jpg,.jpeg,.png,.xls,.xlsx';

/** Office: files attached to the order. */
export function OrderDocuments({ order, onChanged }: { order: OrderDetails; onChanged: () => void }) {
    const toast = useToast();
    const docs = order.documents ?? [];
    const [editing, setEditing] = useState<Doc | 'new' | null>(null);
    return (
        <div className="space-y-3">
            <div className="flex justify-end"><Button icon={<Upload className="h-4 w-4" />} onClick={() => setEditing('new')}>Upload document</Button></div>
            {docs.length === 0 ? <p className="py-6 text-center text-sm text-slate-500">No documents attached.</p> : (
                <ul className="divide-y divide-slate-100 rounded-md border border-slate-200">
                    {docs.map((d) => (
                        <li key={d.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
                            <span className="flex min-w-0 items-center gap-2">
                                <FileText className="h-4 w-4 shrink-0 text-slate-400" />
                                <span className="min-w-0">
                                    <span className="block font-medium text-slate-900">{d.name}</span>
                                    <span className="block truncate text-xs text-slate-500">
                                        {d.original_name} {formatBytes(d.size)} · {d.updated_by_name ?? d.uploaded_by_name ?? ''} {formatDateTime(d.updated_at ?? d.uploaded_at)}
                                    </span>
                                </span>
                            </span>
                            <span className="flex shrink-0">
                                <Button variant="ghost" size="sm" aria-label={`Download ${d.name}`} icon={<Download className="h-4 w-4" />}
                                    onClick={() => downloadFile(`/order-documents/${d.id}/download`, undefined, d.original_name).catch((err) => toast.error(errorMessage(err, 'Download failed.')))} />
                                <Button variant="ghost" size="sm" aria-label={`Edit ${d.name}`} icon={<Pencil className="h-4 w-4" />} onClick={() => setEditing(d)} />
                                <DeleteButton url={`/order-documents/${d.id}`} label={d.name} onDeleted={onChanged} message={<>Delete <strong>{d.name}</strong> ({d.original_name})?</>} />
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {editing && <DocumentDialog orderId={order.id} document={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); onChanged(); }} />}
        </div>
    );
}

function DocumentDialog({ orderId, document, onClose, onSaved }: { orderId: number; document: Doc | null; onClose: () => void; onSaved: () => void }) {
    const toast = useToast();
    const [name, setName] = useState(document?.name ?? '');
    const [file, setFile] = useState<File | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const save = async () => {
        const body = new FormData();
        body.append('name', name);
        if (file) body.append('file', file);
        setSaving(true);
        try {
            const { data } = await api.post<{ message: string }>(document ? `/order-documents/${document.id}` : `/orders/${orderId}/documents`, body);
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
    return (
        <Modal open title={document ? `Edit ${document.name}` : 'Upload document'} onClose={onClose}
            footer={<><Button variant="secondary" onClick={onClose}>Cancel</Button><Button loading={saving} disabled={!name.trim() || (!document && !file)} onClick={save}>{document ? 'Save' : 'Upload'}</Button></>}>
            <div className="space-y-4">
                <TextInput label="Document name" required value={name} onChange={(e) => setName(e.target.value)} error={errors.name} maxLength={150} placeholder="e.g. Customer PO" autoFocus />
                <label className="flex cursor-pointer items-center gap-3 rounded-md border-2 border-dashed border-slate-300 p-4 hover:border-brand-400">
                    <Upload className="h-5 w-5 text-slate-400" aria-hidden="true" />
                    <span className="text-sm">{file ? file.name : document ? 'Replace the file (optional)' : 'Choose a file'}</span>
                    <input type="file" accept={ACCEPT} className="sr-only" aria-label="Document file" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
                </label>
                <p className="text-xs text-slate-500">PDF, JPG, PNG, XLS or XLSX, up to 10 MB.</p>
                {errors.file && <Alert tone="danger">{errors.file}</Alert>}
            </div>
        </Modal>
    );
}
