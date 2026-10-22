import { useMemo, useState } from 'react';
import { Download, Layers, Plus, Save, Trash2 } from 'lucide-react';
import { Alert, Badge } from '@/components/ui/Feedback';
import { Button } from '@/components/ui/Button';
import { Modal } from '@/components/ui/Modal';
import { TextInput, TextareaInput, Toggle } from '@/components/ui/Form';
import { useToast } from '@/components/ui/Toast';
import { api, errorMessage, fieldErrors } from '@/lib/api';
import type { OrderDetails } from '../types';
import type { DispatchLot, Order, PackingBox, Pallet } from './legacyTypes';
import { buildPendingRows, computeBoxWeights, recordPackingPatterns, resolveBoxes, sumPackedForItem, validateBoxes, validatePalletBoxAssignments } from './packingHelpers';
import { loadLegacyCompany, toHistoryOrders, toLegacyCustomer, toLegacyOrder } from './adapter';
import { savedBillShip, type BillShipDetails } from './billShipTo';
import { applyExportForm, resolveExportDetails, sameExportForm, type ExportDetailsForm } from './exportPackingList';
import { formatDate, orNA } from './dateFormat';
import { PackingEditor } from './PackingEditor';

const emptyPallet = (): Pallet => ({ id: `plt_${Date.now()}_${Math.random().toString(36).slice(2, 6)}`, length: 0, breadth: 0, height: 0, emptyWeight: 0, boxIds: [], boxCount: 0 });

/**
 * Packing list for the whole order, or for one lot. The factory edits and
 * saves; anyone who can see the order downloads the PDF. The office reviews
 * Bill To / Ship To (domestic) or the export details first.
 */
