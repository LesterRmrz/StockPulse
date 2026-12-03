import { ArrowLeft, Ban, CreditCard, RotateCcw, Truck } from 'lucide-react'
import { useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { useOrder, useOrderStep } from '../../api/orders'
import { useAuth } from '../../auth/auth-context'
import { Button } from '../../components/Button'
import { ConfirmDialog } from '../../components/ConfirmDialog'
import { FormError } from '../../components/Field'
import { LedgerTable } from '../../components/LedgerTable'
import { PageHeader } from '../../components/PageHeader'
import { Stat } from '../../components/Stat'
import { ErrorState, Loading } from '../../components/States'
import { OrderStatusBadge } from '../../components/StatusBadge'
import { table, TableCard, td, th, tr } from '../../components/Table'
import { errorMessage } from '../../lib/api'
import { formatDateTime, formatMoney, formatNumber } from '../../lib/format'
import { CHANNEL_LABELS } from '../../lib/orderLabels'
import type { Order } from '../../lib/types'
import { RefundDialog } from './RefundDialog'

export function OrderDetailPage() {
  const id = Number(useParams().id)
  const { data: order, isPending, isError, error, refetch } = useOrder(id)

  return (
    <>
      <Link to="/orders" className="mb-4 inline-flex items-center gap-1.5 text-sm text-muted hover:text-ink">
        <ArrowLeft size={16} aria-hidden="true" />
        Sales orders
      </Link>
      {isPending ? <Loading /> : isError ? <ErrorState error={error} onRetry={() => void refetch()} /> : <Details order={order} />}
    </>
  )
}

function Details({ order }: { order: Order }) {
  const { user } = useAuth()
  const step = useOrderStep()
  const [confirmCancel, setConfirmCancel] = useState(false)
  const [refunding, setRefunding] = useState(false)

  // Which buttons make sense depends on the status (the API checks it again)
  const canPay = user?.can.place_orders && order.status === 'pending'
  const canFulfil = user?.can.place_orders && order.status === 'paid'
  const canCancel = user?.can.cancel_orders && (order.status === 'pending' || order.status === 'paid')
  const canRefund = user?.can.cancel_orders && order.status === 'fulfilled' && isRefundable(order)
  const running = step.isPending ? step.variables?.step : null

  return (
    <>
      <PageHeader
        title={order.order_number}
        subtitle={
          <span className="inline-flex flex-wrap items-center gap-2">
            <OrderStatusBadge status={order.status} />
            {order.customer?.name} · {CHANNEL_LABELS[order.channel]} · from {order.warehouse?.code}
          </span>
        }
        actions={
          <div className="flex flex-wrap gap-2">
            {canPay && (
              <Button variant="primary" disabled={step.isPending} onClick={() => step.mutate({ id: order.id, step: 'pay' })}>
                <CreditCard size={16} aria-hidden="true" />
                {running === 'pay' ? 'Saving…' : 'Mark as paid'}
              </Button>
            )}
            {canFulfil && (
              <Button variant="primary" disabled={step.isPending} onClick={() => step.mutate({ id: order.id, step: 'fulfil' })}>
                <Truck size={16} aria-hidden="true" />
                {running === 'fulfil' ? 'Saving…' : 'Mark as fulfilled'}
              </Button>
            )}
            {canRefund && (
              <Button variant="danger" onClick={() => setRefunding(true)}>
                <RotateCcw size={16} aria-hidden="true" />
                Refund
              </Button>
            )}
            {canCancel && (
              <Button variant="danger" onClick={() => setConfirmCancel(true)}>
                <Ban size={16} aria-hidden="true" />
                Cancel order
              </Button>
            )}
          </div>
        }
      />

      {/* Errors from pay / fulfil. Cancel and refund show theirs in their dialog. */}
      {step.isError && (step.variables?.step === 'pay' || step.variables?.step === 'fulfil') && (
        <div className="mb-4">
          <FormError message={errorMessage(step.error)} />
        </div>
      )}

      <dl className="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <Stat label="Total" value={formatMoney(order.total)} highlight />
        <Stat label="Items" value={formatMoney(order.subtotal)} />
        <Stat label="Shipping" value={formatMoney(order.shipping_fee)} />
        <Stat label="Gross profit" value={formatMoney(order.gross_profit)} />
      </dl>

      <Timeline order={order} />

      <h2 className="mb-3 font-display text-xl font-semibold">Items</h2>
      <TableCard>
        <table className={table}>
          <thead>
            <tr>
              <th className={th}>Product</th>
              <th className={`${th} text-right`}>Quantity</th>
              <th className={`${th} text-right`}>Unit price</th>
              <th className={`${th} text-right`}>Line total</th>
            </tr>
          </thead>
          <tbody>
            {order.items?.map((item) => (
              <tr key={item.id} className={tr}>
                <td className={td}>
                  <Link to={`/products/${item.product.id}`} className="font-medium hover:text-accent">
                    {item.product.name}
                  </Link>
                  <div className="text-xs text-muted">{item.product.sku}</div>
                </td>
                <td className={`${td} text-right`}>{formatNumber(item.quantity)}</td>
                {/* The price on the day of the sale, not today's price */}
                <td className={`${td} text-right text-muted`}>{formatMoney(item.unit_price)}</td>
                <td className={`${td} text-right font-medium`}>{formatMoney(item.line_total)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </TableCard>

      <h2 className="mt-8 mb-3 font-display text-xl font-semibold">Stock movements</h2>
      <LedgerTable movements={order.movements ?? []} empty="This order didn't change any stock." />

      <ConfirmDialog
        open={confirmCancel}
        onClose={() => setConfirmCancel(false)}
        title={`Cancel ${order.order_number}?`}
        message={`It hasn't shipped, so its ${formatNumber(order.items?.reduce((sum, item) => sum + item.quantity, 0) ?? 0)} units go back on the shelf in ${order.warehouse?.code}.`}
        confirmLabel="Cancel order"
        onConfirm={() => step.mutateAsync({ id: order.id, step: 'cancel' })}
      />
      {refunding && <RefundDialog order={order} onClose={() => setRefunding(false)} />}
    </>
  )
}

/** When each step happened. Only the steps that have happened are shown. */
function Timeline({ order }: { order: Order }) {
  const steps = [
    ['Placed', order.placed_at],
    ['Fulfilled', order.fulfilled_at],
    ['Cancelled', order.cancelled_at],
    ['Refunded', order.refunded_at],
  ] as const

  return (
    <ol className="mb-8 flex flex-wrap gap-x-6 gap-y-2 text-sm">
      {steps
        .filter(([, at]) => at)
        .map(([label, at]) => (
          <li key={label}>
            <span className="text-muted">{label}:</span> {formatDateTime(at!)}
          </li>
        ))}
      {order.status === 'fulfilled' && order.refundable_until && (
        <li>
          <span className="text-muted">{isRefundable(order) ? 'Refundable until' : 'Refund window closed'}:</span>{' '}
          {formatDateTime(order.refundable_until)}
        </li>
      )}
      {order.placed_by && (
        <li>
          <span className="text-muted">Placed by:</span> {order.placed_by}
        </li>
      )}
      {order.customer && (
        <li>
          <span className="text-muted">Customer:</span> {order.customer.email}
          {order.customer.city && ` · ${order.customer.city}`}
        </li>
      )}
    </ol>
  )
}

/** Refunds are accepted for 30 days after shipping. The API checks this again. */
function isRefundable(order: Order) {
  return order.refundable_until !== null && new Date(order.refundable_until) > new Date()
}
