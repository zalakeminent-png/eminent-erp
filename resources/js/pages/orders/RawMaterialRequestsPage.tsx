import { useState } from 'react';
import { Package } from 'lucide-react';
import { useAuth } from '@/auth/AuthContext';
import { useApi } from '@/hooks/useApi';
import { Card } from '@/components/ui/Card';
import { Alert, EmptyState, PageHeader } from '@/components/ui/Feedback';
import { Pagination } from '@/components/ui/Table';
import { LoadingBlock } from '@/components/ui/Spinner';
import type { PaginationMeta } from '@/types';
import { filterInputClass } from '@/pages/structure/components/ListControls';
import { RawMaterialCard } from './components';
import type { RawMaterialRequest } from './types';

export default function RawMaterialRequestsPage() {
    const { can } = useAuth();
    const [status, setStatus] = useState('');
    const [page, setPage] = useState(1);
    const { data, loading, error, reload } = useApi<{ data: RawMaterialRequest[]; meta: PaginationMeta; filters: { statuses: string[] } }>('/raw-material-requests', { status, page });
    return (
        <>
            <PageHeader title="Raw Material Requests" description="Material the factories need for their orders, and the office's purchase details." />
            <Card>
                <div className="border-b border-slate-200 p-4">
                    <select aria-label="Filter by status" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }} className={`${filterInputClass} max-w-xs`}>
                        <option value="">All statuses</option>
                        {data?.filters.statuses.map((s) => <option key={s} value={s}>{s}</option>)}
                    </select>
                </div>
                {error ? <div className="p-4"><Alert tone="danger">{error}</Alert></div> : loading && !data ? <LoadingBlock /> : data && data.data.length === 0 ? (
                    <EmptyState icon={<Package className="h-6 w-6" />} title="No raw material requests found" />
                ) : data ? (
                    <>
                        <div className="space-y-3 p-4">{data.data.map((r) => <RawMaterialCard key={r.id} request={r} showOrder can={{ order: can('raw-material-requests.update'), cancel: can('raw-material-requests.cancel') }} onChanged={reload} />)}</div>
                        <Pagination meta={data.meta} onPage={setPage} />
                    </>
                ) : null}
            </Card>
        </>
    );
}
