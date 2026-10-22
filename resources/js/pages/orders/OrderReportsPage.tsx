import { useState } from 'react';
import { Download, FileText } from 'lucide-react';
import { useAuth } from '@/auth/AuthContext';
import { useApi } from '@/hooks/useApi';
import { Card } from '@/components/ui/Card';
import { Alert, PageHeader } from '@/components/ui/Feedback';
import { Button } from '@/components/ui/Button';
import { LoadingBlock } from '@/components/ui/Spinner';
import { useToast } from '@/components/ui/Toast';
import { api, errorMessage } from '@/lib/api';
import { downloadFile } from '@/lib/download';
import type { SalesCompanyRef } from '@/pages/sales/types';
import { filterInputClass } from '@/pages/structure/components/ListControls';

interface ReportCard { key: string; name: string; count: number }
interface Filters { years: string[]; customers: string[]; factories: string[]; statuses: string[] }
const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

export default function OrderReportsPage() {
    const { can } = useAuth();
    const toast = useToast();
    const office = can('orders.update');
    const [f, setF] = useState({ sales_company_id: '', date_from: '', date_to: '', month: '', year: '', customer: '', product: '', type: '', status: '', factory: '' });
    const set = (k: keyof typeof f, v: string) => setF((x) => ({ ...x, [k]: v }));
    const companies = useApi<{ data: SalesCompanyRef[] }>('/sales-companies/options');
    const { data, loading, error } = useApi<{ data: ReportCard[]; filters: Filters }>('/orders/reports', f);
    const [busy, setBusy] = useState<string | null>(null);

    const csv = async (r: ReportCard) => {
        setBusy(`${r.key}-csv`);
        try { await downloadFile(`/orders/reports/${r.key}`, f, `${r.key}.csv`); } catch (err) { toast.error(errorMessage(err, 'Export failed.')); } finally { setBusy(null); }
    };

    const pdf = async (r: ReportCard) => {
        setBusy(`${r.key}-pdf`);
        try {
            const { data: res } = await api.get<{ data: Record<string, string | number | null>[]; name: string }>(`/orders/reports/${r.key}`, { params: { ...f, format: 'json' } });
            if (!res.data.length) { toast.error('No data to export.'); return; }
            const [{ default: jsPDF }, { default: autoTable }] = await Promise.all([import('jspdf'), import('jspdf-autotable')]);
            const { makePdfTextSafe } = await import('./packing/pdfText');
            const { formatGeneratedOn } = await import('./packing/dateFormat');
            const doc = makePdfTextSafe(new jsPDF('l', 'mm', 'a4'));
            doc.setFontSize(14); doc.setFont('helvetica', 'bold'); doc.text(res.name, 14, 14);
            const applied = Object.entries(f).filter(([, v]) => v).map(([k, v]) => `${k.replace(/_/g, ' ')}: ${k === 'sales_company_id' ? companies.data?.data.find((c) => String(c.id) === v)?.name ?? v : k === 'month' ? MONTHS[Number(v) - 1] : v}`);
            doc.setFontSize(8); doc.setFont('helvetica', 'normal');
            doc.text([`${res.data.length} order(s)${applied.length ? ` · ${applied.join('   |   ')}` : ''}`, formatGeneratedOn(new Date())], 14, 20);
            const headers = Object.keys(res.data[0]);
            autoTable(doc, { startY: 27, head: [headers], body: res.data.map((row) => headers.map((h) => String(row[h] ?? ''))), styles: { fontSize: 7, cellPadding: 1.5 },
                headStyles: { fillColor: [51, 102, 204], textColor: 255 }, margin: { left: 10, right: 10 } });
            doc.save(`${res.name.replace(/\s+/g, '_')}.pdf`);
        } catch (err) {
            toast.error(errorMessage(err, 'The PDF could not be created.'));
        } finally {
            setBusy(null);
        }
    };

    const field = (label: string, el: React.ReactNode) => <label className="text-xs font-medium text-slate-600">{label}<div className="mt-1">{el}</div></label>;
    const select = (k: keyof typeof f, all: string, options: { value: string; label: string }[]) => (
        <select aria-label={all} value={f[k]} onChange={(e) => set(k, e.target.value)} className={filterInputClass}>
            <option value="">{all}</option>{options.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
        </select>
    );

    return (
        <>
            <PageHeader title="Order reports" description="Choose filters, then export any report as CSV (opens in Excel) or PDF." />
            <Card className="mb-4 p-4">
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5">
                    {(companies.data?.data.length ?? 0) > 1 && field('Selling company', select('sales_company_id', 'All companies', (companies.data?.data ?? []).map((c) => ({ value: String(c.id), label: c.name }))))}
                    {field('From', <input type="date" aria-label="From date" value={f.date_from} onChange={(e) => set('date_from', e.target.value)} className={filterInputClass} />)}
                    {field('To', <input type="date" aria-label="To date" value={f.date_to} onChange={(e) => set('date_to', e.target.value)} className={filterInputClass} />)}
                    {field('Month', select('month', 'Any month', MONTHS.map((m, i) => ({ value: String(i + 1), label: m }))))}
                    {field('Year', select('year', 'Any year', (data?.filters.years ?? []).map((y) => ({ value: y, label: y }))))}
                    {office && field('Customer', select('customer', 'All customers', (data?.filters.customers ?? []).map((c) => ({ value: c, label: c }))))}
                    {field('Product code', <input aria-label="Product code" value={f.product} onChange={(e) => set('product', e.target.value)} placeholder="e.g. ET-WTS022" className={filterInputClass} />)}
                    {office && field('Type', select('type', 'Domestic and export', [{ value: 'Domestic', label: 'Domestic' }, { value: 'Export', label: 'Export' }]))}
                    {field('Status', select('status', 'All statuses', (data?.filters.statuses ?? []).map((s) => ({ value: s, label: s === 'Fully Dispatched' ? 'Full Order Dispatched' : s }))))}
                    {field('Factory', select('factory', 'All factories', (data?.filters.factories ?? []).map((x) => ({ value: x, label: x }))))}
                </div>
                {Object.values(f).some(Boolean) && <Button variant="ghost" size="sm" className="mt-3" onClick={() => setF({ sales_company_id: '', date_from: '', date_to: '', month: '', year: '', customer: '', product: '', type: '', status: '', factory: '' })}>Clear filters</Button>}
            </Card>
            {error ? <Alert tone="danger">{error}</Alert> : !data ? <LoadingBlock /> : (
                <div className={`grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4 ${loading ? 'opacity-60' : ''}`}>
                    {data.data.map((r) => (
                        <Card key={r.key} className="flex flex-col justify-between p-4">
                            <div className="mb-3 flex items-start gap-3"><FileText className="mt-0.5 h-5 w-5 text-brand-600" /><div><p className="font-semibold text-slate-900">{r.name}</p><p className="text-xs text-slate-500">{r.count} order{r.count === 1 ? '' : 's'}</p></div></div>
                            {can('orders.export') && (
                                <div className="flex gap-2">
                                    <Button size="sm" variant="secondary" icon={<Download className="h-4 w-4" />} disabled={!r.count} loading={busy === `${r.key}-csv`} onClick={() => csv(r)}>CSV</Button>
                                    <Button size="sm" variant="secondary" icon={<Download className="h-4 w-4" />} disabled={!r.count} loading={busy === `${r.key}-pdf`} onClick={() => pdf(r)}>PDF</Button>
                                </div>
                            )}
                        </Card>
                    ))}
                </div>
            )}
        </>
    );
}
