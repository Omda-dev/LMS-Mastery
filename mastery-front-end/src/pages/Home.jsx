import { ArrowRight, Bot, CalendarClock, GraduationCap, ListChecks, MessageSquareText, Target, TrendingUp } from 'lucide-react'
import { useEffect, useMemo, useState } from 'react'
import { listStudentAssessments, listStudentMastery, listStudentResults } from '../api/assessmentCore'
import { fetchCollection, portalPaths } from '../api/portal'
import { loadChatState } from '../components/assistant/chatStorage'
import { EmptyState, ListSkeleton, PageIntro, Panel, Pill, ProgressBar, SectionHeader, StatCard } from '../components/ui'
import { canUseAssistant } from '../context/roleNavigation'
import { useUser } from '../context/UserContext'

const greeting = () => {
  const hour = new Date().getHours()
  if (hour < 12) return 'Good morning'
  if (hour < 18) return 'Good afternoon'
  return 'Good evening'
}

const masteryScore = (item) => Number(item.score ?? item.mastery ?? item.percentage ?? 0)
const masteryName = (item) => item.name || item.topic_name || item.topic?.name || 'Topic'
const masteryId = (item) => item.id || item.topic_id || item.topic?.id

function activityTime(value) {
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return '—'
  return date.toLocaleDateString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
}

