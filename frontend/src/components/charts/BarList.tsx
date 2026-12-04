import type { ReactNode } from 'react'
import { Link } from 'react-router-dom'

export interface BarRow {
  key: string | number
  label: string
  /** Shown under the label: "SP-ELC-0007", "1,922 orders" */
  sub?: string
  /** Where the label links to (optional) */
  to?: string
  /** The size of the bar */
  amount: number
  /** The text at the end of the row: "₱18,154.50" */
  value: ReactNode
}

/**
 * Ranked horizontal bars, one hue (the dataviz rule for comparing parts):
 * largest first, bars on one baseline so lengths compare exactly. Plain HTML,
 * so labels wrap and nothing overflows on a phone. Every value is printed, so
 * no tooltip is needed to read it.
 */
export function BarList({ rows, color, empty = 'Nothing in this period.' }: { rows: BarRow[]; color: string; empty?: string }) {
  if (rows.length === 0) return <p className="py-6 text-sm text-muted">{empty}</p>

  const max = Math.max(...rows.map((row) => row.amount), 0)

  return (
    <ol className="flex flex-col gap-3">
      {rows.map((row) => (
        <li key={row.key} className="grid grid-cols-[minmax(0,1fr)_auto] items-end gap-x-4 gap-y-1.5">
          <div className="min-w-0">
            {row.to ? (
              <Link to={row.to} className="block truncate text-sm font-medium hover:underline">
                {row.label}
              </Link>
            ) : (
              <span className="block truncate text-sm font-medium">{row.label}</span>
            )}
            {row.sub && <span className="block truncate text-xs text-muted">{row.sub}</span>}
          </div>
          <span className="text-right text-sm font-semibold whitespace-nowrap tabular-nums">{row.value}</span>
          {/* Bar: 8px tall (dense list), rounded data end, square at the baseline */}
          <div className="col-span-2 h-2 rounded-r-sm bg-surface-2" aria-hidden="true">
            <div
              className="h-full rounded-r-sm"
              style={{ width: `${max > 0 ? Math.max((row.amount / max) * 100, row.amount > 0 ? 1 : 0) : 0}%`, background: color }}
            />
          </div>
        </li>
      ))}
    </ol>
  )
}
