import { createContext, useContext, type ReactNode } from 'react'

export type ToastTone = 'info' | 'warning' | 'danger'

export interface ToastInput {
  title: string
  body?: ReactNode
  tone?: ToastTone
}

export interface Toast extends Required<Omit<ToastInput, 'body'>> {
  id: number
  body?: ReactNode
}

/** show() adds a toast; it disappears by itself after a few seconds. */
export const ToastContext = createContext<{ show: (toast: ToastInput) => void } | null>(null)

export function useToast() {
  const value = useContext(ToastContext)
  if (!value) throw new Error('useToast must be used inside <ToastProvider>')
  return value
}
