import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Route, Routes } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { makeUser, renderWithAuth } from '@/test/utils';
import { NotificationBell } from './NotificationBell';

const get = vi.fn();
const post = vi.fn();
vi.mock('@/lib/api', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@/lib/api')>();
    return { ...actual, api: { get: (...a: unknown[]) => get(...a), post: (...a: unknown[]) => post(...a), put: vi.fn(), patch: vi.fn(), delete: vi.fn() } };
});

beforeEach(() => {
    get.mockReset();
    post.mockReset();
    post.mockResolvedValue({ data: {} });
    get.mockResolvedValue({ data: { unread: 1, data: [
        { id: 3, type: 'comment', priority: 'medium', message: 'Ravi commented: "Starting today" on order EO-004/26-27', target: 'comments', order: { id: 7, order_no: 'EO-004/26-27' }, read: false, created_at: new Date().toISOString() },
    ] } });
});

describe('notification bell', () => {
    it('shows the unread count and opens the order tab, marking it read', async () => {
        renderWithAuth(<Routes><Route path="/" element={<NotificationBell />} /><Route path="/orders/:id" element={<p>order page</p>} /></Routes>, { user: makeUser(['orders.view']) });
        const bell = await screen.findByRole('button', { name: 'Notifications, 1 unread' });
        await userEvent.click(bell);
        await userEvent.click(screen.getByRole('button', { name: /Starting today/ }));
        expect(post).toHaveBeenCalledWith('/order-notifications/read', { ids: [3] });
        await waitFor(() => expect(screen.getByText('order page')).toBeInTheDocument());
    });
});
