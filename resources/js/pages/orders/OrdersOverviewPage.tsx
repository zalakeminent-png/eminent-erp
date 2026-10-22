import { useState, type ReactNode } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { AlertTriangle, Ban, CalendarCheck, CheckCircle2, ClipboardList, Clock, Factory, PackageCheck, Sparkles, Truck } from 'lucide-react';
import { useApi } from '@/hooks/useApi';
import { Card, CardBody, CardHeader } from '@/components/ui/Card';
import { Alert, Badge, PageHeader } from '@/components/ui/Feedback';
import { LoadingBlock } from '@/components/ui/Spinner';
import { cx } from '@/lib/format';
import type { SalesCompanyRef } from '@/pages/sales/types';
import { formatDate, statusTone, type OrderSummary } from './types';

interface Overview {
    stats: Record<'total' | 'pending' | 'released' | 'in_production' | 'ready_for_dispatch' | 'partially_dispatched' | 'fully_dispatched' | 'delayed' | 'cancelled' | 'todays_dispatch' | 'newly_released' | 'overdue', number>;
    monthly: { month: string; orders: number; dispatched: number; delayed: number }[];
    distribution: { status: string; count: number }[];
    awaiting: { dispatch_approvals: number | null; raw_material_requests: number | null };
    recent: OrderSummary[];
}

