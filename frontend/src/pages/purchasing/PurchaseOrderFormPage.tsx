import { ArrowLeft, Trash2 } from 'lucide-react'
import { useState, type FormEvent } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { useSuppliers, useWarehouses } from '../../api/catalog'
import { usePurchaseOrder, useSavePurchaseOrder } from '../../api/purchasing'
import { useAuth } from '../../auth/auth-context'
import { Button } from '../../components/Button'
import { Field, FormError, Input, Select } from '../../components/Field'
import { PageHeader } from '../../components/PageHeader'
import { EmptyState, ErrorState, Loading } from '../../components/States'
import { errorMessage, fieldErrors } from '../../lib/api'
import { formatMoney, formatNumber } from '../../lib/format'
import type { PurchaseOrder } from '../../lib/types'
import { ProductPicker } from '../inventory/ProductPicker'

interface Line {
  productId: number
  label: string
  /** Units in the destination warehouse when picked (unknown when editing) */
  inStock?: number
  quantity: string
  unitCost: string
}

/** /purchase-orders/new and /purchase-orders/:id/edit (drafts only) share this page. */
export function PurchaseOrderFormPage() {
  const { user } = useAuth()
  const params = useParams()
  const id = params.id ? Number(params.id) : undefined
  const po = usePurchaseOrder(id ?? 0, { enabled: id !== undefined })

  if (!user?.can.manage_purchasing) {
    return <EmptyState title="Not allowed">Only admins and managers can create purchase orders.</EmptyState>
  }
  if (id !== undefined && po.isPending) return <Loading />
  if (id !== undefined && po.isError) return <ErrorState error={po.error} />
  if (po.data && po.data.status !== 'draft') {
    return <EmptyState title="Can't edit this purchase order">It has been sent to the supplier. Only drafts can be changed.</EmptyState>
  }

  return <PurchaseOrderForm key={id ?? 'new'} po={po.data} />
}

