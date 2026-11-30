import { Plus } from 'lucide-react'
import { Link, useNavigate } from 'react-router-dom'
import { useWarehouses } from '../../api/catalog'
import { useOrders, type OrderFilters } from '../../api/orders'
import { useAuth } from '../../auth/auth-context'
import { buttonClass } from '../../components/buttonClass'
import { Select } from '../../components/Field'
import { PageHeader } from '../../components/PageHeader'
import { Pagination } from '../../components/Pagination'
import { SearchInput } from '../../components/SearchInput'
import { EmptyState, ErrorState, Loading } from '../../components/States'
import { OrderStatusBadge } from '../../components/StatusBadge'
import { table, TableCard, td, th, trLink } from '../../components/Table'
import { formatDateTime, formatMoney, formatNumber } from '../../lib/format'
import { CHANNEL_LABELS, ORDER_STATUS_LABELS } from '../../lib/orderLabels'
import { useDebouncedValue } from '../../lib/useDebouncedValue'
import { useUrlFilters } from '../../lib/useUrlFilters'

export function OrdersPage() {
  const { user } = useAuth()
  const navigate = useNavigate()
  const { data: warehouses } = useWarehouses()
  const [filters, setFilters] = useUrlFilters({ search: '', status: '', warehouse_id: '', channel: '', page: '1' })
  const search = useDebouncedValue(filters.search)

  const { data, isPending, isError, error, refetch, isFetching } = useOrders({
    ...filters,
    search,
    status: filters.status as OrderFilters['status'],
    channel: filters.channel as OrderFilters['channel'],
    page: Number(filters.page),
  })

  return (
    <>
      <PageHeader
        title="Sales orders"
        subtitle="Stock leaves the shelf when an order is placed, and comes back if it's cancelled or refunded."
        actions={
          user?.can.place_orders && (
            <Link to="/orders/new" className={buttonClass('primary')}>
              <Plus size={16} aria-hidden="true" />
              New order
            </Link>
          )
        }
      />

      <TableCard
        busy={isFetching && !isPending}
        toolbar={
          <>
            <SearchInput value={filters.search} onChange={(value) => setFilters({ search: value })} placeholder="Search order number or customer…" />
            <Select aria-label="Status" value={filters.status} onChange={(e) => setFilters({ status: e.target.value })} className="w-auto">
              <option value="">Any status</option>
              {Object.entries(ORDER_STATUS_LABELS).map(([value, label]) => (
                <option key={value} value={value}>
                  {label}
                </option>
              ))}
            </Select>
            <Select aria-label="Warehouse" value={filters.warehouse_id} onChange={(e) => setFilters({ warehouse_id: e.target.value })} className="w-auto">
              <option value="">All warehouses</option>
              {warehouses?.map((warehouse) => (
                <option key={warehouse.id} value={warehouse.id}>
                  {warehouse.code}
                </option>
              ))}
            </Select>
            <Select aria-label="Channel" value={filters.channel} onChange={(e) => setFilters({ channel: e.target.value })} className="w-auto">
              <option value="">All channels</option>
              {Object.entries(CHANNEL_LABELS).map(([value, label]) => (
                <option key={value} value={value}>
                  {label}
                </option>
              ))}
            </Select>
          </>
        }
      >
        {isPending ? (
          <Loading />
        ) : isError ? (
          <ErrorState error={error} onRetry={() => void refetch()} />
        ) : data.data.length === 0 ? (
          <EmptyState title="No orders found">Try a different search or clear the filters.</EmptyState>
        ) : (
          <table className={table}>
            <thead>
              <tr>
                <th className={th}>Order</th>
                <th className={th}>Customer</th>
                <th className={th}>Channel</th>
                <th className={th}>From</th>
                <th className={`${th} text-right`}>Units</th>
                <th className={`${th} text-right`}>Total</th>
                <th className={th}>Status</th>
              </tr>
            </thead>
            <tbody>
              {data.data.map((order) => (
                <tr key={order.id} className={trLink} onClick={() => navigate(`/orders/${order.id}`)}>
                  <td className={td}>
                    <Link to={`/orders/${order.id}`} className="font-medium hover:text-accent" onClick={(e) => e.stopPropagation()}>
                      {order.order_number}
                    </Link>
                    <div className="text-xs whitespace-nowrap text-muted">{formatDateTime(order.placed_at)}</div>
                  </td>
                  <td className={td}>
                    {order.customer?.name}
                    <div className="text-xs text-muted">{order.customer?.city}</div>
                  </td>
                  <td className={`${td} text-muted`}>{CHANNEL_LABELS[order.channel]}</td>
                  <td className={td}>{order.warehouse?.code}</td>
                  <td className={`${td} text-right`}>{formatNumber(order.units ?? 0)}</td>
                  <td className={`${td} text-right font-medium`}>{formatMoney(order.total)}</td>
                  <td className={td}>
                    <OrderStatusBadge status={order.status} />
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </TableCard>
      {data && <Pagination meta={data.meta} onPage={(page) => setFilters({ page: String(page) })} />}
    </>
  )
}
