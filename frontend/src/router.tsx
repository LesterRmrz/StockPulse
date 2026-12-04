import { createBrowserRouter } from 'react-router-dom'
import { GuestOnly, RequireAuth } from './auth/guards'
import { AppShell } from './layouts/AppLayout'
import { NAV_ITEMS } from './navigation'
import { AnalyticsPage } from './pages/analytics/AnalyticsPage'
import { CategoriesPage } from './pages/CategoriesPage'
import { ComingSoonPage } from './pages/ComingSoonPage'
import { DashboardPage } from './pages/DashboardPage'
import { InventoryLayout } from './pages/inventory/InventoryLayout'
import { NewTransferPage } from './pages/inventory/NewTransferPage'
import { StockLevelsPage } from './pages/inventory/StockLevelsPage'
import { TransfersPage } from './pages/inventory/TransfersPage'
import { LoginPage } from './pages/LoginPage'
import { NotFoundPage } from './pages/NotFoundPage'
import { NewOrderPage } from './pages/orders/NewOrderPage'
import { OrderDetailPage } from './pages/orders/OrderDetailPage'
import { OrdersPage } from './pages/orders/OrdersPage'
import { ProductDetailPage } from './pages/products/ProductDetailPage'
import { ProductFormPage } from './pages/products/ProductFormPage'
import { ProductsPage } from './pages/products/ProductsPage'
import { PurchaseOrderDetailPage } from './pages/purchasing/PurchaseOrderDetailPage'
import { PurchaseOrderFormPage } from './pages/purchasing/PurchaseOrderFormPage'
import { PurchaseOrdersPage } from './pages/purchasing/PurchaseOrdersPage'
import { PurchasingLayout } from './pages/purchasing/PurchasingLayout'
import { SimulatorPage } from './pages/simulator/SimulatorPage'
import { ReorderSuggestionsPage } from './pages/purchasing/ReorderSuggestionsPage'
import { SuppliersPage } from './pages/SuppliersPage'
import { WarehousesPage } from './pages/WarehousesPage'

/** Menu items that have a real page. The rest still get a ComingSoonPage. */
const BUILT = ['/', '/products', '/categories', '/inventory', '/warehouses', '/suppliers', '/purchase-orders', '/orders', '/simulator', '/analytics']

/**
 * Route tree:
 *
 *   /login                         GuestOnly -> LoginPage
 *   everything else                RequireAuth -> AppShell (toasts + real-time) -> AppLayout (sidebar) -> page
 *     /products, /products/new, /products/:id, /products/:id/edit
 *     /inventory (tabs: stock levels | transfers), /inventory/transfers/new
 *     /purchase-orders (tabs: list | suggestions), /purchase-orders/new, /:id, /:id/edit
 *     /orders, /orders/new, /orders/:id
 *     /simulator (controls + live activity), /analytics
 *     /categories, /suppliers, /warehouses
 */
export const router = createBrowserRouter([
  {
    element: <GuestOnly />,
    children: [{ path: '/login', element: <LoginPage /> }],
  },
  {
    element: <RequireAuth />,
    children: [
      {
        element: <AppShell />,
        children: [
          { index: true, element: <DashboardPage /> },

          { path: '/products', element: <ProductsPage /> },
          { path: '/products/new', element: <ProductFormPage /> },
          // :id is a URL parameter, read in the page with useParams()
          { path: '/products/:id', element: <ProductDetailPage /> },
          { path: '/products/:id/edit', element: <ProductFormPage /> },

          {
            path: '/inventory',
            element: <InventoryLayout />,
            children: [
              { index: true, element: <StockLevelsPage /> },
              { path: 'transfers', element: <TransfersPage /> },
            ],
          },
          { path: '/inventory/transfers/new', element: <NewTransferPage /> },

          {
            path: '/purchase-orders',
            element: <PurchasingLayout />,
            children: [
              { index: true, element: <PurchaseOrdersPage /> },
              { path: 'suggestions', element: <ReorderSuggestionsPage /> },
            ],
          },
          // Outside the layout: these pages have their own header
          { path: '/purchase-orders/new', element: <PurchaseOrderFormPage /> },
          { path: '/purchase-orders/:id', element: <PurchaseOrderDetailPage /> },
          { path: '/purchase-orders/:id/edit', element: <PurchaseOrderFormPage /> },

          { path: '/orders', element: <OrdersPage /> },
          { path: '/orders/new', element: <NewOrderPage /> },
          { path: '/orders/:id', element: <OrderDetailPage /> },

          { path: '/simulator', element: <SimulatorPage /> },
          { path: '/analytics', element: <AnalyticsPage /> },

          { path: '/categories', element: <CategoriesPage /> },
          { path: '/suppliers', element: <SuppliersPage /> },
          { path: '/warehouses', element: <WarehousesPage /> },

          ...NAV_ITEMS.filter((item) => !BUILT.includes(item.path)).map((item) => ({
            path: item.path,
            element: <ComingSoonPage item={item} />,
          })),
          { path: '*', element: <NotFoundPage /> },
        ],
      },
    ],
  },
])
