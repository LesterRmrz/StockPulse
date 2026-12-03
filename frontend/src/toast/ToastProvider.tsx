import { useCallback, useMemo, useRef, useState, type ReactNode } from 'react'
import { AlertTriangle, Info, X } from 'lucide-react'
import { ToastContext, type Toast, type ToastInput, type ToastTone } from './toast-context'

const VISIBLE = 4 // older ones are dropped when a fifth arrives
const LIFETIME = 7000 // ms

const toneStyles: Record<ToastTone, string> = {
  info: 'border-l-accent',
  warning: 'border-l-warning',
  danger: 'border-l-danger',
}

/**
 * Small messages in the bottom-right corner (low-stock alerts, for now).
 * aria-live="polite": screen readers announce each new toast without
 * interrupting what they're reading.
 */
export function ToastProvider({ children }: { children: ReactNode }) {
  const [toasts, setToasts] = useState<Toast[]>([])
  const nextId = useRef(1)

  const dismiss = useCallback((id: number) => setToasts((current) => current.filter((toast) => toast.id !== id)), [])

  const show = useCallback(
    ({ title, body, tone = 'info' }: ToastInput) => {
      const id = nextId.current++
      setToasts((current) => [...current, { id, title, body, tone }].slice(-VISIBLE))
      window.setTimeout(() => dismiss(id), LIFETIME)
    },
    [dismiss],
  )

  // Same object every render, so components using useToast() don't re-render for nothing
  const value = useMemo(() => ({ show }), [show])

  return (
    <ToastContext.Provider value={value}>
      {children}
      <div aria-live="polite" className="pointer-events-none fixed right-4 bottom-4 z-[60] flex w-[min(24rem,calc(100vw-2rem))] flex-col gap-2">
        {toasts.map((toast) => (
          <div
            key={toast.id}
            role="status"
            className={`pointer-events-auto flex gap-3 rounded-lg border border-l-4 border-line bg-surface p-3.5 shadow-lg shadow-black/30 ${toneStyles[toast.tone]}`}
          >
            {toast.tone === 'info' ? (
              <Info size={18} className="mt-0.5 shrink-0 text-accent" aria-hidden="true" />
            ) : (
              <AlertTriangle size={18} className={`mt-0.5 shrink-0 ${toast.tone === 'danger' ? 'text-danger' : 'text-warning'}`} aria-hidden="true" />
            )}
            <div className="min-w-0 flex-1 text-sm">
              <p className="font-semibold">{toast.title}</p>
              {toast.body && <div className="mt-0.5 text-muted">{toast.body}</div>}
            </div>
            <button
              type="button"
              onClick={() => dismiss(toast.id)}
              className="-m-1 grid size-8 shrink-0 place-items-center rounded-md text-muted hover:bg-surface-2 hover:text-ink"
              aria-label="Dismiss"
            >
              <X size={16} aria-hidden="true" />
            </button>
          </div>
        ))}
      </div>
    </ToastContext.Provider>
  )
}
