import type { ReactNode } from 'react'
import { ArrowDownRight, ArrowUpRight } from 'lucide-react'

/**
 * One headline number. `change` is the difference from the previous period,
 * already worked out by the caller (a % or percentage points). Up is good for
 * every number we show, so up = green, down = orange; the arrow and the sign
 * carry the direction too, never the colour alone.
 */
export function KpiTile({
  label,
  value,
  change,
  changeUnit = '%',
  hint,
  hero = false,
}: {
  label: string
  value: string
  change?: number | null
  changeUnit?: '%' | ' pts'
  hint?: ReactNode
  hero?: boolean
}) {
  const hasChange = change !== null && change !== undefined && Number.isFinite(change)
  const up = hasChange && change >= 0

  return (
    <div className={`flex min-w-0 flex-col gap-1 rounded-xl border border-line bg-surface p-4 ${hero ? 'sm:col-span-2 lg:row-span-2 lg:justify-center lg:p-6' : ''}`}>
      <dt className="text-sm text-muted">{label}</dt>
      <dd className={`truncate font-display font-semibold tracking-tight ${hero ? 'text-5xl' : 'text-2xl'}`} title={value}>
        {value}
      </dd>
      {hasChange && (
        <dd className={`flex flex-wrap items-center gap-x-1 text-sm ${up ? 'text-success' : 'text-warning'}`}>
          {up ? <ArrowUpRight size={16} aria-hidden="true" /> : <ArrowDownRight size={16} aria-hidden="true" />}
          <span className="font-medium">
            {up ? '+' : '−'}
            {Math.abs(change).toFixed(1)}
            {changeUnit}
          </span>
          {/* Small tiles have no room for the words; screen readers still get them */}
          <span className={hero ? 'text-muted' : 'sr-only'}>vs previous period</span>
        </dd>
      )}
      {hint && <dd className="text-sm text-muted">{hint}</dd>}
    </div>
  )
}
