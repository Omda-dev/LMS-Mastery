import { ArrowRight, CalendarClock, CheckCircle2, Clock3, Flame, Pin, Play, Target, TimerReset } from 'lucide-react'
import { useEffect, useMemo, useRef, useState } from 'react'
import { portalPaths } from '../api/portal'
import { CollectionBanner, ListSkeleton, PageIntro, Panel, Pill, SectionHeader, StatCard, StatGridSkeleton } from '../components/ui'
import { useUser } from '../context/UserContext'
import { useCollection } from '../hooks/useCollection'
import { applyPlanProgress, readLearningProgress, savePlanItemProgress } from '../domain/learningProgress'

const todayLabel = () => new Date().toLocaleDateString(undefined, { weekday: 'long', day: 'numeric', month: 'long' })

export default function Dashboard({ onNavigate }) {
  const { profile } = useUser()
  const userKey = profile.email || profile.name || 'student'
  const { items, setItems, loading, error, reload } = useCollection(portalPaths.plan)
  const progressHydrated = useRef(false)
  const [capacity, setCapacity] = useState(90)
  const [editingCapacity, setEditingCapacity] = useState(false)
  const completed = items.filter((item) => item.done).length
  const completion = items.length ? Math.round((completed / items.length) * 100) : 0
  const totalMinutes = useMemo(() => items.filter((item) => !item.done).reduce((sum, item) => sum + Number(String(item.meta || '').match(/\d+(?= min)/)?.[0] || item.minutes || 0), 0), [items])
  const weakest = items.find((item) => item.weakest || item.type === 'practice')
  const nextExam = items.find((item) => item.type === 'exam')
  const openItem = (item) => {
    if (item.type === 'practice') {
      onNavigate('practice', { topic_id: item.topic_id || item.topicId || item.topic?.id || item.id })
      return
    }
    if (item.type === 'exam') {
      onNavigate('assessments', { assessment_id: item.assessment_id || item.assessmentId || item.id })
      return
    }
    onNavigate('assignments', { assignment_id: item.assignment_id || item.id })
  }

  useEffect(() => {
    if (progressHydrated.current || !items.length) return
    progressHydrated.current = true
    setItems((current) => applyPlanProgress(current, readLearningProgress(userKey).plan))
  }, [items.length, setItems, userKey])

  const togglePlanItem = (item) => {
    const done = !item.done
    savePlanItemProgress(userKey, item.id, done)
    setItems((all) => all.map((candidate) => candidate.id === item.id ? { ...candidate, done } : candidate))
  }

  return <div className="animate-in">
    <PageIntro eyebrow={todayLabel()} title={profile.firstName ? `Welcome, ${profile.firstName}` : 'Welcome'} description={`Your personalised plan fits today’s ${capacity}-minute study capacity.`} action={profile.track ? <div className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-right"><p className="text-[10px] font-semibold text-slate-400">{profile.track}</p>{profile.cohort && <p className="text-xs font-bold text-ink-950">{profile.cohort}</p>}</div> : null} />
    <CollectionBanner error={error} onRetry={reload} />
    <div className="relative mb-5 overflow-hidden rounded-2xl bg-ink-900 p-6 text-white shadow-xl shadow-slate-900/10 soft-grid sm:p-7"><div className="relative z-10 flex items-center justify-between gap-6"><div><p className="text-[10px] font-bold uppercase tracking-[0.18em] text-amber-300">Today’s plan</p><h2 className="mt-2 text-2xl font-bold">{loading ? 'Loading…' : `${items.filter((item) => !item.done).length} focused activities`}</h2><p className="mt-1 text-xs text-rose-100/70">Items come from your account on the server.</p></div><div className="relative grid h-20 w-20 shrink-0 place-items-center rounded-full bg-white/10"><svg className="absolute inset-1 h-[72px] w-[72px] -rotate-90" viewBox="0 0 36 36"><path d="M18 2.8a15.2 15.2 0 1 1 0 30.4 15.2 15.2 0 1 1 0-30.4" fill="none" stroke="rgba(255,255,255,.12)" strokeWidth="3"/><path d="M18 2.8a15.2 15.2 0 1 1 0 30.4 15.2 15.2 0 1 1 0-30.4" fill="none" stroke="#d7b34a" strokeWidth="3" strokeDasharray={`${completion},100`} strokeLinecap="round"/></svg><div className="text-center"><p className="text-lg font-black">{completion}%</p><p className="text-[8px] text-rose-100/70">done</p></div></div></div><div className="absolute -bottom-16 -right-10 h-56 w-56 rounded-full bg-white/5 blur-2xl" /></div>
    {loading ? <StatGridSkeleton className="mb-6" /> : <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4"><StatCard icon={Clock3} label="Estimated time" value={`${totalMinutes} min`} hint={totalMinutes <= capacity ? 'Within capacity' : 'Over capacity'} /><StatCard icon={Target} label="Weakest topic" value={weakest?.title || weakest?.topic || '—'} hint={weakest?.reason || 'From your plan'} tone="violet" /><StatCard icon={CalendarClock} label="Next exam" value={nextExam?.title || '—'} hint={nextExam?.meta || 'No exam loaded'} tone="blue" /><StatCard icon={Flame} label="Plan items" value={String(items.length)} hint="From database" tone="amber" /></div>}
    <Panel><SectionHeader title="Plan items" subtitle="Complete, skip with a reason, or open each advisory item." action={<button onClick={() => setEditingCapacity((v) => !v)} className="rounded-xl border border-slate-200 px-3.5 py-2 text-[11px] font-bold text-slate-600 hover:border-mint-400">Study availability</button>} />
      {editingCapacity && <div className="mx-5 mt-4 flex flex-col gap-3 rounded-xl bg-teal-50 p-4 sm:mx-6 sm:flex-row sm:items-center"><div className="flex-1"><p className="text-xs font-bold text-teal-800">Daily study capacity</p><p className="mt-1 text-[10px] text-teal-700">The plan is rebalanced around your available time.</p></div><div className="flex items-center gap-3"><input type="range" min="30" max="180" step="15" value={capacity} onChange={(e) => setCapacity(Number(e.target.value))} className="accent-teal-600" /><span className="min-w-14 rounded-lg bg-white px-2 py-1 text-center text-xs font-bold text-teal-800">{capacity}m</span></div></div>}
      {loading ? <ListSkeleton rows={3} /> : <div className="divide-y divide-slate-100 px-5 pb-2 pt-3 sm:px-6">{!items.length && <p className="py-8 text-center text-sm text-slate-500">No plan items yet. They will appear when the server returns your data.</p>}{items.map((item) => <div key={item.id} className={`flex flex-col gap-4 py-4 transition sm:flex-row sm:items-center ${item.done ? 'opacity-55' : ''}`}><button onClick={() => togglePlanItem(item)} className={`grid h-11 w-11 shrink-0 place-items-center rounded-xl ${item.done ? 'bg-emerald-100 text-emerald-600' : 'bg-teal-50 text-teal-600'}`}>{item.done ? <CheckCircle2 size={19} /> : item.type === 'assignment' ? <Pin size={18} /> : item.type === 'exam' ? <CalendarClock size={18} /> : <Target size={18} />}</button><div className="min-w-0 flex-1"><h3 className={`text-sm font-bold text-ink-950 ${item.done ? 'line-through' : ''}`}>{item.title}</h3><p className="mt-1 text-xs text-slate-500">{item.meta}</p></div><Pill tone={item.type === 'practice' ? 'rose' : item.type === 'assignment' ? 'amber' : 'blue'}>{item.reason}</Pill><button onClick={() => openItem(item)} className="flex items-center justify-center gap-2 rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-600 transition hover:border-mint-400 hover:text-teal-700">{item.action || 'Open'}{item.type === 'practice' ? <Play size={13} /> : <ArrowRight size={13} />}</button></div>)}</div>}
    </Panel>
    <div className="mt-6 grid gap-4 sm:grid-cols-2"><div className="rounded-2xl bg-gradient-to-r from-teal-600 to-cyan-600 p-5 text-white"><TimerReset size={21} /><h3 className="mt-3 font-bold">Need a lighter plan?</h3><p className="mt-1 text-xs text-teal-50/80">Change today’s availability and the schedule will rebalance automatically.</p></div><button onClick={() => onNavigate('mastery')} className="flex items-center justify-between rounded-2xl border border-slate-200 bg-white p-5 text-left"><div><p className="text-xs font-bold text-ink-950">View mastery evidence</p><p className="mt-1 text-[11px] text-slate-500">Open scores returned from your account.</p></div><ArrowRight className="text-mint-500" size={19} /></button></div>
  </div>
}
