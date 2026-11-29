import { useId, useState } from 'react'
import { useCustomers } from '../../api/orders'
import { Spinner } from '../../components/Busy'
import { controlClass } from '../../components/Field'
import type { Customer } from '../../lib/types'
import { useDebouncedValue } from '../../lib/useDebouncedValue'

/** Search box for customers, built like ProductPicker. */
export function CustomerPicker({ onPick, invalid }: { onPick: (customer: Customer) => void; invalid?: boolean }) {
  const [term, setTerm] = useState('')
  const [open, setOpen] = useState(false)
  const search = useDebouncedValue(term)
  const listId = useId()

  const { data, isFetching } = useCustomers(search)
  const searching = isFetching || term !== search

  return (
    <div className="relative">
      <input
        role="combobox"
        aria-expanded={open}
        aria-controls={listId}
        aria-label="Find a customer"
        aria-invalid={invalid || undefined}
        value={term}
        onChange={(e) => {
          setTerm(e.target.value)
          setOpen(true)
        }}
        onFocus={() => setOpen(true)}
        // Delay closing so a click on an option still lands
        onBlur={() => setTimeout(() => setOpen(false), 150)}
        placeholder="Search by name or email…"
        className={`${controlClass} w-full ${invalid ? 'border-danger' : ''}`}
      />
      {open && (
        <ul id={listId} role="listbox" className="absolute z-10 mt-1 max-h-72 w-full overflow-y-auto rounded-lg border border-line-strong bg-surface-2 py-1 shadow-xl">
          {searching && (
            <li className="flex items-center gap-2 px-3.5 py-2 text-xs text-muted" role="status">
              <Spinner className="size-3" />
              Searching…
            </li>
          )}
          {data?.length === 0 && !searching && <li className="px-3.5 py-2.5 text-sm text-muted">No matching customers</li>}
          {data?.map((customer) => (
            <li key={customer.id} role="option" aria-selected={false}>
              <button
                type="button"
                onClick={() => {
                  onPick(customer)
                  setTerm('')
                  setOpen(false)
                }}
                className="flex w-full flex-col px-3.5 py-2 text-left text-sm hover:bg-surface"
              >
                <span>{customer.name}</span>
                <span className="text-xs text-muted">
                  {customer.email}
                  {customer.city && ` · ${customer.city}`}
                </span>
              </button>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}
