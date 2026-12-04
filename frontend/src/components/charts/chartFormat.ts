// Number and date formats used by the charts and KPI tiles.

const compactMoney = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP', notation: 'compact', maximumFractionDigits: 1 })
const shortDay = new Intl.DateTimeFormat('en-PH', { month: 'short', day: 'numeric' })
const longDay = new Intl.DateTimeFormat('en-PH', { weekday: 'short', month: 'short', day: 'numeric' })

/** 12500 -> "₱12.5K", for axes and big tiles where cents are noise */
export function formatMoneyCompact(value: string | number): string {
  return compactMoney.format(Number(value))
}

/** "2026-11-04" -> local midnight (see formatDate in lib/format.ts for why) */
function parseDay(isoDate: string): Date {
  const [year, month, day] = isoDate.split('-').map(Number)
  return new Date(year, month - 1, day)
}

/** "Nov 4" */
export function formatShortDay(isoDate: string): string {
  return shortDay.format(parseDay(isoDate))
}

/** "Wed, Nov 4" */
export function formatLongDay(isoDate: string): string {
  return longDay.format(parseDay(isoDate))
}

/**
 * A round top for the y-axis and its step: max 23,400 with 4 steps
 * -> step 10,000, top 30,000 (ticks 0 / 10K / 20K / 30K). Steps are 1, 2, 2.5
 * or 5 times a power of ten, so tick labels are always clean numbers.
 */
export function niceScale(max: number, steps = 4): { top: number; step: number } {
  if (max <= 0) return { top: steps, step: 1 }
  const raw = max / steps
  const power = 10 ** Math.floor(Math.log10(raw))
  const step = [1, 2, 2.5, 5, 10].map((m) => m * power).find((s) => s >= raw) ?? 10 * power
  return { top: step * Math.ceil(max / step), step }
}

/** Percentage change, or null when there's nothing to compare against */
export function percentChange(value: number, previous: number | null | undefined): number | null {
  if (previous === null || previous === undefined || previous === 0) return null
  return ((value - previous) / previous) * 100
}
