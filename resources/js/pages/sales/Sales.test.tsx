import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { Sidebar } from '@/layout/Sidebar';
import { makeUser, renderWithAuth } from '@/test/utils';
import CustomersPage from './CustomersPage';
import SalesCompaniesPage from './SalesCompaniesPage';

const get = vi.fn();
const post = vi.fn();
const put = vi.fn();

vi.mock('@/lib/api', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@/lib/api')>();
    return { ...actual, api: { get: (...a: unknown[]) => get(...a), post: (...a: unknown[]) => post(...a), put: (...a: unknown[]) => put(...a), patch: vi.fn(), delete: vi.fn() } };
});

const meta = (n: number) => ({ current_page: 1, last_page: 1, per_page: 25, total: n, from: n ? 1 : null, to: n || null });
const eo = { id: 1, name: 'Eminent Overseas', prefix: 'EO' };
const customer = {
    id: 7, type: 'domestic', name: 'Acme Infra', gstin: '24ABCDE1234F1Z5', pan: 'ABCDE1234F', vat_no: null, state_code: '24', state: 'Gujarat', city: 'Surat',
    country: 'India', address: null, contact_person: null, phone: null, email: null, payment_terms: null, category: null, category_other: null, is_active: true,
    sales_company_id: 1, sales_company: eo, missing_fields: ['address', 'contact_person', 'phone', 'email'], created_at: null,
};

function baseGet(url: string) {
    if (url === '/sales-companies/options') return Promise.resolve({ data: { data: [eo] } });
    if (url === '/customers') return Promise.resolve({ data: { data: [customer], meta: meta(1) } });
    if (url === '/sales-companies') return Promise.resolve({ data: { data: [{ ...eo, gstin: null, address: null, email: null, phone: null, logo_url: null, is_active: true, customers_count: 3 }] } });
    return Promise.resolve({ data: { data: [] } });
}

beforeEach(() => {
    get.mockReset();
    post.mockReset();
    put.mockReset();
    get.mockImplementation(baseGet);
});

describe('sales navigation', () => {
    it('shows the Sales group only with permission', () => {
        renderWithAuth(<Sidebar open={false} onClose={() => undefined} />, { user: makeUser(['customers.view']) });
        const nav = screen.getAllByRole('navigation', { name: 'Main navigation' })[0];
        expect(within(nav).getAllByRole('link').map((l) => l.textContent)).toEqual(['Customers']);
    });
});

describe('customers', () => {
    it('lists customers and flags incomplete records', async () => {
        renderWithAuth(<CustomersPage />, { user: makeUser(['customers.view']) });
        expect(await screen.findByText('Acme Infra')).toBeInTheDocument();
        expect(screen.getByText('Incomplete')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Add customer' })).not.toBeInTheDocument();
    });

    it('fills PAN and state from the GSTIN and switches to country for export', async () => {
        post.mockResolvedValue({ data: { message: 'Customer created.' } });
        renderWithAuth(<CustomersPage />, { user: makeUser(['customers.view', 'customers.create']) });
        await userEvent.click(await screen.findByRole('button', { name: 'Add customer' }));

        await userEvent.type(screen.getByLabelText(/GST number/), '27aaaaa0000a1z5');
        expect(screen.getByText('Maharashtra', { exact: false })).toBeInTheDocument();
        expect(screen.getByText('AAAAA0000A')).toBeInTheDocument();

        await userEvent.click(screen.getByRole('button', { name: 'Create customer' }));
        expect(post).not.toHaveBeenCalled(); // required details missing
        expect(screen.getByText('Company name is required.')).toBeInTheDocument();

        await userEvent.click(screen.getByRole('radio', { name: 'Export' }));
        expect(screen.queryByLabelText(/GST number/)).not.toBeInTheDocument();
        expect(screen.getByLabelText(/Country/)).toBeInTheDocument();

        await userEvent.type(screen.getByLabelText(/Company name/), 'Gulf Build');
        await userEvent.type(screen.getByLabelText(/Country/), 'Oman');
        await userEvent.type(screen.getByLabelText(/Contact person/), 'A. Said');
        await userEvent.type(screen.getByLabelText(/^Phone/), '+968 1');
        await userEvent.type(screen.getByLabelText(/^Email/), 'a@gulf.test');
        await userEvent.type(screen.getByLabelText(/Registered \(Bill To\) address/), 'Muscat');
        await userEvent.click(screen.getByRole('button', { name: 'Create customer' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/customers', expect.objectContaining({ type: 'export', country: 'Oman', sales_company_id: '1' })));
    });
});

describe('selling companies', () => {
    it('lists companies with their prefix and customer count', async () => {
        renderWithAuth(<SalesCompaniesPage />, { user: makeUser(['sales-companies.view']) });
        expect(await screen.findByText('Eminent Overseas')).toBeInTheDocument();
        expect(screen.getByText('EO')).toBeInTheDocument();
        expect(screen.getByText('3')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Add company' })).not.toBeInTheDocument();
    });
});
