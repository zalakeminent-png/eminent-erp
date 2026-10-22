import { useState } from 'react';
import { Link } from 'react-router-dom';
import { ClipboardList, Plus } from 'lucide-react';
import { ButtonLink } from '@/components/ui/Button';
import { useAuth } from '@/auth/AuthContext';
import { useApi, useDebouncedValue } from '@/hooks/useApi';
import { Card } from '@/components/ui/Card';
import { Alert, Badge, EmptyState, PageHeader } from '@/components/ui/Feedback';
import { Pagination, SortableTh, Table, Td, Th } from '@/components/ui/Table';
import { LoadingBlock } from '@/components/ui/Spinner';
import type { PaginationMeta } from '@/types';
import type { SalesCompanyRef } from '@/pages/sales/types';
import { SearchInput, filterInputClass, useListParams } from '@/pages/structure/components/ListControls';
import { ExportButton, HeaderActions, StockFilters } from '@/pages/stock/components';
import { formatDate, statusTone, type OrderSummary } from './types';

interface OrderList {
    data: OrderSummary[];
    meta: PaginationMeta;
    filters: { statuses: string[]; types: string[] };
}

export default function OrdersPage() {
    const { can } = useAuth();
    const list = useListParams({ sort: 'order_date', direction: 'desc' });
    const [search, setSearch] = useState(list.get('search'));
    const debounced = useDebouncedValue(search);
    const params = { search: debounced, status: list.get('status'), order_type: list.get('order_type'), sales_company_id: list.get('sales_company_id'), sort: list.sort, direction: list.direction };
    const { data, loading, error } = useApi<OrderList>('/orders', { ...params, page: list.page, per_page: 25 });
    const companies = useApi<{ data: SalesCompanyRef[] }>('/sales-companies/options');

    return (
        <>
            <PageHeader title="Order Sheet" description="Orders released to the factories, with their items, lots, packing lists, dispatches and raw material requests."
                actions={(can('orders.export') || can('orders.create')) && (
                    <HeaderActions>
                        {can('orders.export') && <ExportButton url="/orders" params={params} name="orders" />}
                        {can('orders.create') && <ButtonLink to="/orders/new" icon={<Plus className="h-4 w-4" />}>New order</ButtonLink>}
                    </HeaderActions>
                )} />
            <Card>
                <StockFilters>
                    <SearchInput value={search} onChange={(v) => { setSearch(v); list.update({ search: v }); }} placeholder="Search order no, customer, site, PO or PI" />
                    <select aria-label="Filter by status" value={list.get('status')} onChange={(e) => list.update({ status: e.target.value })} className={filterInputClass}>
                        <option value="">All statuses</option>
                        {data?.filters.statuses.map((s) => <option key={s} value={s}>{s}</option>)}
                    </select>
                    <select aria-label="Filter by type" value={list.get('order_type')} onChange={(e) => list.update({ order_type: e.target.value })} className={filterInputClass}>
                        <option value="">Domestic and export</option>
                        <option value="Domestic">Domestic</option>
                        <option value="Export">Export</option>
                    </select>
                    {(companies.data?.data.length ?? 0) > 1 && (
                        <select aria-label="Filter by selling company" value={list.get('sales_company_id')} onChange={(e) => list.update({ sales_company_id: e.target.value })} className={filterInputClass}>
                            <option value="">All selling companies</option>
                            {companies.data?.data.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                        </select>
                    )}
                </StockFilters>
                {error ? <div className="p-4"><Alert tone="danger">{error}</Alert></div> : loading && !data ? <LoadingBlock /> : data && data.data.length === 0 ? (
                    <EmptyState icon={<ClipboardList className="h-6 w-6" />} title={list.hasFilters ? 'No orders match your filters' : 'No orders yet'} />
                ) : data ? (
                    <div className={loading ? 'opacity-60' : undefined}>
                        <Table>
                            <thead>
                                <tr>
                                    <SortableTh label="Order" field="order_no" sort={list.sort} direction={list.direction} onSort={list.onSort} />
                                    <SortableTh label="Date" field="order_date" sort={list.sort} direction={list.direction} onSort={list.onSort} className="hidden sm:table-cell" />
                                    <SortableTh label="Customer" field="customer_name" sort={list.sort} direction={list.direction} onSort={list.onSort} />
                                    <Th className="hidden lg:table-cell">Project / Site</Th>
                                    <Th className="hidden xl:table-cell">Factory</Th>
                                    <SortableTh label="Ready by" field="ready_date" sort={list.sort} direction={list.direction} onSort={list.onSort} className="hidden md:table-cell" />
                                    <SortableTh label="Status" field="status" sort={list.sort} direction={list.direction} onSort={list.onSort} />
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 bg-white">
                                {data.data.map((o) => (
                                    <tr key={o.id} className="hover:bg-slate-50">
                                        <Td className="whitespace-nowrap">
                                            <Link to={`/orders/${o.id}`} className="font-semibold text-brand-700 hover:underline">{o.order_no}</Link>
                                            <div className="mt-0.5 flex gap-1">
                                                <Badge tone={o.order_type === 'Export' ? 'info' : 'neutral'}>{o.order_type}</Badge>
                                                {o.items_count !== null && <span className="text-xs text-slate-500">{o.items_count} item{o.items_count === 1 ? '' : 's'}</span>}
                                            </div>
                                        </Td>
                                        <Td className="hidden whitespace-nowrap sm:table-cell">{formatDate(o.order_date)}</Td>
                                        <Td className="min-w-[12rem]">{o.customer_name}</Td>
                                        <Td className="hidden lg:table-cell">{o.project_site_name ?? '—'}</Td>
                                        <Td className="hidden xl:table-cell">{o.factory_name ?? '—'}</Td>
                                        <Td className="hidden whitespace-nowrap md:table-cell">{formatDate(o.ready_date)}</Td>
                                        <Td><Badge tone={statusTone(o.status)}>{o.status}</Badge></Td>
                                    </tr>
                                ))}
                            </tbody>
                        </Table>
                        <Pagination meta={data.meta} onPage={(p) => list.update({ page: String(p) })} />
                    </div>
                ) : null}
            </Card>
        </>
    );
}
