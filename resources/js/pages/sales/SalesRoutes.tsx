import { Route } from 'react-router-dom';
import { RequirePermission } from '@/auth/ProtectedRoute';
import CustomersPage from './CustomersPage';
import SalesCompaniesPage from './SalesCompaniesPage';

/** Sales master routes, mounted under /sales inside the authenticated layout. */
export function salesRoutes() {
    return (
        <Route path="sales">
            <Route path="customers" element={<RequirePermission permission="customers.view"><CustomersPage /></RequirePermission>} />
            <Route path="companies" element={<RequirePermission permission="sales-companies.view"><SalesCompaniesPage /></RequirePermission>} />
        </Route>
    );
}
