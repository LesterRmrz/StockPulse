import { useState } from 'react'
import { useOrderStep } from '../../api/orders'
import { Button } from '../../components/Button'
import { FormError } from '../../components/Field'
import { Modal } from '../../components/Modal'
import { errorMessage } from '../../lib/api'
import { formatMoney } from '../../lib/format'
import type { Order } from '../../lib/types'

/**
 * A refund gives the money back. Whether the goods go back on the shelf is a
 * separate question: a damaged return can't be sold again.
 */
export function RefundDialog({ order, onClose }: { order: Order; onClose: () => void }) {
  const refund = useOrderStep()
  const [restock, setRestock] = useState(true)

  return (
    <Modal
      open
      onClose={onClose}
      title={`Refund ${order.order_number}?`}
      footer={
        <>
          <Button onClick={onClose}>Cancel</Button>
          <Button variant="danger" disabled={refund.isPending} onClick={() => refund.mutate({ id: order.id, step: 'refund', restock }, { onSuccess: onClose })}>
            {refund.isPending ? 'Refunding…' : `Refund ${formatMoney(order.total)}`}
          </Button>
        </>
      }
    >
      <div className="flex flex-col gap-4">
        <p className="text-sm text-muted">The customer gets {formatMoney(order.total)} back and the order is marked as refunded.</p>
        <label className="flex min-h-11 items-start gap-2.5 text-sm">
          <input type="checkbox" checked={restock} onChange={(e) => setRestock(e.target.checked)} className="mt-0.5 size-4.5 accent-accent" />
          <span>
            Put the items back in stock in {order.warehouse?.code}
            <span className="block text-xs text-muted">Untick if they came back damaged and can't be sold again.</span>
          </span>
        </label>
        <FormError message={refund.isError ? errorMessage(refund.error) : null} />
      </div>
    </Modal>
  )
}