export function PackingListPanel({ order, lotId, onSaved }: { order: OrderDetails; lotId?: string; onSaved: () => void }) {
    const toast = useToast();
    const legacy = useMemo(() => toLegacyOrder(order), [order]);
    const lot = lotId ? legacy.lots.find((l) => l.id === lotId) : undefined;
    const existing = lot ? lot.packingList : legacy.packingList;
    const readOnly = !order.can.packing;
    const office = order.can.update;
    const rows = useMemo(() => buildPendingRows(legacy, lot), [legacy, lot]);
    const [boxes, setBoxes] = useState<PackingBox[]>(() => resolveBoxes(existing, legacy));
    const [usePallets, setUsePallets] = useState(existing?.usePallets ?? false);
    const [pallets, setPallets] = useState<Pallet[]>(existing?.pallets ?? []);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [dialog, setDialog] = useState<'bill-ship' | 'export' | null>(null);

    const palletTotals = pallets.map((p) => {
        const w = boxes.filter((b) => p.boxIds.includes(b.id)).map(computeBoxWeights);
        return { boxes: w.length, net: w.reduce((s, x) => s + x.net, 0), gross: w.reduce((s, x) => s + x.gross, 0) + (Number(p.emptyWeight) || 0) };
    });

    const save = async () => {
        const problem = validateBoxes(boxes)
            ?? rows.map((r) => (sumPackedForItem(boxes, r.itemId) > r.totalQty ? `Packed quantity of ${r.productCode} is more than the ${r.totalQty} to pack.` : null)).find(Boolean)
            ?? (usePallets ? validatePalletBoxAssignments(pallets, boxes) : null);
        if (problem) {
            setError(problem);
            return;
        }
        setError(null);
        setSaving(true);
        try {
            const { data } = await api.put<{ message: string }>(`/orders/${order.id}/packing-list`, {
                lot_id: lotId ?? null, use_pallets: usePallets, pallets: usePallets ? pallets : [],
                boxes: boxes.map((b) => ({ id: b.id, length: b.length, breadth: b.breadth, height: b.height, contents: b.contents.map((c) => ({ itemId: c.itemId, quantity: c.quantity, netWeight: c.netWeight, grossWeight: c.grossWeight })) })),
            });
            recordPackingPatterns(boxes);
            toast.success(data.message);
            onSaved();
        } catch (err) {
            const fe = fieldErrors(err);
            setError(Object.values(fe)[0] ?? errorMessage(err));
        } finally {
            setSaving(false);
        }
    };

    const download = async (billShip?: BillShipDetails, exportForm?: ExportDetailsForm) => {
        try {
            const company = await loadLegacyCompany(order);
            if (legacy.orderType === 'Export') {
                const { buildExportPackingListPdf, exportPackingListFileName } = await import('./exportPackingListPdf');
                const details = exportForm ?? resolveExportDetails(legacy, toLegacyCustomer(order), toHistoryOrders(order), lot);
                buildExportPackingListPdf({ order: legacy, lot, company, boxes, pallets, usePallets, details, showCommercial: office }).save(exportPackingListFileName(legacy, lot));
            } else {
                const { buildPackingListPdf, packingListFileName } = await import('./packingListPdf');
                buildPackingListPdf({ order: legacy, lot, company, boxes, pallets, usePallets, showCommercial: office, lastEditedAt: existing?.updatedAt,
                    billShip: billShip ?? savedBillShip(legacy, toLegacyCustomer(order)) }).save(packingListFileName(legacy, lot));
            }
        } catch (err) {
            toast.error(errorMessage(err, 'The PDF could not be created.'));
        }
    };

    const startDownload = () => {
        if (!office) return download();
        setDialog(legacy.orderType === 'Export' ? 'export' : 'bill-ship');
    };

    const dirty = JSON.stringify(boxes) !== JSON.stringify(resolveBoxes(existing, legacy)) || usePallets !== (existing?.usePallets ?? false) || JSON.stringify(pallets) !== JSON.stringify(existing?.pallets ?? []);

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-sm text-slate-600">
                    {existing?.updatedAt ? <>Saved {formatDate(existing.updatedAt)}</> : 'Not saved yet.'}
                    {dirty && !readOnly && <Badge tone="warning" className="ml-2">Unsaved changes</Badge>}
                </p>
                <div className="flex gap-2">
                    <Button variant="secondary" icon={<Download className="h-4 w-4" />} disabled={boxes.length === 0} onClick={startDownload}>Download PDF</Button>
                    {!readOnly && <Button icon={<Save className="h-4 w-4" />} loading={saving} onClick={save}>Save packing list</Button>}
                </div>
            </div>
            {error && <Alert tone="danger">{error}</Alert>}
            {readOnly && !existing && <Alert tone="info">The factory has not packed {lot ? `lot ${lot.lotNumber}` : 'this order'} yet.</Alert>}

            <PackingEditor rows={rows} boxes={boxes} onChange={setBoxes} readOnly={readOnly} />

            <div className="border-t border-slate-200 pt-4">
                <div className="flex items-center gap-3">
                    <Layers className="h-4 w-4 text-slate-500" />
                    <div className="flex-1"><Toggle label="Use pallets" checked={usePallets} disabled={readOnly} onChange={(v) => { setUsePallets(v); if (v && pallets.length === 0) setPallets([emptyPallet()]); }} /></div>
                </div>
                {usePallets && (
                    <div className="mt-3 space-y-3">
                        {pallets.map((p, pIdx) => (
                            <div key={p.id} className="space-y-3 rounded-md border border-slate-200 bg-slate-50/60 p-3">
                                <div className="flex items-center justify-between">
                                    <span className="text-sm font-semibold">Pallet {pIdx + 1}</span>
                                    {!readOnly && pallets.length > 1 && <Button size="sm" variant="ghost" aria-label={`Remove pallet ${pIdx + 1}`} icon={<Trash2 className="h-4 w-4 text-red-500" />} onClick={() => setPallets(pallets.filter((_, i) => i !== pIdx))} />}
                                </div>
                                <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                                    {(['length', 'breadth', 'height', 'emptyWeight'] as const).map((f) => (
                                        <TextInput key={f} label={f === 'emptyWeight' ? 'Empty weight (kg)' : `${f[0].toUpperCase()}${f.slice(1)} (cm)`} type="number" min={0} step={0.01} disabled={readOnly}
                                            value={p[f] || ''} onChange={(e) => setPallets(pallets.map((x, i) => (i === pIdx ? { ...x, [f]: Number(e.target.value) } : x)))} />
                                    ))}
                                </div>
                                <div>
                                    <p className="mb-1 text-xs text-slate-500">Boxes on this pallet</p>
                                    <div className="grid grid-cols-3 gap-1 sm:grid-cols-6">
                                        {boxes.map((b) => {
                                            const elsewhere = pallets.findIndex((x, i) => i !== pIdx && x.boxIds.includes(b.id));
                                            return (
                                                <label key={b.id} className="flex items-center gap-2 text-sm">
                                                    <input type="checkbox" disabled={readOnly || elsewhere !== -1} checked={p.boxIds.includes(b.id)} className="h-4 w-4 accent-brand-600"
                                                        onChange={(e) => setPallets(pallets.map((x, i) => {
                                                            if (i !== pIdx) return x;
                                                            const ids = e.target.checked ? [...x.boxIds, b.id] : x.boxIds.filter((id) => id !== b.id);
                                                            return { ...x, boxIds: ids, boxCount: ids.length };
                                                        }))} />
                                                    Box {b.boxNumber}{elsewhere !== -1 && <span className="text-xs text-slate-400">(P{elsewhere + 1})</span>}
                                                </label>
                                            );
                                        })}
                                        {boxes.length === 0 && <span className="text-xs text-slate-500">Add boxes first.</span>}
                                    </div>
                                </div>
                                <p className="text-xs text-slate-600">Boxes {palletTotals[pIdx]?.boxes ?? 0} · Net {(palletTotals[pIdx]?.net ?? 0).toFixed(2)} kg · Gross {(palletTotals[pIdx]?.gross ?? 0).toFixed(2)} kg</p>
                            </div>
                        ))}
                        {!readOnly && <Button size="sm" variant="secondary" icon={<Plus className="h-4 w-4" />} onClick={() => setPallets([...pallets, emptyPallet()])}>Add pallet</Button>}
                    </div>
                )}
            </div>

            {dialog === 'bill-ship' && <BillShipDialog order={order} legacy={legacy} onClose={() => setDialog(null)} onDownload={(d) => { setDialog(null); download(d); }} onSaved={onSaved} />}
            {dialog === 'export' && <ExportDetailsDialog order={order} legacy={legacy} lot={lot} onClose={() => setDialog(null)} onDownload={(f) => { setDialog(null); download(undefined, f); }} onSaved={onSaved} />}
        </div>
    );
}

