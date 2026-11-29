import { ArrowLeft, Ban, PackageCheck, Pencil, Send } from 'lucide-react'
import { useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { usePurchaseOrder, usePurchaseOrderStep } from '../../api/purchasing'
import { useAuth } from '../../auth/auth-context'
import { Button } from '../../components/Button'
import { buttonClass } from '../../components/buttonClass'
import { ConfirmDialog } from '../../components/ConfirmDialog'
import { FormError } from '../../components/Field'
import { LedgerTable } from '../../components/LedgerTable'
import { PageHeader } from '../../components/PageHeader'
import { Stat } from '../../components/Stat'
import { ErrorState, Loading } from '../../components/States'
import { PurchaseOrderStatusBadge } from '../../components/StatusBadge'
import { table, TableCard, td, th, tr } from '../../components/Table'
import { errorMessage } from '../../lib/api'
import { formatDate, formatDateTime, formatMoney, formatNumber } from '../../lib/format'
import type { PurchaseOrder } from '../../lib/types'
import { ReceiveDialog } from './ReceiveDialog'

export function PurchaseOrderDetailPage() {
  const id = Number(useParams().id)
  const { data: po, isPending, isError, error, refetch } = usePurchaseOrder(id)

  return (
    <>
      <Link to="/purchase-orders" className="mb-4 inline-flex items-center gap-1.5 text-sm text-muted hover:text-ink">
        <ArrowLeft size={16} aria-hidden="true" />
        Purchase orders
      </Link>
      {isPending ? <Loading /> : isError ? <ErrorState error={error} onRetry={() => void refetch()} /> : <Details po={po} />}
    </>
  )
}

function Details({ po }: { po: PurchaseOrder }) {
  const { user } = useAuth()
  const step = usePurchaseOrderStep()
  const [receiving, setReceiving] = useState(false)
  const [confirmCancel, setConfirmCancel] = useState(false)

  const items = po.items ?? []
  const unitsOrdered = items.reduce((sum, item) => sum + item.quantity_ordered, 0)
  const unitsReceived = items.reduce((sum, item) => sum + item.quantity_received, 0)

  // Which buttons make sense depends on the status (the API checks it again)
  const canEdit = user?.can.manage_purchasing && po.status === 'draft'
  const canReceive = user?.can.receive_stock && (po.status === 'ordered' || po.status === 'partially_received')
  const canCancel = user?.can.manage_purchasing && (po.status === 'draft' || po.status === 'ordered')

  return (
    <>
      <PageHeader
        title={po.po_number}
        subtitle={
          <span className="inline-flex flex-wrap items-center gap-2">
            <PurchaseOrderStatusBadge status={po.status} />
            {po.supplier?.name} → {po.warehouse?.code} · {po.warehouse?.name}
          </span>
        }
        actions={
          <div className="flex flex-wrap gap-2">
            {canEdit && (
              <>
                <Link to={`/purchase-orders/${po.id}/edit`} className={buttonClass('secondary')}>
                  <Pencil size={16} aria-hidden="true" />
                  Edit
                </Link>
                <Button variant="primary" disabled={step.isPending} onClick={() => step.mutate({ id: po.id, step: 'submit' })}>
                  <Send size={16} aria-hidden="true" />
                  {step.isPending && step.variables?.step === 'submit' ? 'Sending…' : 'Send to supplier'}
                </Button>
              </>
            )}
            {canReceive && (
              <Button variant="primary" onClick={() => setReceiving(true)}>
                <PackageCheck size={16} aria-hidden="true" />
                Receive delivery
              </Button>
            )}
            {canCancel && (
              <Button variant="danger" onClick={() => setConfirmCancel(true)}>
                <Ban size={16} aria-hidden="true" />
                Cancel
              </Button>
            )}
          </div>
        }
      />

      {/* The cancel error is shown in its dialog; this one is for "Send to supplier" */}
      {step.isError && step.variables?.step === 'submit' && (
        <div className="mb-4">
          <FormError message={errorMessage(step.error)} />
        </div>
      )}

      <dl className="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <Stat label="Total" value={formatMoney(po.total)} highlight />
        <Stat label="Received" value={`${formatNumber(unitsReceived)} / ${formatNumber(unitsOrdered)}`} />
        <Stat label="Expected" value={po.expected_at ? formatDate(po.expected_at) : 'On sending'} small warn={po.is_overdue} />
        <Stat label="Lead time" value={`${po.supplier?.lead_time_days ?? '—'} days`} small />
      </dl>

      <Timeline po={po} />

      <h2 className="mb-3 font-display text-xl font-semibold">Items</h2>
      <TableCard>
        <table className={table}>
          <thead>
            <tr>
              <th className={th}>Product</th>
              <th className={`${th} text-right`}>Ordered</th>
              <th className={`${th} text-right`}>Received</th>
              <th className={`${th} text-right`}>Still to come</th>
              <th className={`${th} text-right`}>Unit cost</th>
              <th className={`${th} text-right`}>Line total</th>
            </tr>
          </thead>
          <tbody>
            {items.map((item) => {
              const outstanding = item.quantity_ordered - item.quantity_received
              return (
                <tr key={item.id} className={tr}>
                  <td className={td}>
                    <Link to={`/products/${item.product.id}`} className="font-medium hover:text-accent">
                      {item.product.name}
                    </Link>
                    <div className="text-xs text-muted">{item.product.sku}</div>
                  </td>
                  <td className={`${td} text-right`}>{formatNumber(item.quantity_ordered)}</td>
                  <td className={`${td} text-right`}>{formatNumber(item.quantity_received)}</td>
                  <td className={`${td} text-right ${outstanding > 0 && po.status !== 'cancelled' ? 'font-medium' : 'text-muted'}`}>{formatNumber(outstanding)}</td>
                  <td className={`${td} text-right text-muted`}>{formatMoney(item.unit_cost)}</td>
                  <td className={`${td} text-right`}>{formatMoney(Number(item.unit_cost) * item.quantity_ordered)}</td>
                </tr>
              )
            })}
          </tbody>
        </table>
      </TableCard>

      <h2 className="mt-8 mb-3 font-display text-xl font-semibold">Stock received</h2>
      <LedgerTable movements={po.movements ?? []} empty="Each delivery you receive adds a “Received” row per product here." />

      {receiving && <ReceiveDialog po={po} onClose={() => setReceiving(false)} />}
      <ConfirmDialog
        open={confirmCancel}
        onClose={() => setConfirmCancel(false)}
        title={`Cancel ${po.po_number}?`}
        message="The supplier won't deliver it. It stays in the list as cancelled. Stock doesn't change, because nothing has arrived yet."
        confirmLabel="Cancel purchase order"
        onConfirm={() => step.mutateAsync({ id: po.id, step: 'cancel' })}
      />
    </>
  )
}

/** When each step happened. Only the steps that have happened are shown. */
function Timeline({ po }: { po: PurchaseOrder }) {
  const steps = [
    ['Created', po.created_at, po.created_by],
    ['Sent to supplier', po.ordered_at, null],
    ['Fully received', po.received_at, null],
    ['Cancelled', po.cancelled_at, null],
  ] as const

  return (
    <ol className="mb-8 flex flex-wrap gap-x-6 gap-y-2 text-sm">
      {steps
        .filter(([, at]) => at)
        .map(([label, at, by]) => (
          <li key={label}>
            <span className="text-muted">{label}:</span> {formatDateTime(at!)}
            {by && <span className="text-muted"> by {by}</span>}
          </li>
        ))}
    </ol>
  )
}