export default function OrdersOverviewPage() {
    const [company, setCompany] = useState('');
    const companies = useApi<{ data: SalesCompanyRef[] }>('/sales-companies/options');
    const { data, loading, error } = useApi<{ data: Overview }>('/orders/overview', { sales_company_id: company });
    const navigate = useNavigate();
    const o = data?.data;
    const go = (status?: string) => navigate(`/orders?${new URLSearchParams({ ...(status ? { status } : {}), ...(company ? { sales_company_id: company } : {}) })}`);

    return (
        <>
            <PageHeader title="Orders overview" description="Where every order stands, across your selling companies."
                actions={(companies.data?.data.length ?? 0) > 1 && (
                    <div role="group" aria-label="Selling company" className="inline-flex flex-wrap rounded-md border border-slate-300 bg-white p-0.5">
                        {[{ id: '', label: 'All companies' }, ...(companies.data?.data ?? []).map((c) => ({ id: String(c.id), label: c.name }))].map((c) => (
                            <button key={c.id} type="button" aria-pressed={company === c.id} onClick={() => setCompany(c.id)}
                                className={cx('rounded px-3 py-1.5 text-sm font-medium', company === c.id ? 'bg-brand-600 text-white' : 'text-slate-600 hover:bg-slate-100')}>{c.label}</button>
                        ))}
                    </div>
                )} />
            {error ? <Alert tone="danger">{error}</Alert> : !o ? <LoadingBlock /> : (
                <div className={cx('space-y-4', loading && 'opacity-60')}>
                    <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
                        <Tile label="Total orders" value={o.stats.total} icon={<ClipboardList />} onClick={() => go()} />
                        <Tile label="Newly released" hint="last 24 hours" value={o.stats.newly_released} icon={<Sparkles />} onClick={() => go('Released')} />
                        <Tile label="Awaiting acceptance" value={o.stats.released} icon={<Clock />} onClick={() => go('Released')} />
                        <Tile label="In production" value={o.stats.in_production} icon={<Factory />} onClick={() => go('In Production')} />
                        <Tile label="Ready for dispatch" value={o.stats.ready_for_dispatch} icon={<Truck />} onClick={() => go('Ready for Dispatch')} />
                        <Tile label="Partially dispatched" value={o.stats.partially_dispatched} icon={<PackageCheck />} onClick={() => go('Partially Dispatched')} />
                        <Tile label="Full order dispatched" value={o.stats.fully_dispatched} icon={<CheckCircle2 />} onClick={() => go('Fully Dispatched')} />
                        <Tile label="Today's dispatch" value={o.stats.todays_dispatch} icon={<CalendarCheck />} onClick={() => go('Ready for Dispatch')} />
                        <Tile label="Past ready date" value={o.stats.overdue} icon={<AlertTriangle />} warn={o.stats.overdue > 0} onClick={() => go()} />
                        <Tile label="Delayed" value={o.stats.delayed} icon={<AlertTriangle />} warn={o.stats.delayed > 0} onClick={() => go('Delayed')} />
                        <Tile label="On hold / pending" value={o.stats.pending} icon={<Clock />} onClick={() => go('Hold')} />
                        <Tile label="Cancelled" value={o.stats.cancelled} icon={<Ban />} onClick={() => go('Cancelled')} />
                    </div>

                    {(o.awaiting.dispatch_approvals || o.awaiting.raw_material_requests) ? (
                        <div className="flex flex-wrap gap-3">
                            {!!o.awaiting.dispatch_approvals && <Link to="/dispatches" className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900 hover:bg-amber-100"><strong>{o.awaiting.dispatch_approvals}</strong> dispatch{o.awaiting.dispatch_approvals === 1 ? '' : 'es'} awaiting approval</Link>}
                            {!!o.awaiting.raw_material_requests && <Link to="/raw-material-requests" className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900 hover:bg-amber-100"><strong>{o.awaiting.raw_material_requests}</strong> raw material request{o.awaiting.raw_material_requests === 1 ? '' : 's'} pending</Link>}
                        </div>
                    ) : null}

                    <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
                        <Card>
                            <CardHeader title="Orders per month" description="By order date, last 6 months" />
                            <CardBody><MonthlyBars data={o.monthly} /></CardBody>
                        </Card>
                        <Card>
                            <CardHeader title="By status" />
                            <CardBody>
                                {o.distribution.length === 0 ? <p className="text-sm text-slate-500">No orders yet.</p> : (
                                    <ul className="space-y-2">
                                        {o.distribution.map((d) => (
                                            <li key={d.status}>
                                                <button type="button" onClick={() => go(d.status)} className="flex w-full items-center gap-3 rounded px-1 py-1 text-left hover:bg-slate-50">
                                                    <span className="w-44 shrink-0"><Badge tone={statusTone(d.status)}>{d.status === 'Fully Dispatched' ? 'Full Order Dispatched' : d.status}</Badge></span>
                                                    <span className="h-2.5 flex-1 rounded-full bg-slate-100" aria-hidden="true">
                                                        <span className="block h-2.5 rounded-full bg-brand-500" style={{ width: `${(d.count / Math.max(1, o.stats.total)) * 100}%` }} />
                                                    </span>
                                                    <span className="w-10 text-right text-sm font-semibold tabular-nums text-slate-900">{d.count}</span>
                                                </button>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </CardBody>
                        </Card>
                    </div>

                    <Card>
                        <CardHeader title="Recent orders" actions={<Link to="/orders" className="text-sm text-brand-700 hover:underline">All orders</Link>} />
                        <ul className="divide-y divide-slate-100">
                            {o.recent.map((r) => (
                                <li key={r.id}>
                                    <Link to={`/orders/${r.id}`} className="flex flex-wrap items-center justify-between gap-2 px-5 py-3 hover:bg-slate-50">
                                        <span><span className="font-semibold text-brand-700">{r.order_no}</span> <span className="text-sm text-slate-600">{r.customer_name}</span></span>
                                        <span className="flex items-center gap-3 text-sm text-slate-500">{formatDate(r.order_date)}<Badge tone={statusTone(r.status)}>{r.status}</Badge></span>
                                    </Link>
                                </li>
                            ))}
                            {o.recent.length === 0 && <li className="px-5 py-4 text-sm text-slate-500">No orders yet.</li>}
                        </ul>
                    </Card>
                </div>
            )}
        </>
    );
}

function Tile({ label, value, icon, hint, warn, onClick }: { label: string; value: number; icon: ReactNode; hint?: string; warn?: boolean; onClick: () => void }) {
    return (
        <button type="button" onClick={onClick} className="rounded-lg border border-slate-200 bg-white p-4 text-left shadow-sm transition hover:shadow-md focus:outline-none focus:ring-2 focus:ring-brand-200">
            <span className={cx('mb-2 inline-flex rounded-md p-1.5 [&>svg]:h-4 [&>svg]:w-4', warn ? 'bg-amber-50 text-amber-600' : 'bg-brand-50 text-brand-600')}>{icon}</span>
            <span className="block text-2xl font-semibold tabular-nums text-slate-900">{value}</span>
            <span className="block text-xs text-slate-500">{label}</span>
            {hint && <span className="block text-[11px] text-slate-400">{hint}</span>}
        </button>
    );
}

/** Single-series column chart: orders per month, value shown on each bar. */
function MonthlyBars({ data }: { data: Overview['monthly'] }) {
    const max = Math.max(1, ...data.map((d) => d.orders));
    return (
        <figure>
            <div className="flex h-44 items-end gap-3 border-b border-slate-200 pb-px" role="img" aria-label={`Orders per month: ${data.map((d) => `${d.month} ${d.orders}`).join(', ')}`}>
                {data.map((d) => (
                    <div key={d.month} className="group relative flex h-full flex-1 flex-col items-center justify-end" title={`${d.month}: ${d.orders} orders, ${d.dispatched} fully dispatched, ${d.delayed} delayed`}>
                        <span className="mb-1 text-xs font-semibold tabular-nums text-slate-700">{d.orders || ''}</span>
                        <span className="w-full max-w-10 rounded-t bg-brand-500 transition-colors group-hover:bg-brand-600" style={{ height: `${(d.orders / max) * 85}%`, minHeight: d.orders ? 4 : 0 }} />
                    </div>
                ))}
            </div>
            <div className="mt-1 flex gap-3">{data.map((d) => <span key={d.month} className="flex-1 text-center text-[11px] text-slate-500">{d.month.split(' ')[0]}</span>)}</div>
            <table className="sr-only"><caption>Orders per month</caption><thead><tr><th>Month</th><th>Orders</th><th>Fully dispatched</th><th>Delayed</th></tr></thead>
                <tbody>{data.map((d) => <tr key={d.month}><td>{d.month}</td><td>{d.orders}</td><td>{d.dispatched}</td><td>{d.delayed}</td></tr>)}</tbody></table>
        </figure>
    );
}
