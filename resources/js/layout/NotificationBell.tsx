import { useCallback, useEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Bell, CheckCheck } from 'lucide-react';
import { api } from '@/lib/api';
import { cx } from '@/lib/format';

interface Item {
    id: number;
    type: string;
    priority: string;
    message: string;
    target: string | null;
    order: { id: number; order_no: string } | null;
    read: boolean;
    created_at: string | null;
}

const POLL_MS = 30_000;

function ago(iso: string | null): string {
    if (!iso) return '';
    const s = Math.max(0, (Date.now() - new Date(iso).getTime()) / 1000);
    if (s < 60) return 'just now';
    if (s < 3600) return `${Math.floor(s / 60)} min ago`;
    if (s < 86400) return `${Math.floor(s / 3600)} h ago`;
    return new Date(iso).toLocaleDateString('en-GB', { day: '2-digit', month: 'short' });
}

/** Order notifications: office or factory side, refreshed every 30 seconds and when the tab regains focus. */
export function NotificationBell() {
    const navigate = useNavigate();
    const [items, setItems] = useState<Item[]>([]);
    const [unread, setUnread] = useState(0);
    const [open, setOpen] = useState(false);
    const ref = useRef<HTMLDivElement>(null);

    const load = useCallback(async () => {
        try {
            const { data } = await api.get<{ data: Item[]; unread: number }>('/order-notifications');
            setItems(data.data);
            setUnread(data.unread);
        } catch {
            /* offline or signed out: try again on the next tick */
        }
    }, []);

    useEffect(() => {
        load();
        const timer = window.setInterval(() => document.visibilityState === 'visible' && load(), POLL_MS);
        const onFocus = () => load();
        window.addEventListener('focus', onFocus);
        return () => { window.clearInterval(timer); window.removeEventListener('focus', onFocus); };
    }, [load]);

    useEffect(() => {
        if (!open) return;
        const close = (e: MouseEvent) => !ref.current?.contains(e.target as Node) && setOpen(false);
        const onKey = (e: KeyboardEvent) => e.key === 'Escape' && setOpen(false);
        document.addEventListener('mousedown', close);
        document.addEventListener('keydown', onKey);
        return () => { document.removeEventListener('mousedown', close); document.removeEventListener('keydown', onKey); };
    }, [open]);

    const markRead = async (body: { ids?: number[]; all?: boolean }) => {
        await api.post('/order-notifications/read', body).catch(() => undefined);
        load();
    };

    const openItem = (n: Item) => {
        setOpen(false);
        if (!n.read) markRead({ ids: [n.id] });
        if (n.order) navigate(`/orders/${n.order.id}${n.target ? `?tab=${n.target}` : ''}`);
    };

    return (
        <div className="relative" ref={ref}>
            <button type="button" onClick={() => setOpen((v) => !v)} aria-haspopup="true" aria-expanded={open}
                aria-label={unread ? `Notifications, ${unread} unread` : 'Notifications'} className="relative rounded-md p-2 text-slate-500 hover:bg-slate-100">
                <Bell className="h-5 w-5" />
                {unread > 0 && <span className="absolute right-1 top-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-red-600 px-1 text-[10px] font-semibold text-white">{unread > 99 ? '99+' : unread}</span>}
            </button>
            {open && (
                <div className="absolute right-0 mt-2 w-[22rem] max-w-[calc(100vw-2rem)] overflow-hidden rounded-lg border border-slate-200 bg-white shadow-lg">
                    <div className="flex items-center justify-between border-b border-slate-100 px-4 py-2.5">
                        <span className="text-sm font-semibold text-slate-900">Notifications</span>
                        {unread > 0 && <button type="button" onClick={() => markRead({ all: true })} className="inline-flex items-center gap-1 text-xs font-medium text-brand-700 hover:underline"><CheckCheck className="h-3.5 w-3.5" />Mark all read</button>}
                    </div>
                    <ul className="max-h-96 divide-y divide-slate-100 overflow-y-auto">
                        {items.length === 0 && <li className="px-4 py-6 text-center text-sm text-slate-500">No notifications yet.</li>}
                        {items.map((n) => (
                            <li key={n.id}>
                                <button type="button" onClick={() => openItem(n)} className={cx('flex w-full gap-3 px-4 py-2.5 text-left hover:bg-slate-50', !n.read && 'bg-brand-50/50')}>
                                    <span className={cx('mt-1.5 h-2 w-2 shrink-0 rounded-full', n.read ? 'bg-transparent' : n.priority === 'high' ? 'bg-red-500' : 'bg-brand-500')} aria-hidden="true" />
                                    <span className="min-w-0">
                                        <span className={cx('block text-sm', n.read ? 'text-slate-600' : 'font-medium text-slate-900')}>{n.message}</span>
                                        <span className="text-xs text-slate-400">{ago(n.created_at)}{!n.read && <span className="sr-only"> (unread)</span>}</span>
                                    </span>
                                </button>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </div>
    );
}
