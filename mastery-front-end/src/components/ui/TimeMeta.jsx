import { Clock } from 'lucide-react'

export function TimeMeta({ children }) {
  return <span className="inline-flex items-center gap-1.5 text-xs text-slate-500"><Clock size={13} />{children}</span>
}