export default function Home({ onNavigate }) {
  const { profile, activeRole } = useUser()
  const assistantReady = canUseAssistant(activeRole, profile)
  const userKey = profile.email || profile.name || 'student'
  const [data, setData] = useState({ mastery: [], assessments: [], results: [], plan: [] })
  const [ready, setReady] = useState({ mastery: false, assessments: false, results: false, plan: false })

  const chat = useMemo(() => loadChatState(userKey, profile.firstName), [userKey, profile.firstName])
  const chatThreads = chat.threads.filter((thread) => thread.messages.some((message) => message.role === 'user'))
  const lastThread = chatThreads[0]
  const lastQuestion = lastThread?.messages.filter((message) => message.role === 'user').at(-1)?.text

  useEffect(() => {
    if (activeRole !== 'student') return
    let cancelled = false
    const load = (key, promise) => {
      promise
        .then((value) => {
          if (cancelled) return
          setData((current) => ({ ...current, [key]: Array.isArray(value) ? value : [] }))
        })
        .catch(() => {})
        .finally(() => {
          if (!cancelled) setReady((current) => ({ ...current, [key]: true }))
        })
    }

    load('mastery', listStudentMastery())
    load('assessments', listStudentAssessments())
    load('results', listStudentResults())
    load('plan', fetchCollection(portalPaths.plan))

    return () => {
      cancelled = true
    }
  }, [activeRole])

  const overall = data.mastery.length
    ? Math.round(data.mastery.reduce((sum, item) => sum + masteryScore(item), 0) / data.mastery.length)
    : 0
  const weakest = [...data.mastery].sort((a, b) => masteryScore(a) - masteryScore(b))[0]
  const openPlanItems = data.plan.filter((item) => !item.done).length
  const recent = [...data.results]
    .sort((a, b) => new Date(b.released_at || b.updated_at || b.created_at || 0) - new Date(a.released_at || a.updated_at || a.created_at || 0))
    .slice(0, 5)

  return (
    <div className="animate-in">
      <PageIntro
        eyebrow={new Date().toLocaleDateString(undefined, { weekday: 'long', day: 'numeric', month: 'long' })}
        title={profile.firstName ? `${greeting()}, ${profile.firstName}` : greeting()}
        description="Continue your diploma and ask the Diploma Assistant whenever you need help from your released learning materials."
        action={assistantReady ? <button onClick={() => onNavigate('assistant')} className="flex items-center gap-2 rounded-xl bg-mint-500 px-4 py-2.5 text-xs font-bold text-white transition hover:opacity-90"><Bot size={15} /> Ask Diploma Assistant</button> : null}
      />

      <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard icon={GraduationCap} label="Current diploma" value={profile.track || '—'} hint={profile.cohort || 'Active track'} />
        <StatCard icon={Target} label="Course progress" value={ready.mastery ? `${overall}%` : '…'} hint={ready.mastery ? (data.mastery.length ? 'From your mastery evidence' : 'No evidence yet') : 'Loading mastery'} tone="violet" />
        <StatCard icon={ListChecks} label="Open plan items" value={ready.plan ? String(openPlanItems) : '…'} hint="In today’s plan" tone="blue" />
        <StatCard icon={MessageSquareText} label="AI conversations" value={String(chatThreads.length)} hint="Saved on this device" tone="amber" />
      </div>

      <div className="grid gap-4 lg:grid-cols-2">
        <Panel className="p-6">
          <p className="text-[11px] font-bold uppercase tracking-[0.16em] text-mint-500">Continue learning</p>
          <h3 className="mt-2 text-lg font-bold text-ink-950">{profile.track || 'Your diploma'}</h3>
          <p className="mt-1 text-xs text-slate-500">{profile.cohort ? `${profile.cohort} · ` : ''}Grounded in your released course material.</p>
          <div className="mt-5">
            <div className="mb-2 flex items-center justify-between text-xs"><span className="font-semibold text-slate-600">Overall mastery</span><span className="font-bold text-ink-950">{overall}%</span></div>
            <ProgressBar value={overall} />
          </div>
          <div className="mt-5 flex items-center justify-between rounded-xl bg-slate-50 px-4 py-3">
            <div className="min-w-0">
              <p className="text-[10px] font-bold uppercase tracking-wide text-slate-400">Next up</p>
              <p className="mt-1 truncate text-xs font-bold text-ink-950">{weakest ? masteryName(weakest) : 'Open your mastery map'}</p>
            </div>
            <button
              onClick={() => (weakest ? onNavigate('practice', { topic_id: masteryId(weakest) }) : onNavigate('mastery'))}
              className="flex shrink-0 items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white"
            >
              {weakest ? 'Practise' : 'Open'} <ArrowRight size={13} />
            </button>
          </div>
        </Panel>

        <Panel>
          <SectionHeader title="Recent AI assistance" subtitle={assistantReady ? 'Grounded in your released materials' : 'Available after diploma and group assignment'} action={assistantReady ? <button onClick={() => onNavigate('assistant')} className="text-xs font-bold text-teal-700">Open assistant</button> : null} />
          {!assistantReady ? (
            <div className="px-5 pb-5 sm:px-6"><EmptyState icon={Bot} title="Assistant locked" description="You will be able to ask the Diploma Assistant after an Academic Administrator assigns you to a diploma and group." /></div>
          ) : lastThread ? (
            <div className="px-5 pb-5 pt-2 sm:px-6">
              <button onClick={() => onNavigate('assistant')} className="w-full rounded-xl border border-slate-200 p-4 text-left transition hover:border-mint-400">
                <p className="text-xs font-bold text-ink-950">{lastThread.title}</p>
                {lastQuestion && <p className="mt-1 line-clamp-2 text-xs text-slate-500">{lastQuestion}</p>}
              </button>
              <div className="mt-4 flex items-start gap-3">
                <div className="grid h-9 w-9 shrink-0 place-items-center rounded-xl bg-mint-500 text-white"><Bot size={16} /></div>
                <p className="text-xs leading-5 text-slate-500">The assistant stays inside your scope. It will not answer from general knowledge when your indexed material does not support the question.</p>
              </div>
            </div>
          ) : <EmptyState icon={Bot} title="No conversations yet" description="Ask the Diploma Assistant about a released session and it will appear here." />}
        </Panel>
      </div>

      <Panel className="mt-4">
        <SectionHeader title="Your learning activity" subtitle="Released results from the server" action={<button onClick={() => onNavigate('results')} className="text-xs font-bold text-teal-700">View results</button>} />
        {ready.results ? (!recent.length ? (
          <EmptyState icon={TrendingUp} title="No released results yet" description="When an instructor releases a grade, it will show here with the score and time." />
        ) : (
          <div className="overflow-x-auto px-5 pb-5 sm:px-6">
            <table className="mt-4 w-full text-left text-xs">
              <thead className="text-[10px] uppercase tracking-wider text-slate-400">
                <tr><th className="pb-3">Assessment</th><th className="pb-3">Score</th><th className="pb-3">Released</th></tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {recent.map((item) => (
                  <tr key={item.id || item.attempt_id} className="cursor-pointer" onClick={() => onNavigate('results', { assessmentId: item.assessment_id || item.assessment?.id || item.id })}>
                    <td className="py-3 font-bold text-ink-950">{item.assessment?.title || item.assessment_title || 'Assessment'}</td>
                    <td className="py-3"><Pill tone="mint">{item.percentage != null ? `${item.percentage}%` : (item.score != null ? String(item.score) : 'Released')}</Pill></td>
                    <td className="py-3 text-slate-500">{activityTime(item.released_at || item.updated_at || item.created_at)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )) : <ListSkeleton rows={3} />}
      </Panel>

      {ready.plan && ready.assessments && (
        <button onClick={() => onNavigate('dashboard')} className="mt-4 flex w-full items-center justify-between rounded-2xl border border-slate-200 bg-white p-5 text-left transition hover:border-mint-400">
          <div>
            <p className="text-xs font-bold text-ink-950">Open today’s plan</p>
            <p className="mt-1 text-[11px] text-slate-500">{data.assessments.length} assessment{data.assessments.length === 1 ? '' : 's'} available · {openPlanItems} plan item{openPlanItems === 1 ? '' : 's'} to do</p>
          </div>
          <CalendarClock className="text-mint-500" size={19} />
        </button>
      )}
    </div>
  )
}
