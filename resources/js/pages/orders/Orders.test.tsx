import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Route, Routes } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { makeUser, renderWithAuth } from '@/test/utils';
import OrderDetailsPage from './OrderDetailsPage';
import OrdersPage from './OrdersPage';
import OrderFormPage from './OrderFormPage';

const get = vi.fn();
const post = vi.fn();
const patch = vi.fn();
vi.mock('@/lib/api', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@/lib/api')>();
    return { ...actual, api: { get: (...a: unknown[]) => get(...a), post: (...a: unknown[]) => post(...a), put: vi.fn(), patch: (...a: unknown[]) => patch(...a), delete: vi.fn() } };
});

const summary = {
    id: 5, order_no: 'EO-001/26-27', order_date: '2026-06-26', order_type: 'Export', status: 'Fully Dispatched', customer_name: 'Urban Access Solutions Inc.',
    project_site_name: null, po_no: '920', pi_no: 'EXPI/26-27/032', factory_name: 'Eminent Overseas', ready_date: '2026-07-16', released_by: 'Monish',
    sales_company: { id: 1, name: 'Eminent Overseas', prefix: 'EO' }, items_count: 1, is_imported: true,
};
const details = {
    ...summary, released_at: null, customer: null, customer_id: null, factory_id: null, can: { update: false, production: false, delete: false, comment: false }, bill_to: null, ship_to: 'Deroche BC', po_date: null, pi_date: null, quotation_no: null, quotation_date: null,
    invoice_nos: [], comments_from_factory: null, dispatch_date: null, lr_no: null, pod: null,
    items: [{ id: 1, line_key: 'item-a', sku_id: null, product_code: 'ET-WTS022', description: 'Aluminium stud', material: 'Aluminium', quantity: '1500.000', unit: 'Pcs', special_remarks: 'Clear Anodized', primer_required: false, primer_qty: null, sku: null }],
    lots: [], packing_list: { boxes: [{ id: 'b1', boxNumber: 1, length: 20, breadth: 20, height: 20, contents: [{ itemId: 'item-a', productCode: 'ET-WTS022', quantity: 100, netWeight: 12, grossWeight: 13 }] }] },
    export_details: null, dispatch_summary: { items: { 'item-a': 1500 } },
    comments: [{ id: 1, user_name: 'factory.manager', user_role: 'factory_manager', thread: 'factory_to_admin', message: 'This order will take some time', created_at: '2026-07-10T18:46:37Z' }],
    documents: null, dispatches: null, raw_material_requests: null, updated_at: null,
};

beforeEach(() => {
    get.mockReset();
    post.mockReset();
    patch.mockReset();
    get.mockImplementation((url: string) => {
        if (url === '/orders') return Promise.resolve({ data: { data: [summary], meta: { current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 }, filters: { statuses: ['Released'], types: ['Domestic', 'Export'] } } });
        if (url === '/orders/5') return Promise.resolve({ data: { data: details } });
        if (url === '/orders/6') return Promise.resolve({ data: { data: { ...details, id: 6, status: 'Released', can: { update: true, production: true, delete: false, comment: true } } } });
        if (url === '/orders/form-options') return Promise.resolve({ data: { data: { sales_companies: [{ id: 1, name: 'Eminent Overseas', prefix: 'EO' }], factories: [{ id: 3, code: 'F1', name: 'Eminent Plant' }], released_by: ['Monish'], units: ['Pcs'], materials: ['SS 304'] } } });
        if (url === '/orders/next-number') return Promise.resolve({ data: { data: { order_no: 'EO-004/26-27' } } });
        if (url === '/customers/options') return Promise.resolve({ data: { data: [{ id: 9, name: 'Half Done Ltd', missing_fields: ['email'] }] } });
        return Promise.resolve({ data: { data: [] } });
    });
});

describe('order sheet', () => {
    it('lists orders with status and links to details', async () => {
        renderWithAuth(<OrdersPage />, { user: makeUser(['orders.view']) });
        expect(await screen.findByRole('link', { name: 'EO-001/26-27' })).toHaveAttribute('href', '/orders/5');
        expect(screen.getByText('Fully Dispatched')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Export' })).not.toBeInTheDocument();
    });

    it('shows items, packing list and comments, hiding dispatches without permission', async () => {
        renderWithAuth(<Routes><Route path="/orders/:id" element={<OrderDetailsPage />} /></Routes>, { user: makeUser(['orders.view']), route: '/orders/5' });
        expect(await screen.findByText('Aluminium stud')).toBeInTheDocument();
        expect(screen.getByText('Imported from OrderFlow')).toBeInTheDocument();
        expect(screen.queryByRole('tab', { name: /Dispatches/ })).not.toBeInTheDocument();

        await userEvent.click(screen.getByRole('tab', { name: /Packing list/ }));
        expect(screen.getByText('Box No. 01')).toBeInTheDocument();
        expect(screen.getByText('12.00 kg')).toBeInTheDocument(); // total net
        expect(screen.queryByRole('button', { name: 'Save packing list' })).not.toBeInTheDocument(); // view only without orders.production
        await userEvent.click(screen.getByRole('tab', { name: /Comments/ }));
        expect(screen.getByText('This order will take some time')).toBeInTheDocument();
    });

    it('offers accept, office status and comments to users who may act', async () => {
        patch.mockResolvedValue({ data: { message: 'Order accepted. Status: In Production.' } });
        renderWithAuth(<Routes><Route path="/orders/:id" element={<OrderDetailsPage />} /></Routes>, { user: makeUser(['orders.view']), route: '/orders/6' });
        await userEvent.click(await screen.findByRole('button', { name: 'Accept order' }));
        await userEvent.click(screen.getByRole('button', { name: 'Accept' }));
        expect(patch).toHaveBeenCalledWith('/orders/6/status', { status: 'In Production' });
        expect(screen.getByRole('combobox', { name: 'Change status' })).toBeInTheDocument();
        await userEvent.click(screen.getByRole('tab', { name: /Comments/ }));
        expect(screen.getByRole('textbox', { name: 'New comment' })).toBeInTheDocument();
    });

    it('shows the next order number and blocks an incomplete customer', async () => {
        renderWithAuth(<OrderFormPage />, { user: makeUser(['orders.create']), route: '/orders/new' });
        expect(await screen.findByText('EO-004/26-27')).toBeInTheDocument();
        await userEvent.click(screen.getByRole('searchbox', { name: 'Customer' }));
        await userEvent.click(await screen.findByRole('option', { name: /Half Done Ltd/ }));
        expect(screen.getByText(/This customer is missing: Email/)).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Release order' }));
        expect(post).not.toHaveBeenCalled();
        expect(screen.getByText('Choose a product.')).toBeInTheDocument();
    });
});
