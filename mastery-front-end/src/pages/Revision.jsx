import { CalendarDays, CheckCircle2, Clock3, Edit3, Pin, RefreshCw } from 'lucide-react'
import { useState } from 'react'
import { portalPaths } from '../api/portal'
import { CollectionBanner, PageIntro, Panel, Pill, SectionHeader, StatCard, StatGridSkeleton } from '../components/ui'
import { useUser } from '../context/UserContext'
import { useCollection } from '../hooks/useCollection'

export default function Revision() {
  const { profile } = useUser()
  const { items: days, setItems: setDays, loading, error, reload } = useCollection(portalPaths.revision)
  const [editing, setEditing] = useState(false)
  const [capacity, setCapacity] = useState(90)
  const doneCount = days.filter((item) => item.status === 'done').length
  const nextReview = days.find((item) => item.status === 'upcoming' || item.status === 'today')
  const moveItem = (index) => setDays((all) => all.map((d, i) => i === index ? { ...d, meta: d.meta === 'Skipped' ? '20 min' : 'Skipped', status: d.meta === 'Skipped' ? 'upcoming' : 'skipped' } : d))
  return <div className="animate-in"><PageIntro eyebrow="30-day deterministic schedule" title="Revision Calendar" description="Capacity-bounded work, spaced repetition, and pinned items across your available days." action={profile.track ? <div className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-right"><p className="text-[10px] text-slate-400">{profile.track}</p>{profile.cohort && <p className="text-xs font-bold">{profile.cohort}</p>}</div> : null} />
    <CollectionBanner error={error} onRetry={reload} />
    {loading ? <StatGridSkeleton className="mb-6" /> : <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4"><StatCard icon={Clock3} label="Daily capacity" value={`${capacity} min`} hint="From your plan" /><StatCard icon={CalendarDays} label="This week" value={String(days.length)} hint={`${doneCount} completed`} tone="violet" /><StatCard icon={RefreshCw} label="Next review" value={nextReview?.topic || '—'} hint={nextReview?.meta || 'No items'} tone="blue" /><StatCard icon={Pin} label="Pinned" value={String(days.filter((item) => item.pinned).length)} hint="From database" tone="amber" /></div>}
    <Panel><SectionHeader title="Week of 18 August" subtitle="Your adaptive revision schedule" action={<button onClick={() => setEditing((v) => !v)} className="flex items-center gap-2 rounded-xl border border-slate-200 px-3.5 py-2 text-[11px] font-bold text-slate-600"><Edit3 size={13} />Edit availability</button>} />
      {editing && <div className="mx-5 mt-5 rounded-xl border border-teal-100 bg-teal-50 p-4 sm:mx-6"><div className="flex flex-col gap-3 sm:flex-row sm:items-center"><div className="flex-1"><p className="text-xs font-bold text-teal-800">Available study time per day</p><p className="mt-1 text-[10px] text-teal-700">Adjusting this value rebalances upcoming items only.</p></div><input type="range" min="30" max="180" step="15" value={capacity} onChange={(e) => setCapacity(Number(e.target.value))} className="accent-teal-600" /><span className="rounded-lg bg-white px-3 py-1.5 text-xs font-bold text-teal-800">{capacity} min</span></div></div>}
      <div className="grid gap-3 p-5 sm:grid-cols-2 sm:p-6 lg:grid-cols-5">{loading ? Array.from({ length: 5 }, (_, index) => <div key={index} className="min-h-[170px] animate-pulse rounded-2xl border border-slate-200 bg-slate-100" />) : <>{!days.length && <p className="col-span-full py-8 text-center text-sm text-slate-500">No revision days yet.</p>}{days.map((item,index) => <div key={item.id || item.day || index} className={`rounded-2xl border p-4 ${item.status === 'today' ? 'border-mint-400 bg-teal-50/50' : 'border-slate-200 bg-white'}`}><div className="flex items-center justify-between"><div><p className="text-[10px] font-bold uppercase text-slate-400">{item.day}</p><p className="mt-1 text-lg font-bold text-ink-950">{item.date}</p></div>{item.status === 'done' && <CheckCircle2 size={17} className="text-emerald-500" />}</div><p className="mt-8 min-h-9 text-xs font-bold leading-5 text-ink-950">{item.topic}</p><div className="mt-3 flex items-center justify-between"><Pill tone={item.status === 'done' ? 'mint' : item.status === 'today' ? 'rose' : 'slate'}>{item.meta}</Pill>{item.status !== 'done' && <button onClick={() => moveItem(index)} className="text-[9px] font-bold text-slate-400 hover:text-rose-600">{item.status === 'skipped' ? 'Restore' : 'Skip'}</button>}</div></div>)}</>}</div>
      <div className="mx-5 mb-5 rounded-xl bg-blue-50 px-4 py-3 text-[11px] leading-5 text-blue-700 sm:mx-6 sm:mb-6">Missed items are rebalanced within future capacity. Topics never appear before their teaching session.</div>
    </Panel>
  </div>
}