/** Office: review Bill To / Ship To before downloading. Saving updates the order. */
function BillShipDialog({ order, legacy, onClose, onDownload, onSaved }: { order: OrderDetails; legacy: Order; onClose: () => void; onDownload: (d: BillShipDetails) => void; onSaved: () => void }) {
    const toast = useToast();
    const saved = useMemo(() => savedBillShip(legacy, toLegacyCustomer(order)), [legacy, order]);
    const [form, setForm] = useState(saved);
    const [base, setBase] = useState(saved);
    const [saving, setSaving] = useState(false);
    const dirty = form.billTo.trim() !== base.billTo.trim() || form.projectSiteName.trim() !== base.projectSiteName.trim() || form.shipTo.trim() !== base.shipTo.trim();
    const save = async () => {
        setSaving(true);
        try {
            const { data } = await api.put<{ message: string }>(`/orders/${order.id}/bill-ship`, { bill_to: form.billTo, project_site_name: form.projectSiteName, ship_to: form.shipTo });
            toast.success(data.message);
            setBase(form);
            onSaved();
        } catch (err) {
            toast.error(Object.values(fieldErrors(err))[0] ?? errorMessage(err));
        } finally {
            setSaving(false);
        }
    };
    return (
        <Modal open size="lg" title="Bill To and Ship To" onClose={onClose}
            footer={<>
                <Button variant="secondary" onClick={onClose}>Cancel</Button>
                <Button variant="secondary" icon={<Save className="h-4 w-4" />} disabled={!dirty} loading={saving} onClick={save}>Save to order</Button>
                <Button icon={<Download className="h-4 w-4" />} disabled={dirty || saving} onClick={() => onDownload(form)}>Download PDF</Button>
            </>}>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <TextareaInput label="Bill To" rows={9} value={form.billTo} onChange={(e) => setForm({ ...form, billTo: e.target.value })} />
                <div className="space-y-3">
                    <TextInput label="Ship To – project / site" value={form.projectSiteName} onChange={(e) => setForm({ ...form, projectSiteName: e.target.value })} />
                    <TextareaInput label="Ship To – address" rows={6} placeholder="Leave empty to print “Same as Bill To”" value={form.shipTo} onChange={(e) => setForm({ ...form, shipTo: e.target.value })} />
                </div>
            </div>
            {dirty && <p className="mt-3 text-xs text-amber-700">Save your changes to the order before downloading, so the PDF matches the order.</p>}
        </Modal>
    );
}

type TextField = Exclude<keyof ExportDetailsForm, 'hsnCodes'>;

