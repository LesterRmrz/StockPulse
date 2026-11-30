import { FilePlus2 } from 'lucide-react'
import { Link, useNavigate } from 'react-router-dom'
import { useWarehouses } from '../../api/catalog'
import { useReorderSuggestions, useSavePurchaseOrder } from '../../api/purchasing'
import { useAuth } from '../../auth/auth-context'
import { BusyOverlay } from '../../components/Busy'
import { Button } from '../../components/Button'
import { FormError, Select } from '../../components/Field'
import { EmptyState, ErrorState, Loading } from '../../components/States'
import { table, td, th, tr } from '../../components/Table'
import { errorMessage } from '../../lib/api'
import { formatMoney, formatNumber } from '../../lib/format'
import type { ReorderSuggestion } from '../../lib/types'
import { useUrlFilters } from '../../lib/useUrlFilters'

/**
 * Low-stock detection: everything at or below its reorder point that isn't
 * already on an open purchase order, grouped into one draft PO per supplier
 * and warehouse. "Create draft" saves it; you can still edit it before sending.
 */
export function ReorderSuggestionsPage() {
  const { user } = useAuth()
  const { data: warehouses } = useWarehouses()
  const [filters, setFilters] = useUrlFilters({ warehouse_id: '' })
  const allowed = !!user?.can.manage_purchasing
  const { data, isPending, isError, error, refetch, isFetching } = useReorderSuggestions(filters.warehouse_id, { enabled: allowed })

  if (!allowed) return <EmptyState title="Not allowed">Only admins and managers can create purchase orders.</EmptyState>

  return (
    <>
      <div className="mb-4 flex flex-wrap items-center gap-3">
        <Select aria-label="Warehouse" value={filters.warehouse_id} onChange={(e) => setFilters({ warehouse_id: e.target.value })} className="w-auto">
          <option value="">All warehouses</option>
          {warehouses?.map((warehouse) => (
            <option key={warehouse.id} value={warehouse.id}>
              {warehouse.code}
            </option>
          ))}
        </Select>
        {data && (
          <p className="text-sm text-muted">
            {formatNumber(data.length)} purchase order{data.length === 1 ? '' : 's'} suggested ·{' '}
            {formatNumber(data.reduce((sum, group) => sum + group.lines.length, 0))} products
          </p>
        )}
      </div>

      {isPending ? (
        <Loading />
      ) : isError ? (
        <ErrorState error={error} onRetry={() => void refetch()} />
      ) : data.length === 0 ? (
        <EmptyState title="Nothing to reorder">Every product is above its reorder point, or already on an open purchase order.</EmptyState>
      ) : (
        <BusyOverlay busy={isFetching}>
          <div className="flex flex-col gap-4">
            {data.map((group) => (
              <SuggestionCard key={`${group.supplier.id}:${group.warehouse.id}`} group={group} />
            ))}
          </div>
        </BusyOverlay>
      )}
    </>
  )
}

function SuggestionCard({ group }: { group: ReorderSuggestion }) {
  const navigate = useNavigate()
  const save = useSavePurchaseOrder()

  function createDraft() {
    save.mutate(
      {
        data: {
          supplier_id: group.supplier.id,
          warehouse_id: group.warehouse.id,
          expected_at: null,
          items: group.lines.map((line) => ({ product_id: line.product.id, quantity: line.suggested_quantity, unit_cost: line.unit_cost })),
        },
      },
      // Open the new draft: review it, then "Send to supplier"
      { onSuccess: (po) => navigate(`/purchase-orders/${po.id}`) },
    )
  }

  return (
    <section className="rounded-2xl border border-line bg-surface">
      <header className="flex flex-wrap items-center gap-3 border-b border-line p-4">
        <div className="min-w-48 flex-1">
          <h2 className="font-semibold">
            {group.supplier.name} → {group.warehouse.code}
          </h2>
          <p className="text-xs text-muted">
            {group.lines.length} product{group.lines.length === 1 ? '' : 's'} · arrives in about {group.supplier.lead_time_days} days · {formatMoney(group.total)}
          </p>
        </div>
        <Button variant="primary" size="sm" disabled={save.isPending} onClick={createDraft}>
          <FilePlus2 size={16} aria-hidden="true" />
          {save.isPending ? 'Creating…' : 'Create draft'}
        </Button>
        {save.isError && (
          <div className="w-full">
            <FormError message={errorMessage(save.error)} />
          </div>
        )}
      </header>
      <div className="overflow-x-auto">
        <table className={table}>
          <thead>
            <tr>
              <th className={th}>Product</th>
              <th className={`${th} text-right`}>On hand</th>
              <th className={`${th} text-right`}>Reorder point</th>
              <th className={`${th} text-right`}>Order</th>
              <th className={`${th} text-right`}>Unit cost</th>
            </tr>
          </thead>
          <tbody>
            {group.lines.map((line) => (
              <tr key={line.product.id} className={tr}>
                <td className={td}>
                  <Link to={`/products/${line.product.id}`} className="font-medium hover:text-accent">
                    {line.product.name}
                  </Link>
                  <div className="text-xs text-muted">{line.product.sku}</div>
                </td>
                <td className={`${td} text-right font-medium ${line.quantity === 0 ? 'text-danger' : 'text-warning'}`}>{formatNumber(line.quantity)}</td>
                <td className={`${td} text-right text-muted`}>{formatNumber(line.reorder_point)}</td>
                <td className={`${td} text-right font-medium`}>{formatNumber(line.suggested_quantity)}</td>
                <td className={`${td} text-right text-muted`}>{formatMoney(line.unit_cost)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </section>
  )
}