function PurchaseOrderForm({ po }: { po?: PurchaseOrder }) {
  const navigate = useNavigate()
  const save = useSavePurchaseOrder()
  const { data: warehouses } = useWarehouses()
  const { data: suppliers } = useSuppliers({ per_page: 100 })

  const [supplierId, setSupplierId] = useState(po?.supplier ? String(po.supplier.id) : '')
  const [warehouseId, setWarehouseId] = useState(po?.warehouse ? String(po.warehouse.id) : '')
  const [expectedAt, setExpectedAt] = useState(po?.expected_at ?? '')
  const [lines, setLines] = useState<Line[]>(
    (po?.items ?? []).map((item) => ({
      productId: item.product.id,
      label: `${item.product.name} (${item.product.sku})`,
      quantity: String(item.quantity_ordered),
      unitCost: item.unit_cost,
    })),
  )

  const errors = fieldErrors(save.error)
  const active = warehouses?.filter((warehouse) => warehouse.is_active) ?? []
  const total = lines.reduce((sum, line) => sum + (Number(line.quantity) || 0) * (Number(line.unitCost) || 0), 0)
  const backTo = po ? `/purchase-orders/${po.id}` : '/purchase-orders'

  function updateLine(index: number, change: Partial<Line>) {
    setLines(lines.map((line, i) => (i === index ? { ...line, ...change } : line)))
  }

  function submit(e: FormEvent) {
    e.preventDefault()
    save.mutate(
      {
        id: po?.id,
        data: {
          supplier_id: Number(supplierId),
          warehouse_id: Number(warehouseId),
          expected_at: expectedAt || null,
          items: lines.map((line) => ({ product_id: line.productId, quantity: Number(line.quantity), unit_cost: line.unitCost })),
        },
      },
      { onSuccess: (saved) => navigate(`/purchase-orders/${saved.id}`) },
    )
  }

  return (
    <>
      <Link to={backTo} className="mb-4 inline-flex items-center gap-1.5 text-sm text-muted hover:text-ink">
        <ArrowLeft size={16} aria-hidden="true" />
        {po ? po.po_number : 'Purchase orders'}
      </Link>
      <PageHeader
        title={po ? `Edit ${po.po_number}` : 'New purchase order'}
        subtitle="Saved as a draft. Nothing is sent and no stock changes until you send it and receive the goods."
      />

      <form onSubmit={submit} className="flex max-w-4xl flex-col gap-5 rounded-2xl border border-line bg-surface p-5 sm:p-6">
        <div className="grid gap-4 sm:grid-cols-3">
          <Field label="Supplier" error={errors.supplier_id}>
            <Select required value={supplierId} onChange={(e) => setSupplierId(e.target.value)}>
              <option value="" disabled>
                Choose a supplier
              </option>
              {suppliers?.data.map((supplier) => (
                <option key={supplier.id} value={supplier.id}>
                  {supplier.name} ({supplier.lead_time_days} days)
                </option>
              ))}
            </Select>
          </Field>
          <Field label="Deliver to" error={errors.warehouse_id}>
            <Select required value={warehouseId} onChange={(e) => setWarehouseId(e.target.value)}>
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
          <Field label="Expected (optional)" error={errors.expected_at} hint="Empty: the supplier's lead time from the day it's sent">
            <Input type="date" value={expectedAt} onChange={(e) => setExpectedAt(e.target.value)} />
          </Field>
        </div>

        <div className="flex flex-col gap-3">
          <h2 className="text-sm font-medium">Products</h2>
          {lines.length > 0 && (
            <ul className="flex flex-col divide-y divide-line rounded-lg border border-line">
              {lines.map((line, index) => {
                const quantityError = errors[`items.${index}.quantity`]
                const costError = errors[`items.${index}.unit_cost`]
                return (
                  <li key={line.productId} className="flex flex-wrap items-center gap-3 px-3.5 py-3">
                    <div className="min-w-48 flex-1">
                      <div className="text-sm font-medium">{line.label}</div>
                      {line.inStock !== undefined && <div className="text-xs text-muted">{formatNumber(line.inStock)} in stock there now</div>}
                    </div>
                    <label className="flex w-24 flex-col gap-1 text-xs text-muted">
                      Quantity
                      <Input type="number" min={1} step={1} required value={line.quantity} onChange={(e) => updateLine(index, { quantity: e.target.value })} invalid={!!quantityError} />
                    </label>
                    <label className="flex w-28 flex-col gap-1 text-xs text-muted">
                      Unit cost
                      <Input type="number" min={0} step="0.01" required value={line.unitCost} onChange={(e) => updateLine(index, { unitCost: e.target.value })} invalid={!!costError} />
                    </label>
                    <div className="w-28 pt-4 text-right text-sm font-medium">{formatMoney((Number(line.quantity) || 0) * (Number(line.unitCost) || 0))}</div>
                    <Button size="sm" variant="ghost" className="mt-4" onClick={() => setLines(lines.filter((_, i) => i !== index))} aria-label={`Remove ${line.label}`}>
                      <Trash2 size={16} aria-hidden="true" />
                    </Button>
                    {(quantityError || costError) && <p className="w-full text-xs text-danger">{quantityError ?? costError}</p>}
                  </li>
                )
              })}
            </ul>
          )}
          {warehouseId ? (
            // allowEmpty: out-of-stock products are exactly what you buy
            <ProductPicker
              warehouseId={Number(warehouseId)}
              allowEmpty
              exclude={lines.map((line) => line.productId)}
              onPick={(level) =>
                setLines([
                  ...lines,
                  {
                    productId: level.product_id,
                    label: `${level.product?.name} (${level.product?.sku})`,
                    inStock: level.quantity,
                    quantity: String(level.reorder_qty || 1),
                    unitCost: level.product?.cost_price ?? '0.00',
                  },
                ])
              }
            />
          ) : (
            <p className="text-sm text-muted">Choose the warehouse to deliver to first.</p>
          )}
          {errors.items && <p className="text-xs text-danger">{errors.items}</p>}
        </div>

        <div className="flex items-center justify-between border-t border-line pt-4 text-sm">
          <span className="text-muted">Total</span>
          <span className="font-display text-xl font-semibold">{formatMoney(total)}</span>
        </div>

        <FormError message={save.isError && Object.keys(errors).length === 0 ? errorMessage(save.error) : null} />

        <div className="flex justify-end gap-2 border-t border-line pt-5">
          <Button onClick={() => navigate(backTo)}>Cancel</Button>
          <Button type="submit" variant="primary" disabled={!supplierId || !warehouseId || lines.length === 0 || save.isPending}>
            {save.isPending ? 'Saving…' : 'Save draft'}
          </Button>
        </div>
      </form>
    </>
  )
}
