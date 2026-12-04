import { useEffect, useRef, useState, type KeyboardEvent, type PointerEvent } from 'react'
import type { TrendPoint } from '../../api/analytics'
import { formatMoney } from '../../lib/format'
import { formatLongDay, formatMoneyCompact, formatShortDay, niceScale } from './chartFormat'

const HEIGHT = 280
const PAD = { top: 12, right: 16, bottom: 28, left: 60 }

const SERIES = [
  { key: 'sales', label: 'Sales', color: 'var(--color-chart-sales)' },
  { key: 'profit', label: 'Gross profit', color: 'var(--color-chart-profit)' },
] as const

/**
 * Sales (area) and gross profit (line) per day, on ONE money axis: both are
 * pesos, so they share a scale (never two y-axes).
 *
 * Drawn as plain SVG at the real pixel width: a ResizeObserver tells us the
 * width, and every x/y is computed from it, so text never stretches.
 * Hover or arrow keys move a crosshair; one tooltip lists both series.
 */
export function TrendChart({ points }: { points: TrendPoint[] }) {
  const box = useRef<HTMLDivElement>(null)
  const [width, setWidth] = useState(0)
  const [active, setActive] = useState<number | null>(null)

  useEffect(() => {
    const element = box.current
    if (!element) return
    const observer = new ResizeObserver(([entry]) => setWidth(entry.contentRect.width))
    observer.observe(element)
    return () => observer.disconnect()
  }, [])

  const values = points.map((p) => ({ sales: Number(p.sales), profit: Number(p.profit) }))
  const { top, step } = niceScale(Math.max(...values.flatMap((v) => [v.sales, v.profit]), 0))
  const innerW = Math.max(width - PAD.left - PAD.right, 1)
  const innerH = HEIGHT - PAD.top - PAD.bottom
  const stepX = points.length > 1 ? innerW / (points.length - 1) : 0
  const x = (i: number) => PAD.left + i * stepX
  // Profit can dip below 0 on a bad day: keep it on the baseline rather than off the chart
  const y = (v: number) => PAD.top + innerH * (1 - Math.max(v, 0) / top)

  const line = (key: 'sales' | 'profit') => values.map((v, i) => `${i ? 'L' : 'M'}${x(i)},${y(v[key])}`).join(' ')
  const area = `${line('sales')} L${x(values.length - 1)},${y(0)} L${x(0)},${y(0)} Z`
  const ticks = Array.from({ length: Math.round(top / step) + 1 }, (_, i) => i * step)
  // About one date label per 110px, always including the last day
  const every = Math.max(1, Math.ceil(points.length / Math.max(1, Math.floor(innerW / 110))))
  const dateLabels = points.map((_, i) => i).filter((i) => (points.length - 1 - i) % every === 0)

  function pick(event: PointerEvent<SVGRectElement>) {
    const left = event.currentTarget.getBoundingClientRect().left
    const i = stepX ? Math.round((event.clientX - left) / stepX) : 0
    setActive(Math.min(points.length - 1, Math.max(0, i)))
  }

  function onKey(event: KeyboardEvent<SVGSVGElement>) {
    if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return
    event.preventDefault()
    const move = event.key === 'ArrowLeft' ? -1 : 1
    setActive((current) => Math.min(points.length - 1, Math.max(0, (current ?? points.length - 1) + move)))
  }

  const point = active !== null ? points[active] : null
  const total = values.reduce((sum, v) => sum + v.sales, 0)

  return (
    <div>
      {/* Legend: two series, so it's always shown; the key mirrors the mark (area = block, line = stroke) */}
      <ul className="mb-3 flex flex-wrap gap-4 text-sm text-muted">
        <li className="flex items-center gap-2">
          <span className="h-3 w-3 rounded-sm" style={{ background: SERIES[0].color }} aria-hidden="true" />
          {SERIES[0].label}
        </li>
        <li className="flex items-center gap-2">
          <span className="h-0.5 w-4 rounded" style={{ background: SERIES[1].color }} aria-hidden="true" />
          {SERIES[1].label}
        </li>
      </ul>

      <div ref={box} className="relative" style={{ height: HEIGHT }}>
        {width > 0 && points.length > 0 && (
          <svg
            width={width}
            height={HEIGHT}
            role="img"
            tabIndex={0}
            aria-label={`Sales and gross profit per day, ${formatShortDay(points[0].date)} to ${formatShortDay(points[points.length - 1].date)}. Total sales ${formatMoney(total)}. Use the left and right arrow keys to read each day.`}
            onKeyDown={onKey}
            onFocus={() => setActive((current) => current ?? points.length - 1)}
            onBlur={() => setActive(null)}
            className="block overflow-visible outline-none focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-accent"
          >
            {/* Gridlines and y labels: hairline, recessive */}
            {ticks.map((t) => (
              <g key={t}>
                <line x1={PAD.left} x2={width - PAD.right} y1={y(t)} y2={y(t)} stroke="var(--color-chart-grid)" strokeWidth={1} />
                <text x={PAD.left - 10} y={y(t)} dy="0.32em" textAnchor="end" className="fill-muted text-xs tabular-nums">
                  {formatMoneyCompact(t)}
                </text>
              </g>
            ))}
            {dateLabels.map((i) => (
              <text key={i} x={x(i)} y={HEIGHT - 6} textAnchor={i === points.length - 1 ? 'end' : 'middle'} className="fill-muted text-xs">
                {formatShortDay(points[i].date)}
              </text>
            ))}

            {/* Sales: a 10% wash under a 2px line. Profit: a 2px line. */}
            <path d={area} fill={SERIES[0].color} fillOpacity={0.1} />
            <path d={line('sales')} fill="none" stroke={SERIES[0].color} strokeWidth={2} strokeLinejoin="round" strokeLinecap="round" />
            <path d={line('profit')} fill="none" stroke={SERIES[1].color} strokeWidth={2} strokeLinejoin="round" strokeLinecap="round" />

            {/* Crosshair: snaps to the nearest day; dots get a 2px ring in the card colour */}
            {active !== null && (
              <g>
                <line x1={x(active)} x2={x(active)} y1={PAD.top} y2={y(0)} stroke="var(--color-muted)" strokeWidth={1} />
                <circle cx={x(active)} cy={y(values[active].sales)} r={4.5} fill={SERIES[0].color} stroke="var(--color-surface)" strokeWidth={2} />
                <circle cx={x(active)} cy={y(values[active].profit)} r={4.5} fill={SERIES[1].color} stroke="var(--color-surface)" strokeWidth={2} />
              </g>
            )}

            {/* The hit area: the whole plot, so readers aim at a day, not at a 2px line */}
            <rect
              x={PAD.left}
              y={PAD.top}
              width={innerW}
              height={innerH}
              fill="transparent"
              onPointerMove={pick}
              onPointerDown={pick}
              onPointerLeave={() => setActive(null)}
            />
          </svg>
        )}

        {point && active !== null && (
          <div
            className="pointer-events-none absolute top-2 z-10 w-48 rounded-lg border border-line-strong bg-canvas/95 p-3 text-sm shadow-lg shadow-black/40"
            // Flip to the left side of the crosshair past the middle, so it never leaves the card
            style={x(active) > width / 2 ? { left: x(active) - 12, transform: 'translateX(-100%)' } : { left: x(active) + 12 }}
          >
            <p className="mb-2 text-xs text-muted">{formatLongDay(point.date)}</p>
            {SERIES.map((s) => (
              <p key={s.key} className="flex items-center justify-between gap-3">
                <span className="flex items-center gap-2 text-xs text-muted">
                  <span className="h-0.5 w-3 rounded" style={{ background: s.color }} aria-hidden="true" />
                  {s.label}
                </span>
                <span className="font-semibold tabular-nums">{formatMoney(point[s.key])}</span>
              </p>
            ))}
            <p className="mt-1 flex justify-between text-xs text-muted">
              <span>Units sold</span>
              <span className="tabular-nums">{point.units}</span>
            </p>
          </div>
        )}
      </div>

      {/* The same numbers as a table, for screen readers and anyone who prefers reading them */}
      <details className="mt-3 text-sm">
        <summary className="cursor-pointer text-muted hover:text-ink">Show as a table</summary>
        <div className="mt-2 max-h-64 overflow-auto rounded-lg border border-line">
          <table className="w-full text-left">
            <thead className="sticky top-0 bg-surface text-xs text-muted">
              <tr>
                <th className="px-3 py-2 font-semibold">Day</th>
                <th className="px-3 py-2 text-right font-semibold">Sales</th>
                <th className="px-3 py-2 text-right font-semibold">Gross profit</th>
                <th className="px-3 py-2 text-right font-semibold">Units</th>
              </tr>
            </thead>
            <tbody>
              {points.map((p) => (
                <tr key={p.date} className="border-t border-line">
                  <td className="px-3 py-1.5">{formatLongDay(p.date)}</td>
                  <td className="px-3 py-1.5 text-right tabular-nums">{formatMoney(p.sales)}</td>
                  <td className="px-3 py-1.5 text-right tabular-nums">{formatMoney(p.profit)}</td>
                  <td className="px-3 py-1.5 text-right tabular-nums">{p.units}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </details>
    </div>
  )
}
