import { X } from 'lucide-react'
import { useEffect } from 'react'
import { createPortal } from 'react-dom'

const SIZES = { lg: 'max-w-lg', xl: 'max-w-2xl', '2xl': 'max-w-3xl' }

export function Modal({ title, children, onClose, size = 'lg', maxWidth }) {
  useEffect(() => {
    const handleKeyDown = (event) => {
      if (event.key === 'Escape') onClose()
    }

    document.addEventListener('keydown', handleKeyDown)
    return () => document.removeEventListener('keydown', handleKeyDown)
  }, [onClose])

  const handleBackdropClick = (event) => {
    if (event.target === event.currentTarget) onClose()
  }

  return createPortal(
    <div className="fixed inset-0 z-[80] grid place-items-center bg-transparent p-4" onClick={handleBackdropClick}>
      <div className={`max-h-[90vh] w-full ${maxWidth || SIZES[size] || SIZES.lg} overflow-y-auto rounded-2xl border border-slate-200 bg-white shadow-xl`}>
        <div className="flex items-center justify-between border-b border-slate-200 bg-white px-5 py-4">
          <h3 className="text-sm font-bold text-ink-950">{title}</h3>
          <button type="button" onClick={onClose} aria-label="Close" className="grid h-8 w-8 place-items-center rounded-lg text-slate-400 hover:bg-slate-50 hover:text-slate-700"><X size={16} /></button>
        </div>
        <div className="p-5">{children}</div>
      </div>
    </div>,
    document.body,
  )
}