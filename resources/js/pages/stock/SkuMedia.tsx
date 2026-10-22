import { useState } from 'react';
import { Download, FileText, ImageOff, Pencil, Upload } from 'lucide-react';
import { useAuth } from '@/auth/AuthContext';
import { Alert } from '@/components/ui/Feedback';
import { Button } from '@/components/ui/Button';
import { TextInput } from '@/components/ui/Form';
import { useToast } from '@/components/ui/Toast';
import { api, errorMessage, fieldErrors } from '@/lib/api';
import { downloadFile } from '@/lib/download';
import { formatBytes } from '@/pages/sales/types';
import { DeleteButton } from './components';
import type { Sku, SkuDrawing } from './types';

const DRAWING_ACCEPT = '.pdf,.jpg,.jpeg,.png,.dwg,.dxf';

/** Product image and revisioned drawings, shown in the SKU details dialog. */
export function SkuMedia({ sku, drawings, onChanged }: { sku: Sku; drawings: SkuDrawing[]; onChanged: () => void }) {
    const { can } = useAuth();
    const toast = useToast();
    const canEdit = can('skus.update');
    const [imageBusy, setImageBusy] = useState(false);

    const uploadImage = async (file: File | undefined) => {
        if (!file) return;
        setImageBusy(true);
        try {
            const body = new FormData();
            body.append('image', file);
            const { data } = await api.post<{ message: string }>(`/skus/${sku.id}/image`, body);
            toast.success(data.message);
            onChanged();
        } catch (err) {
            toast.error(fieldErrors(err).image ?? errorMessage(err));
        } finally {
            setImageBusy(false);
        }
    };

    const removeImage = async () => {
        setImageBusy(true);
        try {
            const { data } = await api.delete<{ message: string }>(`/skus/${sku.id}/image`);
            toast.success(data.message);
            onChanged();
        } catch (err) {
            toast.error(errorMessage(err));
        } finally {
            setImageBusy(false);
        }
    };

    return (
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-[10rem_1fr]">
            <div>
                <p className="mb-2 text-sm font-medium text-slate-700">Image</p>
                {sku.image_url
                    ? <a href={sku.image_url} target="_blank" rel="noreferrer"><img src={sku.image_url} alt={sku.product_name} className="h-32 w-full rounded-md border border-slate-200 object-contain" /></a>
                    : <div className="flex h-32 items-center justify-center rounded-md border border-dashed border-slate-300 text-slate-400"><ImageOff className="h-6 w-6" /></div>}
                {canEdit && (
                    <div className="mt-2 flex gap-1">
                        <label className="inline-flex cursor-pointer items-center gap-1 rounded-md px-2 py-1 text-xs font-medium text-brand-700 hover:bg-brand-50">
                            <Upload className="h-3.5 w-3.5" /> {imageBusy ? 'Saving…' : sku.image_url ? 'Replace' : 'Upload'}
                            <input type="file" accept="image/png,image/jpeg,image/webp" className="sr-only" aria-label="Product image" disabled={imageBusy}
                                onChange={(e) => { uploadImage(e.target.files?.[0]); e.target.value = ''; }} />
                        </label>
                        {sku.image_url && <Button variant="ghost" size="sm" disabled={imageBusy} onClick={removeImage}>Remove</Button>}
                    </div>
                )}
            </div>
            <Drawings sku={sku} drawings={drawings} canEdit={canEdit} onChanged={onChanged} />
        </div>
    );
}

