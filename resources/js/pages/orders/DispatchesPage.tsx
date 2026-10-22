import { useState } from 'react';
import { Truck } from 'lucide-react';
import { useAuth } from '@/auth/AuthContext';
import { useApi, useDebouncedValue } from '@/hooks/useApi';
import { Card } from '@/components/ui/Card';
import { Alert, EmptyState, PageHeader } from '@/components/ui/Feedback';
import { Pagination } from '@/components/ui/Table';
import { LoadingBlock } from '@/components/ui/Spinner';
import type { PaginationMeta } from '@/types';
import { SearchInput, filterInputClass } from '@/pages/structure/components/ListControls';
import { StockFilters } from '@/pages/stock/components';
import { DispatchCard } from './components';
import type { Dispatch } from './types';

export default function DispatchesPage() {
    const { can } = useAuth();
    const [search, setSearch] = useState('');
    const [status, setStatus] = useState('');
    const [page, setPage] = useState(1);
    const debounced = useDebouncedValue(search);
    const { data, loading, error, reload } = useApi<{ data: Dispatch[]; meta: PaginationMeta; filters: { statuses: string[] } }>('/dispatches', { search: debounced, status, page });
    return (
        <>
            <PageHeader title="Dispatches" description="Goods sent against orders: submitted by the factory and approved by the office." />
            <Card>
                <StockFilters>
                    <SearchInput value={search} onChange={(v) => { setSearch(v); setPage(1); }} placeholder="Search order, customer, LR or document no." />
                    <select aria-label="Filter by status" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }} className={filterInputClass}>
                        <option value="">All statuses</option>
                        {data?.filters.statuses.map((s) => <option key={s} value={s}>{s}</option>)}
                    </select>
                </StockFilters>
                {error ? <div className="p-4"><Alert tone="danger">{error}</Alert></div> : loading && !data ? <LoadingBlock /> : data && data.data.length === 0 ? (
                    <EmptyState icon={<Truck className="h-6 w-6" />} title="No dispatches found" />
                ) : data ? (
                    <>
                        <div className="space-y-3 p-4">{data.data.map((d) => <DispatchCard key={d.id} dispatch={d} showOrder can={{ create: can('dispatch.create'), approve: can('dispatch.approve') }} onChanged={reload} />)}</div>
                        <Pagination meta={data.meta} onPage={setPage} />
                    </>
                ) : null}
            </Card>
        </>
    );
}
