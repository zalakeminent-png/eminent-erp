import { useMemo } from 'react';
import { Copy, Package, Plus, Trash2 } from 'lucide-react';
import { Badge } from '@/components/ui/Feedback';
import { Button } from '@/components/ui/Button';
import { useToast } from '@/components/ui/Toast';
import { cx } from '@/lib/format';
import type { PackingBox, PackingBoxContent } from './legacyTypes';
import { computeBoxWeights, computePcsPerBox, getSuggestionForSku, newBox, renumberBoxes, sumPackedForItem, validateSingleBox, type PendingRow } from './packingHelpers';

const num = 'h-9 w-full rounded-md border border-slate-300 bg-white px-2 text-right text-sm tabular-nums disabled:bg-slate-50';
const pad = (n: number) => String(n).padStart(2, '0');

/** Box-wise packing (ported from OrderFlow): what is left to pack, then each box with its products and weights. */
export function PackingEditor({ rows, boxes, onChange, readOnly }: { rows: PendingRow[]; boxes: PackingBox[]; onChange: (boxes: PackingBox[]) => void; readOnly: boolean }) {
    const toast = useToast();
    const packed = useMemo(() => new Map(rows.map((r) => [r.itemId, sumPackedForItem(boxes, r.itemId)])), [rows, boxes]);
    const totals = useMemo(() => {
        const w = boxes.map(computeBoxWeights);
        return { net: w.reduce((s, x) => s + x.net, 0), gross: w.reduce((s, x) => s + x.gross, 0) };
    }, [boxes]);
    const lastComplete = boxes.length === 0 || validateSingleBox(boxes[boxes.length - 1]) === null;

    const updateBox = (idx: number, patch: Partial<PackingBox>) => onChange(boxes.map((b, i) => (i === idx ? { ...b, ...patch } : b)));

    const addBox = () => {
        if (!lastComplete) {
            toast.error(validateSingleBox(boxes[boxes.length - 1]) ?? `Complete box ${pad(boxes.length)} first.`);
            return;
        }
        onChange([...boxes, newBox(boxes.length + 1)]);
    };

    const copyFromPrevious = (idx: number, what: 'dims' | 'weights') => {
        const prev = boxes[idx - 1];
        if (what === 'dims') return updateBox(idx, { length: prev.length, breadth: prev.breadth, height: prev.height });
        const first = prev.contents[0];
        updateBox(idx, {
            contents: boxes[idx].contents.map((c) => {
                const match = prev.contents.find((p) => p.productCode === c.productCode) ?? first;
                return match ? { ...c, netWeight: match.netWeight ?? c.netWeight, grossWeight: match.grossWeight ?? c.grossWeight } : c;
            }),
        });
    };

    const addContent = (idx: number) => {
        const row = rows.find((r) => r.totalQty - (packed.get(r.itemId) ?? 0) > 0) ?? rows[0];
        if (!row) return;
        const box = boxes[idx];
        const s = getSuggestionForSku(row.productCode);
        const content: PackingBoxContent = {
            itemId: row.itemId, productCode: row.productCode, description: row.description, quantity: 0, unit: row.unit, isPrimer: row.isPrimer,
            netWeight: s ? s.netWeight : 0, grossWeight: s ? s.grossWeight : 0,
        };
        const patch: Partial<PackingBox> = { contents: [...box.contents, content] };
        if (box.contents.length === 0 && !box.length && !box.breadth && !box.height && s) {
            Object.assign(patch, { length: s.length, breadth: s.breadth, height: s.height });
        }
        updateBox(idx, patch);
    };

    const updateContent = (bIdx: number, cIdx: number, patch: Partial<PackingBoxContent>) => {
        const contents = boxes[bIdx].contents.map((c, i) => (i === cIdx ? { ...c, ...patch } : c));
        if (patch.itemId) {
            const row = rows.find((r) => r.itemId === patch.itemId);
            if (row) contents[cIdx] = { ...contents[cIdx], productCode: row.productCode, description: row.description, unit: row.unit, isPrimer: row.isPrimer };
        }
        if (patch.quantity !== undefined || patch.itemId !== undefined) {
            const target = contents[cIdx];
            const elsewhere = boxes.reduce((s, b, i) => (i === bIdx ? s : s + b.contents.filter((c) => c.itemId === target.itemId).reduce((a, c) => a + (Number(c.quantity) || 0), 0)), 0);
            const here = contents.filter((c) => c.itemId === target.itemId).reduce((a, c) => a + (Number(c.quantity) || 0), 0);
            const row = rows.find((r) => r.itemId === target.itemId);
            if (row && elsewhere + here > row.totalQty) {
                toast.error(`Only ${row.totalQty} ${row.unit} of ${row.productCode} are to be packed.`);
                return;
            }
        }
        updateBox(bIdx, { contents });
    };

    return (
        <div className="space-y-4">
            <div>
                <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">To pack</p>
                <div className="overflow-x-auto rounded-md border border-slate-200">
                    <table className="min-w-full text-sm">
                        <thead className="bg-slate-50 text-left text-xs text-slate-500">
                            <tr><th className="px-3 py-2">Product</th><th className="px-3 py-2 text-right">Total</th><th className="px-3 py-2 text-right">Packed</th><th className="px-3 py-2 text-right">Remaining</th><th className="px-3 py-2">Unit</th></tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {rows.map((r) => {
                                const remaining = r.totalQty - (packed.get(r.itemId) ?? 0);
                                return (
                                    <tr key={r.itemId}>
                                        <td className="px-3 py-1.5"><span className="font-mono text-xs font-semibold">{r.productCode}</span>{r.isPrimer && <Badge className="ml-1">Primer</Badge>}<span className="block max-w-sm truncate text-xs text-slate-500">{r.description}</span></td>
                                        <td className="px-3 py-1.5 text-right tabular-nums">{r.totalQty}</td>
                                        <td className="px-3 py-1.5 text-right tabular-nums">{packed.get(r.itemId) ?? 0}</td>
                                        <td className={cx('px-3 py-1.5 text-right font-semibold tabular-nums', remaining < 0 ? 'text-red-600' : remaining === 0 ? 'text-emerald-600' : '')}>{remaining}</td>
                                        <td className="px-3 py-1.5">{r.unit}</td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            </div>

            <div>
                <div className="mb-2 flex items-center justify-between">
                    <p className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-slate-500"><Package className="h-3.5 w-3.5" />Boxes</p>
                    {!readOnly && <Button type="button" size="sm" variant="secondary" icon={<Plus className="h-4 w-4" />} onClick={addBox}>Add box</Button>}
                </div>
                {boxes.length === 0 && <p className="rounded-md border border-dashed border-slate-300 py-4 text-center text-sm text-slate-500">No boxes yet.{!readOnly && ' Click "Add box" to start packing.'}</p>}
                <div className="space-y-3">
                    {boxes.map((box, bIdx) => {
                        const w = computeBoxWeights(box);
                        return (
                            <div key={box.id} className="space-y-3 rounded-md border border-slate-200 bg-slate-50/60 p-3">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Badge tone="brand">Box No. {pad(bIdx + 1)}</Badge>
                                        {bIdx > 0 && !readOnly && <>
                                            <Button type="button" size="sm" variant="ghost" icon={<Copy className="h-3.5 w-3.5" />} onClick={() => copyFromPrevious(bIdx, 'dims')}>Same size as above</Button>
                                            <Button type="button" size="sm" variant="ghost" icon={<Copy className="h-3.5 w-3.5" />} onClick={() => copyFromPrevious(bIdx, 'weights')}>Same weights as above</Button>
                                        </>}
                                    </div>
                                    {!readOnly && <Button type="button" size="sm" variant="ghost" aria-label={`Remove box ${bIdx + 1}`} icon={<Trash2 className="h-4 w-4 text-red-500" />} onClick={() => onChange(renumberBoxes(boxes.filter((_, i) => i !== bIdx)))} />}
                                </div>
                                <div className="grid grid-cols-3 gap-2 sm:max-w-md">
                                    {(['length', 'breadth', 'height'] as const).map((f) => (
                                        <label key={f} className="text-xs text-slate-600">{f[0].toUpperCase()} (cm)
                                            <input type="number" min={0} step={0.01} aria-label={`Box ${bIdx + 1} ${f}`} disabled={readOnly} value={box[f] || ''}
                                                onChange={(e) => updateBox(bIdx, { [f]: Number(e.target.value) })} className={num} />
                                        </label>
                                    ))}
                                </div>
                                <div className="overflow-x-auto rounded-md border border-slate-200 bg-white">
                                    <table className="min-w-full text-sm">
                                        <thead className="bg-slate-50 text-left text-xs text-slate-500">
                                            <tr><th className="px-2 py-1.5">Product</th><th className="w-24 px-2 py-1.5 text-right">Qty</th><th className="w-14 px-2 py-1.5">Unit</th><th className="w-28 px-2 py-1.5 text-right">Net kg</th><th className="w-28 px-2 py-1.5 text-right">Gross kg</th><th className="w-10" /></tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100">
                                            {box.contents.map((c, cIdx) => {
                                                const noQty = !c.quantity || c.quantity <= 0;
                                                const grossLow = (c.grossWeight ?? 0) > 0 && (c.netWeight ?? 0) > 0 && (c.grossWeight ?? 0) < (c.netWeight ?? 0);
                                                return (
                                                    <tr key={cIdx}>
                                                        <td className="px-2 py-1">
                                                            <select aria-label={`Box ${bIdx + 1} product ${cIdx + 1}`} disabled={readOnly} value={c.itemId} onChange={(e) => updateContent(bIdx, cIdx, { itemId: e.target.value })}
                                                                className="h-9 w-full min-w-[14rem] rounded-md border border-slate-300 bg-white px-2 text-sm">
                                                                {rows.map((r) => <option key={r.itemId} value={r.itemId}>{r.productCode}{r.isPrimer ? ' (Primer)' : ''} — {r.description}</option>)}
                                                            </select>
                                                        </td>
                                                        <td className="px-2 py-1"><input type="number" min={0} step={0.01} aria-label={`Box ${bIdx + 1} quantity ${cIdx + 1}`} disabled={readOnly} value={c.quantity || ''} onChange={(e) => updateContent(bIdx, cIdx, { quantity: Number(e.target.value) })} className={num} /></td>
                                                        <td className="px-2 py-1 text-xs">{c.unit}</td>
                                                        <td className="px-2 py-1"><input type="number" min={0} step={0.01} aria-label={`Box ${bIdx + 1} net weight ${cIdx + 1}`} disabled={readOnly || noQty} title={noQty ? 'Enter the quantity first' : undefined} value={c.netWeight || ''} onChange={(e) => updateContent(bIdx, cIdx, { netWeight: Number(e.target.value) })} className={num} /></td>
                                                        <td className="px-2 py-1"><input type="number" min={0} step={0.01} aria-label={`Box ${bIdx + 1} gross weight ${cIdx + 1}`} disabled={readOnly || noQty} title={grossLow ? 'Gross weight cannot be less than net weight' : undefined} value={c.grossWeight || ''} onChange={(e) => updateContent(bIdx, cIdx, { grossWeight: Number(e.target.value) })} className={cx(num, grossLow && 'border-red-400')} /></td>
                                                        <td className="px-1 py-1">{!readOnly && <Button type="button" size="sm" variant="ghost" aria-label="Remove product" icon={<Trash2 className="h-4 w-4 text-red-500" />} onClick={() => updateBox(bIdx, { contents: box.contents.filter((_, i) => i !== cIdx) })} />}</td>
                                                    </tr>
                                                );
                                            })}
                                            {box.contents.length === 0 && <tr><td colSpan={6} className="px-2 py-3 text-center text-xs text-slate-500">No products in this box.</td></tr>}
                                        </tbody>
                                    </table>
                                </div>
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    {!readOnly ? <Button type="button" size="sm" variant="secondary" icon={<Plus className="h-4 w-4" />} onClick={() => addContent(bIdx)}>Add product to this box</Button> : <span />}
                                    <span className="text-xs text-slate-600">Pieces: <strong>{computePcsPerBox(box).display}</strong> · Net {w.net.toFixed(2)} kg · Gross {w.gross.toFixed(2)} kg</span>
                                </div>
                            </div>
                        );
                    })}
                </div>
                {!lastComplete && !readOnly && <p className="mt-2 text-xs text-red-600">{validateSingleBox(boxes[boxes.length - 1])}</p>}
                <div className="mt-3 flex flex-wrap gap-6 rounded-md border border-brand-100 bg-brand-50 p-3 text-sm">
                    <span className="font-semibold">Total</span><span>Boxes: <strong>{boxes.length}</strong></span>
                    <span>Net: <strong>{totals.net.toFixed(2)} kg</strong></span><span>Gross: <strong>{totals.gross.toFixed(2)} kg</strong></span>
                </div>
            </div>
        </div>
    );
}
