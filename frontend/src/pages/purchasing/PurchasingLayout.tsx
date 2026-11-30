import { Plus } from 'lucide-react'
import { Link, NavLink, Outlet } from 'react-router-dom'
import { useAuth } from '../../auth/auth-context'
import { buttonClass } from '../../components/buttonClass'
import { PageHeader } from '../../components/PageHeader'

/**
 * Header and tabs for /purchase-orders and /purchase-orders/suggestions.
 * Suggestions lead straight to new purchase orders, so only buyers see that tab.
 */
export function PurchasingLayout() {
  const { user } = useAuth()

  return (
    <>
      <PageHeader
        title="Purchase orders"
        subtitle="Stock bought from suppliers. Each delivery adds stock through the ledger."
        actions={
          user?.can.manage_purchasing && (
            <Link to="/purchase-orders/new" className={buttonClass('primary')}>
              <Plus size={16} aria-hidden="true" />
              New purchase order
            </Link>
          )
        }
      />
      {user?.can.manage_purchasing && (
        <nav aria-label="Purchasing sections" className="mb-4 flex gap-1 border-b border-line">
          <Tab to="/purchase-orders" end>
            Purchase orders
          </Tab>
          <Tab to="/purchase-orders/suggestions">Reorder suggestions</Tab>
        </nav>
      )}
      <Outlet />
    </>
  )
}

function Tab({ to, end, children }: { to: string; end?: boolean; children: string }) {
  return (
    <NavLink
      to={to}
      end={end}
      className={({ isActive }) =>
        `-mb-px border-b-2 px-4 py-2.5 text-sm font-medium ${isActive ? 'border-accent text-ink' : 'border-transparent text-muted hover:text-ink'}`
      }
    >
      {children}
    </NavLink>
  )
}
