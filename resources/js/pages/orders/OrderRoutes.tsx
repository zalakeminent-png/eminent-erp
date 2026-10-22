import { Route } from 'react-router-dom';
import { RequirePermission } from '@/auth/ProtectedRoute';
import DispatchesPage from './DispatchesPage';
import OrderDetailsPage from './OrderDetailsPage';
import OrderFormPage from './OrderFormPage';
import OrdersPage from './OrdersPage';
import OrdersOverviewPage from './OrdersOverviewPage';
import PendingShipmentsPage from './PendingShipmentsPage';
import OrderReportsPage from './OrderReportsPage';
import RawMaterialRequestsPage from './RawMaterialRequestsPage';

/** Order Sheet routes, inside the authenticated layout. */
export function orderRoutes() {
    return (
        <>
            <Route path="orders" element={<RequirePermission permission="orders.view"><OrdersPage /></RequirePermission>} />
            <Route path="orders/overview" element={<RequirePermission permission="orders.view"><OrdersOverviewPage /></RequirePermission>} />
            <Route path="orders/pending-shipments" element={<RequirePermission permission="orders.view"><PendingShipmentsPage /></RequirePermission>} />
            <Route path="orders/reports" element={<RequirePermission permission="orders.view"><OrderReportsPage /></RequirePermission>} />
            <Route path="orders/new" element={<RequirePermission permission="orders.create"><OrderFormPage /></RequirePermission>} />
            <Route path="orders/:id/edit" element={<RequirePermission permission="orders.update"><OrderFormPage /></RequirePermission>} />
            <Route path="orders/:id" element={<RequirePermission permission="orders.view"><OrderDetailsPage /></RequirePermission>} />
            <Route path="dispatches" element={<RequirePermission permission="dispatch.view"><DispatchesPage /></RequirePermission>} />
            <Route path="raw-material-requests" element={<RequirePermission permission="raw-material-requests.view"><RawMaterialRequestsPage /></RequirePermission>} />
        </>
    );
}
