import { useState, type ReactNode } from 'react';
import { Link, useParams } from 'react-router-dom';
import { ArrowLeft, Boxes, FileText, MessageSquare, Package, Truck } from 'lucide-react';
import { useApi } from '@/hooks/useApi';
import { Card, CardBody, CardHeader } from '@/components/ui/Card';
import { Alert, Badge, PageHeader } from '@/components/ui/Feedback';
import { Table, Td, Th } from '@/components/ui/Table';
import { LoadingBlock } from '@/components/ui/Spinner';
import { cx } from '@/lib/format';
import { formatBytes } from '@/pages/sales/types';
import { DispatchCard, RawMaterialCard } from './components';
import { formatDate, formatDateTime, formatNumber, statusTone, type OrderDetails, type OrderItem } from './types';

type Tab = 'items' | 'packing' | 'dispatches' | 'materials' | 'comments' | 'documents';

export default function OrderDetailsPage() {
    const { id } = useParams();
    const { data, loading, error } = useApi<{ data: OrderDetails }>(`/orders/${id}`);
    const [tab, setTab] = useState<Tab>('items');
    const o = data?.data;

    if (error) return <Alert tone="danger">{error}</Alert>;
    if (loading && !o) return <LoadingBlock />;
    if (!o) return null;

    const lineByKey = new Map(o.items.map((i) => [i.line_key, i]));
    const tabs: { key: Tab; label: string; icon: ReactNode; count?: number; hidden?: boolean }[] = [
        { key: 'items', label: 'Items & lots', icon: <Package className="h-4 w-4" />, count: o.items.length },
        { key: 'packing', label: 'Packing list', icon: <Boxes className="h-4 w-4" />, count: o.packing_list?.boxes?.length ?? 0 },
        { key: 'dispatches', label: 'Dispatches', icon: <Truck className="h-4 w-4" />, count: o.dispatches?.length, hidden: o.dispatches === null },
        { key: 'materials', label: 'Raw materials', icon: <Package className="h-4 w-4" />, count: o.raw_material_requests?.length, hidden: o.raw_material_requests === null },
        { key: 'comments', label: 'Comments', icon: <MessageSquare className="h-4 w-4" />, count: o.comments.length },
        { key: 'documents', label: 'Documents', icon: <FileText className="h-4 w-4" />, count: o.documents.length },
    ];

    return (
        <>
            <PageHeader
                breadcrumb={<Link to="/orders" className="inline-flex items-center gap-1 text-sm text-slate-500 hover:text-slate-700"><ArrowLeft className="h-4 w-4" />Order Sheet</Link>}
                title={o.order_no}
                description={<span className="flex flex-wrap items-center gap-2">
                    <Badge tone={statusTone(o.status)}>{o.status}</Badge>
                    <Badge tone={o.order_type === 'Export' ? 'info' : 'neutral'}>{o.order_type}</Badge>
                    {o.sales_company && <span>{o.sales_company.name}</span>}
                    {o.is_imported && <Badge>Imported from OrderFlow</Badge>}
                </span>} />

            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <Card className="lg:col-span-2">
                    <CardHeader title="Order details" />
                    <CardBody>
                        <dl className="grid grid-cols-2 gap-x-4 gap-y-3 text-sm sm:grid-cols-3">
                            <Fact label="Order date" value={formatDate(o.order_date)} />
                            <Fact label="Ready by" value={formatDate(o.ready_date)} />
                            <Fact label="Released by" value={o.released_by} hint={o.released_at ? formatDateTime(o.released_at) : undefined} />
                            <Fact label="Factory" value={o.factory_name} />
                            <Fact label="PO" value={o.po_no} hint={o.po_date ? formatDate(o.po_date) : undefined} />
                            <Fact label="PI" value={o.pi_no} hint={o.pi_date ? formatDate(o.pi_date) : undefined} />
                            {o.quotation_no && <Fact label="Quotation" value={o.quotation_no} hint={o.quotation_date ? formatDate(o.quotation_date) : undefined} />}
                            {o.invoice_nos.length > 0 && <Fact label="Invoices" value={o.invoice_nos.map((i) => typeof i === 'string' ? i : i.invoiceNo).filter(Boolean).join(', ')} />}
                            {o.lr_no && <Fact label="LR no." value={o.lr_no} />}
                            {o.dispatch_date && <Fact label="Dispatch date" value={formatDate(o.dispatch_date)} />}
                            {o.pod && <Fact label="POD" value={o.pod} />}
                        </dl>
                        {o.comments_from_factory && <Alert tone="info" className="mt-4">Factory note: {o.comments_from_factory}</Alert>}
                    </CardBody>
                </Card>
                <Card>
                    <CardHeader title="Customer" />
                    <CardBody>
                        <dl className="space-y-3 text-sm">
                            <Fact label="Customer" value={o.customer_name} hint={o.customer ? (o.customer.gstin ?? o.customer.country ?? undefined) : 'Not linked to a customer record'} />
                            <Fact label="Project / Site" value={o.project_site_name} />
                            <Fact label="Ship to" value={o.ship_to} multiline />
                            {o.bill_to && <Fact label="Bill to" value={o.bill_to} multiline />}
                        </dl>
                    </CardBody>
                </Card>
            </div>

            <Card className="mt-4">
                <div role="tablist" aria-label="Order sections" className="flex gap-1 overflow-x-auto border-b border-slate-200 px-2">
                    {tabs.filter((t) => !t.hidden).map((t) => (
                        <button key={t.key} role="tab" type="button" aria-selected={tab === t.key} onClick={() => setTab(t.key)}
                            className={cx('-mb-px inline-flex shrink-0 items-center gap-2 border-b-2 px-3 py-3 text-sm font-medium',
                                tab === t.key ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-700')}>
                            {t.icon}{t.label}{t.count !== undefined && <span className="rounded-full bg-slate-100 px-1.5 text-xs text-slate-600">{t.count}</span>}
                        </button>
                    ))}
                </div>
                <div className="p-4">
                    {tab === 'items' && <ItemsAndLots order={o} />}
                    {tab === 'packing' && <PackingListView order={o} lineByKey={lineByKey} />}
                    {tab === 'dispatches' && (o.dispatches?.length ? <div className="space-y-3">{o.dispatches.map((d) => <DispatchCard key={d.id} dispatch={d} />)}</div> : <Empty>No dispatches yet.</Empty>)}
                    {tab === 'materials' && (o.raw_material_requests?.length ? <div className="space-y-3">{o.raw_material_requests.map((r) => <RawMaterialCard key={r.id} request={r} />)}</div> : <Empty>No raw material requests.</Empty>)}
                    {tab === 'comments' && <Comments order={o} />}
                    {tab === 'documents' && (o.documents.length ? (
                        <ul className="divide-y divide-slate-100 rounded-md border border-slate-200">
                            {o.documents.map((d) => (
                                <li key={d.id} className="flex items-center gap-2 px-3 py-2 text-sm">
                                    <FileText className="h-4 w-4 text-slate-400" />
                                    <span className="font-medium text-slate-900">{d.name}</span>
                                    <span className="text-xs text-slate-500">{d.original_name} {formatBytes(d.size)} · {d.uploaded_by_name ?? ''} {formatDate(d.uploaded_at)}</span>
                                </li>
                            ))}
                        </ul>
                    ) : <Empty>No documents attached.</Empty>)}
                </div>
            </Card>
        </>
    );
}

function Fact({ label, value, hint, multiline }: { label: string; value: ReactNode; hint?: string; multiline?: boolean }) {
    return (
        <div>
            <dt className="text-xs text-slate-500">{label}</dt>
            <dd className={cx('text-slate-900', multiline && 'whitespace-pre-line')}>{value || '—'}</dd>
            {hint && <dd className="text-xs text-slate-500">{hint}</dd>}
        </div>
    );
}

function Empty({ children }: { children: ReactNode }) {
    return <p className="py-6 text-center text-sm text-slate-500">{children}</p>;
}

function ItemsAndLots({ order }: { order: OrderDetails }) {
    const dispatched = order.dispatch_summary?.items ?? {};
    const name = (key: string) => order.items.find((i) => i.line_key === key);
    return (
        <div className="space-y-6">
            <div className="overflow-x-auto rounded-md border border-slate-200">
                <Table>
                    <thead>
                        <tr>
                            <Th>#</Th>
                            <Th>Product</Th>
                            <Th className="hidden md:table-cell">Material</Th>
                            <Th className="text-right">Quantity</Th>
                            <Th className="text-right">Dispatched</Th>
                            <Th className="hidden lg:table-cell">Remarks</Th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 bg-white">
                        {order.items.map((i, n) => (
                            <tr key={i.id}>
                                <Td className="text-slate-500">{n + 1}</Td>
                                <Td className="min-w-[16rem]">
                                    <div className="flex items-start gap-2">
                                        {i.sku?.image_url && <img src={i.sku.image_url} alt="" className="h-10 w-10 shrink-0 rounded border border-slate-200 object-cover" />}
                                        <div>
                                            <div className="font-mono text-xs font-semibold text-slate-900">{i.product_code}</div>
                                            <div className="text-sm">{i.description}</div>
                                        </div>
                                    </div>
                                </Td>
                                <Td className="hidden md:table-cell">{i.material ?? '—'}</Td>
                                <Td className="whitespace-nowrap text-right tabular-nums">{formatNumber(i.quantity)} {i.unit}
                                    {i.primer_required && <div className="text-xs text-slate-500">+ primer {formatNumber(i.primer_qty)}</div>}</Td>
                                <Td className="whitespace-nowrap text-right tabular-nums">{dispatched[i.line_key] !== undefined ? formatNumber(dispatched[i.line_key]) : '—'}</Td>
                                <Td className="hidden lg:table-cell">{i.special_remarks ?? '—'}</Td>
                            </tr>
                        ))}
                    </tbody>
                </Table>
            </div>
            {order.lots.length > 0 && (
                <div>
                    <p className="mb-2 text-sm font-semibold text-slate-900">Lots</p>
                    <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                        {order.lots.map((lot) => (
                            <div key={lot.id} className="rounded-md border border-slate-200 p-3">
                                <div className="mb-2 flex items-center justify-between">
                                    <span className="font-medium text-slate-900">Lot {lot.lotNumber}</span>
                                    {lot.status && <Badge tone={statusTone(lot.status)}>{lot.status}</Badge>}
                                </div>
                                <ul className="space-y-1 text-sm">
                                    {lot.items.map((li) => {
                                        const item: OrderItem | undefined = name(li.itemId);
                                        return <li key={li.itemId} className="flex justify-between gap-3"><span className="truncate">{item ? `${item.product_code} — ${item.description ?? ''}` : li.itemId}</span><span className="shrink-0 tabular-nums">{formatNumber(li.quantity)} {item?.unit}</span></li>;
                                    })}
                                </ul>
                            </div>
                        ))}
                    </div>
                </div>
            )}
        </div>
    );
}

function PackingListView({ order, lineByKey }: { order: OrderDetails; lineByKey: Map<string, OrderItem> }) {
    const boxes = order.packing_list?.boxes ?? [];
    if (!boxes.length) return <Empty>No packing list yet.</Empty>;
    const totals = boxes.reduce((t, b) => {
        const net = b.contents.reduce((s, c) => s + (c.netWeight ?? 0), 0) || (b.netWeight ?? 0);
        const gross = b.contents.reduce((s, c) => s + (c.grossWeight ?? 0), 0) || (b.grossWeight ?? 0);
        return { net: t.net + net, gross: t.gross + gross };
    }, { net: 0, gross: 0 });
    return (
        <div className="space-y-3">
            <p className="text-sm text-slate-600">{boxes.length} box{boxes.length === 1 ? '' : 'es'} · Net {formatNumber(totals.net)} kg · Gross {formatNumber(totals.gross)} kg</p>
            <div className="overflow-x-auto rounded-md border border-slate-200">
                <Table>
                    <thead><tr><Th>Box</Th><Th>Size (L × B × H cm)</Th><Th>Contents</Th><Th className="text-right">Net kg</Th><Th className="text-right">Gross kg</Th></tr></thead>
                    <tbody className="divide-y divide-slate-100 bg-white">
                        {boxes.map((b) => (
                            <tr key={b.id}>
                                <Td className="font-medium">{b.boxNumber}</Td>
                                <Td className="whitespace-nowrap tabular-nums">{[b.length, b.breadth, b.height].map((v) => formatNumber(v ?? null)).join(' × ')}</Td>
                                <Td>
                                    <ul className="space-y-0.5">
                                        {b.contents.map((c, n) => (
                                            <li key={n} className="text-sm"><span className="font-mono text-xs">{c.productCode}</span>{c.isPrimer ? ' (primer)' : ''} — {formatNumber(c.quantity)} {c.unit ?? lineByKey.get(c.itemId)?.unit}</li>
                                        ))}
                                    </ul>
                                </Td>
                                <Td className="text-right tabular-nums">{formatNumber(b.contents.reduce((s, c) => s + (c.netWeight ?? 0), 0) || b.netWeight || 0)}</Td>
                                <Td className="text-right tabular-nums">{formatNumber(b.contents.reduce((s, c) => s + (c.grossWeight ?? 0), 0) || b.grossWeight || 0)}</Td>
                            </tr>
                        ))}
                    </tbody>
                </Table>
            </div>
        </div>
    );
}

function Comments({ order }: { order: OrderDetails }) {
    if (!order.comments.length) return <Empty>No comments yet.</Empty>;
    return (
        <ul className="space-y-3">
            {order.comments.map((c) => {
                const fromFactory = c.user_role === 'factory_manager' || c.thread === 'factory_to_admin';
                return (
                    <li key={c.id} className={cx('max-w-xl rounded-lg px-3 py-2 text-sm', fromFactory ? 'bg-amber-50' : 'ml-auto bg-brand-50')}>
                        <div className="mb-0.5 flex items-center justify-between gap-3 text-xs text-slate-500">
                            <span className="font-medium text-slate-700">{c.user_name} · {fromFactory ? 'Factory' : 'Office'}</span>
                            <span>{formatDateTime(c.created_at)}</span>
                        </div>
                        <p className="whitespace-pre-line text-slate-900">{c.message}</p>
                    </li>
                );
            })}
        </ul>
    );
}