function Drawings({ sku, drawings, canEdit, onChanged }: { sku: Sku; drawings: SkuDrawing[]; canEdit: boolean; onChanged: () => void }) {
    const toast = useToast();
    const [editing, setEditing] = useState<SkuDrawing | 'new' | null>(null);
    const [revision, setRevision] = useState('');
    const [file, setFile] = useState<File | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    const open = (target: SkuDrawing | 'new') => {
        setEditing(target);
        setRevision(target === 'new' ? (drawings.length ? '' : 'R0') : target.revision);
        setFile(null);
        setError(null);
    };

    const save = async () => {
        if (!editing) return;
        setSaving(true);
        setError(null);
        try {
            const body = new FormData();
            body.append('revision', revision.trim());
            if (file) body.append('file', file);
            const url = editing === 'new' ? `/skus/${sku.id}/drawings` : `/sku-drawings/${editing.id}`;
            const { data } = await api.post<{ message: string }>(url, body);
            toast.success(data.message);
            setEditing(null);
            onChanged();
        } catch (err) {
            const fe = fieldErrors(err);
            setError(Object.values(fe)[0] ?? errorMessage(err));
        } finally {
            setSaving(false);
        }
    };

    return (
        <div>
            <div className="mb-2 flex items-center justify-between">
                <p className="text-sm font-medium text-slate-700">Drawings</p>
                {canEdit && !editing && <Button variant="ghost" size="sm" icon={<Upload className="h-4 w-4" />} onClick={() => open('new')}>Add drawing</Button>}
            </div>
            {drawings.length === 0 && !editing ? <p className="text-sm text-slate-500">No drawings uploaded.</p> : (
                <ul className="divide-y divide-slate-100 rounded-md border border-slate-200">
                    {drawings.map((d) => (
                        <li key={d.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
                            <span className="flex min-w-0 items-center gap-2">
                                <FileText className="h-4 w-4 shrink-0 text-slate-400" />
                                <span className="min-w-0">
                                    <span className="block font-medium text-slate-900">Rev {d.revision}</span>
                                    <span className="block truncate text-xs text-slate-500">
                                        {d.file_name} {formatBytes(d.size)}
                                        {d.updated_by ? ` · ${d.updated_by}` : ''}{d.updated_at ? `, ${new Date(d.updated_at).toLocaleDateString()}` : ''}
                                    </span>
                                </span>
                            </span>
                            <span className="flex shrink-0">
                                <Button variant="ghost" size="sm" aria-label={`Download ${d.file_name}`} icon={<Download className="h-4 w-4" />}
                                    onClick={() => downloadFile(`/sku-drawings/${d.id}/download`, undefined, d.file_name).catch((err) => toast.error(errorMessage(err, 'Download failed.')))} />
                                {canEdit && <Button variant="ghost" size="sm" aria-label={`Edit revision ${d.revision}`} icon={<Pencil className="h-4 w-4" />} onClick={() => open(d)} />}
                                {canEdit && <DeleteButton url={`/sku-drawings/${d.id}`} label={d.file_name} onDeleted={onChanged} message={<>Delete drawing <strong>Rev {d.revision}</strong> ({d.file_name})?</>} />}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {editing && (
                <div className="mt-3 space-y-3 rounded-md border border-dashed border-slate-300 p-3">
                    <div className="grid grid-cols-1 items-end gap-3 sm:grid-cols-[8rem_1fr]">
                        <TextInput label="Revision" required value={revision} onChange={(e) => setRevision(e.target.value)} maxLength={30} placeholder="R0" autoFocus />
                        <label className="inline-flex h-10 cursor-pointer items-center gap-2 rounded-md border border-slate-300 bg-white px-3 text-sm font-medium text-slate-700 hover:bg-slate-50">
                            <Upload className="h-4 w-4 shrink-0" />
                            <span className="truncate">{file ? file.name : editing === 'new' ? 'Choose file' : 'Replace file (optional)'}</span>
                            <input type="file" accept={DRAWING_ACCEPT} className="sr-only" aria-label="Drawing file" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
                        </label>
                    </div>
                    <p className="text-xs text-slate-500">PDF, JPG, PNG, DWG or DXF, up to 20 MB.</p>
                    {error && <Alert tone="danger">{error}</Alert>}
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" size="sm" onClick={() => setEditing(null)}>Cancel</Button>
                        <Button size="sm" loading={saving} disabled={!revision.trim() || (editing === 'new' && !file)} onClick={save}>Save drawing</Button>
                    </div>
                </div>
            )}
        </div>
    );
}
