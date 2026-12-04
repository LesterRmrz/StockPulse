import type { ReactNode } from 'react'
import type { RangeDays, ReportFilters } from '../../api/analytics'
import { useWarehouses } from '../../api/catalog'
import { Select } from '../../components/Field'

const RANGES: { value: RangeDays; label: string }[] = [
  { value: '7', label: '7 days' },
  { value: '30', label: '30 days' },
  { value: '90', label: '90 days' },
]

/**
 * The one row of filters above every chart (date range first, then warehouse).
 * Everything below re-renders for the same slice, so the numbers always agree.
 * The values live in the URL (useUrlFilters), so a refresh or a shared link
 * keeps them.
 */
export function ReportFiltersBar({
  filters,
  onChange,
  children,
}: {
  filters: ReportFilters
  onChange: (changes: Partial<ReportFilters>) => void
  children?: ReactNode
}) {
  const { data: warehouses } = useWarehouses()

  return (
    <div className="mb-6 flex flex-wrap items-center gap-3">
      <div role="radiogroup" aria-label="Date range" className="flex rounded-lg border border-line-strong p-1">
        {RANGES.map((range) => (
          <button
            key={range.value}
            type="button"
            role="radio"
            aria-checked={filters.days === range.value}
            onClick={() => onChange({ days: range.value })}
            className={`rounded-md px-3 py-1.5 text-sm transition-colors ${
              filters.days === range.value ? 'bg-surface-2 font-semibold text-ink' : 'text-muted hover:text-ink'
            }`}
          >
            Last {range.label}
          </button>
        ))}
      </div>
      <Select
        aria-label="Warehouse"
        className="w-auto"
        value={filters.warehouse_id}
        onChange={(event) => onChange({ warehouse_id: event.target.value })}
      >
        <option value="">All warehouses</option>
        {warehouses?.map((warehouse) => (
          <option key={warehouse.id} value={warehouse.id}>
            {warehouse.code} · {warehouse.name}
          </option>
        ))}
      </Select>
      {children && <div className="ml-auto flex flex-wrap gap-2">{children}</div>}
    </div>
  )
}
