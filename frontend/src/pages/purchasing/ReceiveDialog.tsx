import { useState, type FormEvent } from 'react'
import { useReceivePurchaseOrder } from '../../api/purchasing'
import { Button } from '../../components/Button'
import { FormError, Input } from '../../components/Field'
import { Modal } from '../../components/Modal'
import { errorMessage } from '../../lib/api'
import { formatNumber } from '../../lib/format'
import type { PurchaseOrder } from '../../lib/types'

/**
 * "What came off the truck?" Every line starts at what's still outstanding
 * (a complete delivery); lower a number for a partial one, or set it to 0.
 */
export function ReceiveDialog({ po, onClose }: { po: PurchaseOrder; onClose: () => void }) {
  const receive = useReceivePurchaseOrder()
  const outstanding = (po.items ?? []).filter((item) => item.quantity_received < item.quantity_ordered)

  // item id => what the user typed (strings, so the field can be empty while typing)
  const [quantities, setQuantities] = useState<Record<number, string>>(() =>
    Object.fromEntries(outstanding.map((item) => [item.id, String(item.quantity_ordered - item.quantity_received)])),
  )

  const tooMany = outstanding.some((item) => Number(quantities[item.id]) > item.quantity_ordered - item.quantity_received)
  const units = outstanding.reduce((sum, item) => sum + (Number(quantities[item.id]) || 0), 0)

  function submit(e: FormEvent) {
    e.preventDefault()
    receive.mutate(
      { id: po.id, items: outstanding.map((item) => ({ id: item.id, quantity: Number(quantities[item.id]) || 0 })) },
      { onSuccess: onClose },
    )
  }

  return (
    <Modal
      open
      onClose={onClose}
      title={`Receive ${po.po_number}`}
      footer={
        <>
          <Button onClick={onClose}>Cancel</Button>
          <Button type="submit" form="receive-form" variant="primary" disabled={units === 0 || tooMany || receive.isPending}>
            {receive.isPending ? 'Adding stock…' : `Receive ${formatNumber(units)} units`}
          </Button>
        </>
      }
    >
      <form id="receive-form" onSubmit={submit} className="flex flex-col gap-4">
        <p className="text-sm text-muted">
          Into <strong className="text-ink">{po.warehouse?.code}</strong>. Lower a number if only part of it arrived; the rest stays open for the next delivery.
        </p>
        <ul className="flex flex-col divide-y divide-line rounded-lg border border-line">
          {outstanding.map((item) => {
            const left = item.quantity_ordered - item.quantity_received
            const over = Number(quantities[item.id]) > left
            return (
              <li key={item.id} className="flex flex-wrap items-center gap-3 px-3.5 py-3">
                <div className="min-w-40 flex-1">
                  <div className="text-sm font-medium">{item.product.name}</div>
                  <div className="text-xs text-muted">
                    {formatNumber(left)} of {formatNumber(item.quantity_ordered)} still to come
                  </div>
                </div>
                <div className="w-24">
                  <Input
                    type="number"
                    min={0}
                    max={left}
                    step={1}
                    aria-label={`Units of ${item.product.name} received`}
                    value={quantities[item.id] ?? ''}
                    onChange={(e) => setQuantities({ ...quantities, [item.id]: e.target.value })}
                    invalid={over}
                  />
                </div>
                {over && <p className="w-full text-xs text-danger">Only {formatNumber(left)} more can arrive.</p>}
              </li>
            )
          })}
        </ul>
        <FormError message={receive.isError ? errorMessage(receive.error) : null} />
      </form>
    </Modal>
  )
}
