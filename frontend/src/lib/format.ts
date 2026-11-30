// Display helpers. Intl formatters are built once and reused (creating them is slow).

const money = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' })
const number = new Intl.NumberFormat('en-PH')
const dateTime = new Intl.DateTimeFormat('en-PH', { dateStyle: 'medium', timeStyle: 'short' })
const date = new Intl.DateTimeFormat('en-PH', { dateStyle: 'medium' })

/** "1234.5" -> "₱1,234.50". Accepts the API's money strings. */
export function formatMoney(value: string | number | null | undefined): string {
  return value === null || value === undefined ? '—' : money.format(Number(value))
}

export function formatNumber(value: number): string {
  return number.format(value)
}

/** +5 / -3 / 0, for ledger quantity changes */
export function formatChange(value: number): string {
  return value > 0 ? `+${number.format(value)}` : number.format(value)
}

export function formatDateTime(iso: string): string {
  return dateTime.format(new Date(iso))
}

/**
 * For date-only values like "2026-12-01". new Date("2026-12-01") would read it
 * as midnight UTC, which is still the day before in some time zones, so the
 * parts are passed in separately (local midnight).
 */
export function formatDate(isoDate: string): string {
  const [year, month, day] = isoDate.slice(0, 10).split('-').map(Number)
  return date.format(new Date(year, month - 1, day))
}

/** Gross margin as a percentage of the sell price, e.g. "48%" */
export function formatMargin(cost: string, sell: string): string {
  const price = Number(sell)
  if (price <= 0) return '—'
  return `${Math.round(((price - Number(cost)) / price) * 100)}%`
}
