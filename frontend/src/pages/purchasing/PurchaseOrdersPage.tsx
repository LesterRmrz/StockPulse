import { Link, useNavigate } from 'react-router-dom'
import { useSuppliers, useWarehouses } from '../../api/catalog'
import { usePurchaseOrders, type PurchaseOrderFilters } from '../../api/purchasing'
import { Select } from '../../components/Field'
import { Pagination } from '../../components/Pagination'
import { SearchInput } from '../../components/SearchInput'
import { EmptyState, ErrorState, Loading } from '../../components/States'
import { PurchaseOrderStatusBadge } from '../../components/StatusBadge'
import { table, TableCard, td, th, trLink } from '../../components/Table'
import { formatDate, formatDateTime, formatMoney, formatNumber } from '../../lib/format'
import { PO_STATUS_LABELS } from '../../lib/orderLabels'
import { useDebouncedValue } from '../../lib/useDebouncedValue'
import { useUrlFilters } from '../../lib/useUrlFilters'

export function PurchaseOrdersPage() {
  const navigate = useNavigate()
  const { data: warehouses } = useWarehouses()
  const { data: suppliers } = useSuppliers({ per_page: 100 })
  const [filters, setFilters] = useUrlFilters({ search: '', status: '', warehouse_id: '', supplier_id: '', page: '1' })
  const search = useDebouncedValue(filters.search)

  const { data, isPending, isError, error, refetch, isFetching } = usePurchaseOrders({
    ...filters,
    search,
    status: filters.status as PurchaseOrderFilters['status'],
    page: Number(filters.page),
  })

  return (
    <>
      <TableCard
        busy={isFetching && !isPending}
        toolbar={
          <>
            <SearchInput value={filters.search} onChange={(value) => setFilters({ search: value })} placeholder="Search PO number or supplier…" />
            <Select aria-label="Status" value={filters.status} onChange={(e) => setFilters({ status: e.target.value })} className="w-auto">
              <option value="">Any status</option>
              <option value="open">Open (not finished)</option>
              {Object.entries(PO_STATUS_LABELS).map(([value, label]) => (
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
            <Select aria-label="Supplier" value={filters.supplier_id} onChange={(e) => setFilters({ supplier_id: e.target.value })} className="w-auto">
              <option value="">All suppliers</option>
              {suppliers?.data.map((supplier) => (
                <option key={supplier.id} value={supplier.id}>
                  {supplier.name}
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
          <EmptyState title="No purchase orders found">Try a different search or clear the filters.</EmptyState>
        ) : (
          <table className={table}>
            <thead>
              <tr>
                <th className={th}>Purchase order</th>
                <th className={th}>Supplier</th>
                <th className={th}>To</th>
                <th className={th}>Status</th>
                <th className={th}>Expected</th>
                <th className={`${th} text-right`}>Received</th>
                <th className={`${th} text-right`}>Total</th>
              </tr>
            </thead>
            <tbody>
              {data.data.map((po) => (
                <tr key={po.id} className={trLink} onClick={() => navigate(`/purchase-orders/${po.id}`)}>
                  <td className={td}>
                    <Link to={`/purchase-orders/${po.id}`} className="font-medium hover:text-accent" onClick={(e) => e.stopPropagation()}>
                      {po.po_number}
                    </Link>
                    <div className="text-xs whitespace-nowrap text-muted">{formatDateTime(po.created_at)}</div>
                  </td>
                  <td className={td}>{po.supplier?.name}</td>
                  <td className={td}>{po.warehouse?.code}</td>
                  <td className={td}>
                    <PurchaseOrderStatusBadge status={po.status} />
                  </td>
                  <td className={`${td} whitespace-nowrap ${po.is_overdue ? 'font-semibold text-warning' : 'text-muted'}`}>
                    {po.expected_at ? formatDate(po.expected_at) : '—'}
                    {po.is_overdue && ' · late'}
                  </td>
                  {/* "4 / 10": units arrived so far out of units ordered */}
                  <td className={`${td} text-right whitespace-nowrap`}>
                    {formatNumber(po.units_received ?? 0)} / {formatNumber(po.units_ordered ?? 0)}
                  </td>
                  <td className={`${td} text-right font-medium`}>{formatMoney(po.total)}</td>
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