/** Office: invoice, party, shipment and HSN details printed on the export packing list. */
function ExportDetailsDialog({ order, legacy, lot, onClose, onDownload, onSaved }: { order: OrderDetails; legacy: Order; lot?: DispatchLot; onClose: () => void; onDownload: (f: ExportDetailsForm) => void; onSaved: () => void }) {
    const toast = useToast();
    const initial = useMemo(() => resolveExportDetails(legacy, toLegacyCustomer(order), toHistoryOrders(order), lot), [legacy, order, lot]);
    const [base, setBase] = useState(initial);
    const [form, setForm] = useState(initial);
    const [saving, setSaving] = useState(false);
    const dirty = !sameExportForm(form, base);
    const set = (k: TextField, v: string) => setForm((f) => ({ ...f, [k]: v }));
    const text = (k: TextField, label: string, opts: { type?: string; placeholder?: string } = {}) => <TextInput label={label} type={opts.type} placeholder={opts.placeholder} value={form[k]} onChange={(e) => set(k, e.target.value)} />;
    const area = (k: TextField, label: string, rows: number) => <TextareaInput label={label} rows={rows} value={form[k]} onChange={(e) => set(k, e.target.value)} />;

    const save = async () => {
        setSaving(true);
        try {
            const exportDetails = applyExportForm(legacy.exportDetails, form, lot);
            const { data } = await api.put<{ message: string }>(`/orders/${order.id}/export-details`, { export_details: exportDetails });
            toast.success(data.message);
            setBase(form);
            onSaved();
        } catch (err) {
            toast.error(Object.values(fieldErrors(err))[0] ?? errorMessage(err));
        } finally {
            setSaving(false);
        }
    };

    return (
        <Modal open size="xl" title={`Export packing list${lot ? ` — Lot ${lot.lotNumber}` : ''}`} onClose={onClose}
            footer={<>
                <Button variant="secondary" onClick={onClose}>Cancel</Button>
                {dirty && <Button variant="ghost" onClick={() => setForm(base)}>Discard changes</Button>}
                <Button variant="secondary" icon={<Save className="h-4 w-4" />} disabled={!dirty} loading={saving} onClick={save}>Save to order</Button>
                <Button icon={<Download className="h-4 w-4" />} disabled={dirty || saving} onClick={() => onDownload(form)}>Download PDF</Button>
            </>}>
            <div className="space-y-5">
                <section className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <h4 className="text-xs font-semibold uppercase tracking-wide text-slate-500 sm:col-span-3">Invoice</h4>
                    {text('invoiceNo', lot ? `Invoice no. (Lot ${lot.lotNumber})` : 'Invoice no.')}
                    {text('invoiceDate', 'Invoice date', { type: 'date' })}
                    {text('exportLicenseNo', 'Export licence no. (IEC)')}
                </section>
                <section className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <h4 className="text-xs font-semibold uppercase tracking-wide text-slate-500 sm:col-span-2">Parties</h4>
                    <div className="space-y-3">{area('consignee', 'Consignee', 3)}{area('buyerTaxDetails', 'Buyer tax details', 2)}{text('countryOfOrigin', 'Country of origin')}</div>
                    <div className="space-y-2">{area('buyer', 'Buyer / notify party', 7)}<p className="text-xs text-slate-500">Buyer's PO no. / date come from the order: {orNA(legacy.poNo)} / {formatDate(legacy.poDate)}</p></div>
                </section>
                <section className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <h4 className="text-xs font-semibold uppercase tracking-wide text-slate-500 sm:col-span-2">Shipment</h4>
                    {text('countryOfFinalDestination', 'Country of final destination')}
                    {text('portOfLoading', 'Port of loading')}
                    {text('portOfDischarge', 'Port of discharge')}
                    {text('preCarriageBy', 'Pre-carriage by', { placeholder: 'e.g. Road' })}
                    {text('placeOfReceipt', 'Place of receipt by pre-carrier')}
                    {text('vesselFlightNo', 'Vessel / flight no.', { placeholder: 'N.A.' })}
                    {text('finalDestination', 'Final destination')}
                    {text('deliveryTerms', 'Delivery terms', { placeholder: 'e.g. Delivery Duty Unpaid (D.D.U.)' })}
                    {text('packageKind', 'Kind of package (singular)', { placeholder: 'Corrugated Box' })}
                    {text('jurisdiction', 'Jurisdiction', { placeholder: 'e.g. Rajkot (India)' })}
                </section>
                {Object.keys(form.hsnCodes).length > 0 && (
                    <section className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                        <h4 className="text-xs font-semibold uppercase tracking-wide text-slate-500 sm:col-span-2">HSN codes</h4>
                        {Object.keys(form.hsnCodes).map((code) => (
                            <TextInput key={code} label={code} value={form.hsnCodes[code]} onChange={(e) => setForm((f) => ({ ...f, hsnCodes: { ...f.hsnCodes, [code]: e.target.value } }))} />
                        ))}
                    </section>
                )}
                {dirty && <p className="text-xs text-amber-700">Save your changes to the order before downloading, so the PDF matches the order.</p>}
            </div>
        </Modal>
    );
}

