import { ArrowLeft, Trash2, X } from 'lucide-react'
import { useState, type FormEvent } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { useWarehouses } from '../../api/catalog'
import { usePlaceOrder } from '../../api/orders'
import { useAuth } from '../../auth/auth-context'
import { Button } from '../../components/Button'
import { Field, FormError, Input, Select } from '../../components/Field'
import { PageHeader } from '../../components/PageHeader'
import { EmptyState } from '../../components/States'
import { errorMessage, fieldErrors } from '../../lib/api'
import { formatMoney, formatNumber } from '../../lib/format'
import { CHANNEL_LABELS } from '../../lib/orderLabels'
import type { Customer, SalesChannel } from '../../lib/types'
import { ProductPicker } from '../inventory/ProductPicker'
import { CustomerPicker } from './CustomerPicker'

interface Line {
  productId: number
  label: string
  available: number
  /** Shown for the running subtotal; the API uses the product's own price */
  unitPrice: string
  quantity: string
}

/**
 * Place an order by hand, e.g. a sale in the shop. The simulator (M4) will
 * place orders through the same API and the same OrderService.
 */
export function NewOrderPage() {
  const { user } = useAuth()
  const navigate = useNavigate()
  const place = usePlaceOrder()
  const { data: warehouses } = useWarehouses()
  const [customer, setCustomer] = useState<Customer | null>(null)
  const [warehouseId, setWarehouseId] = useState('')
  const [channel, setChannel] = useState<SalesChannel>('pos')
  const [paid, setPaid] = useState(true)
  const [lines, setLines] = useState<Line[]>([])

  if (!user?.can.place_orders) return <EmptyState title="Not allowed" />

  const active = warehouses?.filter((warehouse) => warehouse.is_active) ?? []
  const errors = fieldErrors(place.error)
  const overLimit = lines.some((line) => Number(line.quantity) > line.available)
  const subtotal = lines.reduce((sum, line) => sum + (Number(line.quantity) || 0) * Number(line.unitPrice), 0)
  const ready = customer && warehouseId && lines.length > 0 && !overLimit && lines.every((line) => Number(line.quantity) >= 1)

  function changeWarehouse(id: string) {
    setWarehouseId(id)
    setLines([]) // what's available depends on the warehouse, so start the list over
  }

  function updateLine(index: number, quantity: string) {
    setLines(lines.map((line, i) => (i === index ? { ...line, quantity } : line)))
  }

  function submit(e: FormEvent) {
    e.preventDefault()
    if (!customer) return
    place.mutate(
      {
        customer_id: customer.id,
        warehouse_id: Number(warehouseId),
        channel,
        paid,
        items: lines.map((line) => ({ product_id: line.productId, quantity: Number(line.quantity) })),
      },
      { onSuccess: (order) => navigate(`/orders/${order.id}`) },
    )
  }

  return (
    <>
      <Link to="/orders" className="mb-4 inline-flex items-center gap-1.5 text-sm text-muted hover:text-ink">
        <ArrowLeft size={16} aria-hidden="true" />
        Sales orders
      </Link>
      <PageHeader title="New order" subtitle="The stock is taken from the warehouse as soon as the order is placed." />

      <form onSubmit={submit} className="flex max-w-3xl flex-col gap-5 rounded-2xl border border-line bg-surface p-5 sm:p-6">
        <Field label="Customer" error={errors.customer_id}>
          {customer ? (
            <div className="flex min-h-11 items-center justify-between gap-3 rounded-lg border border-line-strong bg-surface-2 px-3.5 py-2">
              <span className="min-w-0">
                <span className="block truncate">{customer.name}</span>
                <span className="text-xs font-normal text-muted">{customer.email}</span>
              </span>
              <Button size="sm" variant="ghost" onClick={() => setCustomer(null)} aria-label="Choose another customer">
                <X size={16} aria-hidden="true" />
              </Button>
            </div>
          ) : (
            <CustomerPicker onPick={setCustomer} invalid={!!errors.customer_id} />
          )}
        </Field>

        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Ship from" error={errors.warehouse_id}>
            <Select required value={warehouseId} onChange={(e) => changeWarehouse(e.target.value)}>
              <option value="" disabled>
                Choose a warehouse
              </option>
              {active.map((warehouse) => (
                <option key={warehouse.id} value={warehouse.id}>
                  {warehouse.code} · {warehouse.name}
                </option>
              ))}
            </Select>
          </Field>
          <Field label="Channel" error={errors.channel}>
            <Select value={channel} onChange={(e) => setChannel(e.target.value as SalesChannel)}>
              {Object.entries(CHANNEL_LABELS).map(([value, label]) => (
                <option key={value} value={value}>
                  {label}
                </option>
              ))}
            </Select>
          </Field>
        </div>

        <div className="flex flex-col gap-3">
          <h2 className="text-sm font-medium">Products</h2>
          {lines.length > 0 && (
            <ul className="flex flex-col divide-y divide-line rounded-lg border border-line">
              {lines.map((line, index) => {
                const error =
                  errors[`items.${index}.quantity`] ?? errors[`items.${index}.product_id`] ?? (Number(line.quantity) > line.available ? `Only ${line.available} available.` : undefined)
                return (
                  <li key={line.productId} className="flex flex-wrap items-center gap-3 px-3.5 py-3">
                    <div className="min-w-48 flex-1">
                      <div className="text-sm font-medium">{line.label}</div>
                      <div className="text-xs text-muted">
                        {formatMoney(line.unitPrice)} each · {formatNumber(line.available)} available
                      </div>
                    </div>
                    <div className="w-24">
                      <Input type="number" min={1} max={line.available} step={1} required aria-label={`Quantity of ${line.label}`} value={line.quantity} onChange={(e) => updateLine(index, e.target.value)} invalid={!!error} />
                    </div>
                    <div className="w-24 text-right text-sm font-medium">{formatMoney((Number(line.quantity) || 0) * Number(line.unitPrice))}</div>
                    <Button size="sm" variant="ghost" onClick={() => setLines(lines.filter((_, i) => i !== index))} aria-label={`Remove ${line.label}`}>
                      <Trash2 size={16} aria-hidden="true" />
                    </Button>
                    {error && <p className="w-full text-xs text-danger">{error}</p>}
                  </li>
                )
              })}
            </ul>
          )}
          {warehouseId ? (
            <ProductPicker
              warehouseId={Number(warehouseId)}
              activeOnly
              exclude={lines.map((line) => line.productId)}
              onPick={(level) =>
                setLines([
                  ...lines,
                  {
                    productId: level.product_id,
                    label: `${level.product?.name} (${level.product?.sku})`,
                    available: level.quantity,
                    unitPrice: level.product?.sell_price ?? '0',
                    quantity: '1',
                  },
                ])
              }
            />
          ) : (
            <p className="text-sm text-muted">Choose the warehouse to ship from first.</p>
          )}
        </div>

        <label className="flex min-h-11 items-center gap-2.5 text-sm">
          <input type="checkbox" checked={paid} onChange={(e) => setPaid(e.target.checked)} className="size-4.5 accent-accent" />
          Payment received (untick to leave it awaiting payment; the stock is still reserved)
        </label>

        <div className="flex items-center justify-between border-t border-line pt-4 text-sm">
          <span className="text-muted">Subtotal (shipping is added when the order is placed)</span>
          <span className="font-display text-xl font-semibold">{formatMoney(subtotal)}</span>
        </div>

        {/* e.g. "Not enough stock" if someone else sold it while this form was open */}
        <FormError message={place.isError ? errorMessage(place.error) : null} />

        <div className="flex justify-end gap-2 border-t border-line pt-5">
          <Button onClick={() => navigate('/orders')}>Cancel</Button>
          <Button type="submit" variant="primary" disabled={!ready || place.isPending}>
            {place.isPending ? 'Placing order…' : 'Place order'}
          </Button>
        </div>
      </form>
    </>
  )
}
