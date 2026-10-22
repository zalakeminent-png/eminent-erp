import { useState } from 'react';
import { Link } from 'react-router-dom';
import { PackageOpen } from 'lucide-react';
import { useAuth } from '@/auth/AuthContext';
import { useApi, useDebouncedValue } from '@/hooks/useApi';
import { Card } from '@/components/ui/Card';
import { Alert, Badge, EmptyState, PageHeader } from '@/components/ui/Feedback';
import { Table, Td, Th } from '@/components/ui/Table';
import { LoadingBlock } from '@/components/ui/Spinner';
import { cx } from '@/lib/format';
import type { SalesCompanyRef } from '@/pages/sales/types';
import { SearchInput, filterInputClass } from '@/pages/structure/components/ListControls';
import { ExportButton, HeaderActions, StockFilters } from '@/pages/stock/components';
import { formatDate, formatNumber, statusTone } from './types';

interface Row {
    order_id: number; order_no: string; order_date: string | null; status: string; company: string | null; factory_name: string | null; customer_name: string | null;
    ready_date: string | null; product_code: string; description: string | null; unit: string | null; ordered: number; dispatched: number; pending: number;
}

export default function PendingShipmentsPage() {
    const { can } = useAuth();
    const office = can('orders.update');
    const [search, setSearch] = useState('');
    const [status, setStatus] = useState('');
    const [company, setCompany] = useState('');
    const debounced = useDebouncedValue(search);
    const params = { search: debounced, status, sales_company_id: company };
    const companies = useApi<{ data: SalesCompanyRef[] }>('/sales-companies/options');
    const { data, loading, error } = useApi<{ data: Row[]; summary: { lines: number; not_started: number; partial: number; done: number } }>('/orders/pending-shipments', params);
    const today = new Date().toISOString().slice(0, 10);

    return (
        <>
            <PageHeader title="Pending shipments" description="What is still to be dispatched, line by line, for all open orders."
                actions={can('orders.export') && <HeaderActions><ExportButton url="/orders/pending-shipments" params={params} name="pending-shipments" /></HeaderActions>} />
            {data && (
                <div className="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
                    {([['', 'All lines', data.summary.lines], ['not_started', 'Nothing dispatched', data.summary.not_started], ['partial', 'Partly dispatched', data.summary.partial], ['done', 'Fully dispatched', data.summary.done]] as const).map(([key, label, n]) => (
                        <button key={key} type="button" aria-pressed={status === key} onClick={() => setStatus(key)}
                            className={cx('rounded-lg border bg-white p-3 text-left shadow-sm', status === key ? 'border-brand-500 ring-2 ring-brand-100' : 'border-slate-200 hover:shadow-md')}>
                            <span className="block text-xl font-semibold tabular-nums">{n}</span><span className="text-xs text-slate-500">{label}</span>
                        </button>
                    ))}
                </div>
            )}
            <Card>
                <StockFilters>
                    <SearchInput value={search} onChange={setSearch} placeholder={office ? 'Search order, product or customer' : 'Search order or product'} />
                    {(companies.data?.data.length ?? 0) > 1 && (
                        <select aria-label="Filter by selling company" value={company} onChange={(e) => setCompany(e.target.value)} className={filterInputClass}>
                            <option value="">All selling companies</option>
                            {companies.data?.data.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                        </select>
                    )}
                </StockFilters>
                {error ? <div className="p-4"><Alert tone="danger">{error}</Alert></div> : loading && !data ? <LoadingBlock /> : data && data.data.length === 0 ? (
                    <EmptyState icon={<PackageOpen className="h-6 w-6" />} title="Nothing to show" description="No open order lines match these filters." />
                ) : data ? (
                    <div className={loading ? 'opacity-60' : undefined}>
                        <Table>
                            <thead><tr><Th>Order</Th>{office && <Th className="hidden lg:table-cell">Customer</Th>}<Th>Product</Th><Th className="text-right">Ordered</Th><Th className="text-right">Dispatched</Th><Th className="text-right">Pending</Th><Th className="hidden md:table-cell">Ready by</Th></tr></thead>
                            <tbody className="divide-y divide-slate-100 bg-white">
                                {data.data.map((r, i) => (
                                    <tr key={`${r.order_id}-${i}`} className="hover:bg-slate-50">
                                        <Td className="whitespace-nowrap"><Link to={`/orders/${r.order_id}`} className="font-semibold text-brand-700 hover:underline">{r.order_no}</Link><div className="mt-0.5"><Badge tone={statusTone(r.status)}>{r.status}</Badge></div></Td>
                                        {office && <Td className="hidden lg:table-cell">{r.customer_name}</Td>}
                                        <Td className="min-w-[14rem]"><span className="font-mono text-xs font-semibold">{r.product_code}</span><span className="block max-w-sm truncate text-xs text-slate-500">{r.description}</span></Td>
                                        <Td className="whitespace-nowrap text-right tabular-nums">{formatNumber(r.ordered)} {r.unit}</Td>
                                        <Td className="text-right tabular-nums">{formatNumber(r.dispatched)}</Td>
                                        <Td className={cx('text-right font-semibold tabular-nums', r.pending === 0 ? 'text-emerald-600' : 'text-slate-900')}>{formatNumber(r.pending)}</Td>
                                        <Td className={cx('hidden whitespace-nowrap md:table-cell', r.pending > 0 && r.ready_date && r.ready_date < today && 'font-medium text-red-600')}>{formatDate(r.ready_date)}</Td>
                                    </tr>
                                ))}
                            </tbody>
                        </Table>
                    </div>
                ) : null}
            </Card>
        </>
    );
}
