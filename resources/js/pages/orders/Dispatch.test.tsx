import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { makeUser, renderWithAuth } from '@/test/utils';
import { DispatchCard } from './components';
import { DispatchSubmitDialog } from './DispatchDialogs';
import type { Dispatch } from './types';

const get = vi.fn();
const post = vi.fn();
vi.mock('@/lib/api', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@/lib/api')>();
    return { ...actual, api: { get: (...a: unknown[]) => get(...a), post: (...a: unknown[]) => post(...a), put: vi.fn(), patch: vi.fn(), delete: vi.fn() } };
});

const line = { key: 'lot1|a', line_key: 'a', lot_key: 'lot1', lot_number: 1, product_code: 'ET-A', description: 'Stud', unit: 'Pcs', planned: 50, shipped: 0, pending: 0, remaining: 50 };
const pending: Dispatch = {
    id: 4, dispatch_no: 4, kind: 'partial', status: 'Pending Approval', is_legacy: false, order: { id: 7, order_no: 'EO-004/26-27', customer_name: 'Acme' },
    transporter_name: 'VRL', transporter_contact: null, proposed_dispatch_date: '2026-10-05', approved_dispatch_date: null, remarks: null, submitted_by_name: 'Ravi',
    approved_by_name: null, rejected_by_name: null, rejection_reason: null, document_type: null, document_number: null, document_date: null,
    other_document_description: null, eway_bill_no: null, lr_number: null, lr_date: null, delivered_date: null,
    items: [{ id: 1, line_key: 'a', lot_key: 'lot1', lot_number: 1, product_code: 'ET-A', description: 'Stud', unit: 'Pcs', quantity: '10.000' }],
};

beforeEach(() => {
    get.mockReset();
    post.mockReset();
    get.mockResolvedValue({ data: { data: { lines: [line], has_lots: true, transporters: [{ name: 'VRL Logistics', contact: '98' }] } } });
});

describe('dispatch submit', () => {
    it('sends only lines with a quantity, and fills everything for a full dispatch', async () => {
        post.mockResolvedValue({ data: { message: 'Dispatch submitted for approval.' } });
        const saved = vi.fn();
        renderWithAuth(<DispatchSubmitDialog orderId={7} onClose={() => undefined} onSaved={saved} />, { user: makeUser(['dispatch.create']) });
        const qty = await screen.findByRole('textbox', { name: 'Quantity ET-A lot 1' });
        await userEvent.type(qty, '20');
        await userEvent.type(screen.getByRole('combobox', { name: /Transporter/ }), 'VRL Logistics');
        await userEvent.click(screen.getByRole('button', { name: 'Submit for approval' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/orders/7/dispatches', expect.objectContaining({ kind: 'partial', lines: [{ line_key: 'a', lot_key: 'lot1', quantity: 20 }], transporter_name: 'VRL Logistics', transporter_contact: '98' })));
        expect(saved).toHaveBeenCalled();

        await userEvent.click(screen.getByRole('radio', { name: 'Full Order Dispatched' }));
        expect(screen.getByRole('textbox', { name: 'Quantity ET-A lot 1' })).toHaveValue('50');
    });
});

describe('dispatch card', () => {
    it('shows office actions only to approvers and factory actions only to submitters', () => {
        const { unmount } = renderWithAuth(<DispatchCard dispatch={pending} can={{ approve: true }} />, { user: makeUser([]) });
        expect(screen.getByRole('button', { name: 'Approve' })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Withdraw' })).not.toBeInTheDocument();
        unmount();
        renderWithAuth(<DispatchCard dispatch={pending} can={{ create: true }} />, { user: makeUser([]) });
        expect(screen.getByRole('button', { name: 'Withdraw' })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Approve' })).not.toBeInTheDocument();
    });
});
