import { Search } from 'lucide-react'

export function MobileSearch({ value, onChange }) {
  return (
    <div className="relative mb-5 sm:hidden">
      <Search size={17} className="absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400" />
      <input value={value} onChange={(event) => onChange(event.target.value)} placeholder="Search your learning space..." className="h-11 w-full rounded-xl border border-slate-200 bg-white pl-10 pr-4 text-sm outline-none focus:border-mint-400" />
    </div>
  )
}
