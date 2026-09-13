import { ArrowRight, CheckCircle2, Circle, ClipboardCheck, LayoutDashboard, Target, Trophy } from 'lucide-react'
import { useMemo } from 'react'
import { portalPaths } from '../api/portal'
import { CollectionBanner, DetailSkeleton, PageIntro, Panel, ProgressBar, SectionHeader, StatCard, StatGridSkeleton } from '../components/ui'
import { useUser } from '../context/UserContext'
import { applyPlanProgress, readLearningProgress } from '../domain/learningProgress'
import { useCollection } from '../hooks/useCollection'

export default function LearningProfile({ onNavigate }) {
  const { profile } = useUser()
  const userKey = profile.email || profile.name || 'student'
  const saved = useMemo(() => readLearningProgress(userKey), [userKey])
  const planRemote = useCollection(portalPaths.plan)
  const practiceRemote = useCollection(portalPaths.practice)
  const planItems = applyPlanProgress(planRemote.items, saved.plan)
  const completedPlan = planItems.filter((item) => item.done).length
  const planPercent = planItems.length ? Math.round((completedPlan / planItems.length) * 100) : 0
  const availableQuestionIds = new Set(practiceRemote.items.map((item) => String(item.id)))
  const answeredIds = Object.keys(saved.practice.answers).filter((id) => availableQuestionIds.has(String(id)))
  const revealedIds = Object.keys(saved.practice.revealed).filter((id) => saved.practice.revealed[id] && availableQuestionIds.has(String(id)))
  // Integration-audit Step 5: the practice list response never carries the
  // correct answer any more (PracticeQuestionController::index()) — read the
  // already-revealed correct index PracticePlayer.jsx persisted via the
  // server-backed reveal() call instead of re-deriving it from the list.
  const correct = revealedIds.filter((id) => saved.practice.answers[id] === saved.practice.correctAnswers[id]).length
  const practicePercent = practiceRemote.items.length ? Math.round((answeredIds.length / practiceRemote.items.length) * 100) : 0
  const totalActivities = planItems.length + practiceRemote.items.length
  const overallPercent = totalActivities ? Math.round(((completedPlan + answeredIds.length) / totalActivities) * 100) : 0
  const loading = planRemote.loading || practiceRemote.loading

  return (
    <div className="animate-in">
      <PageIntro
        eyebrow="My profile · Learning progress"
        title="Learning Profile"
        description="A combined view of your saved Today’s Plan and Practice progress on this browser."
        action={<button type="button" onClick={() => onNavigate('dashboard')} className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white"><LayoutDashboard size={14} /> Today’s Plan</button>}
      />
      <CollectionBanner error={planRemote.error || practiceRemote.error} onRetry={() => { planRemote.reload(); practiceRemote.reload() }} />

      {loading ? <StatGridSkeleton className="mb-6" /> : <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard icon={Target} label="Overall progress" value={loading ? '…' : `${overallPercent}%`} hint="Plan + practice" />
        <StatCard icon={CheckCircle2} label="Plan completed" value={`${completedPlan}/${planItems.length}`} hint="Saved activities" tone="violet" />
        <StatCard icon={ClipboardCheck} label="Practice answered" value={`${answeredIds.length}/${practiceRemote.items.length}`} hint="Saved questions" tone="blue" />
        <StatCard icon={Trophy} label="Checked correctly" value={`${correct}/${revealedIds.length}`} hint="Revealed answers" tone="amber" />
      </div>}

      {loading ? <DetailSkeleton /> : <div className="grid gap-6 lg:grid-cols-2">
        <Panel>
          <SectionHeader title="Today’s Plan progress" subtitle={`${completedPlan} completed · ${Math.max(planItems.length - completedPlan, 0)} remaining`} />
          <div className="px-5 py-5 sm:px-6">
            <div className="mb-5 flex items-center gap-3"><div className="flex-1"><ProgressBar value={planPercent} /></div><span className="text-sm font-black text-ink-950">{planPercent}%</span></div>
            <div className="space-y-2">
              {planItems.length ? planItems.map((item) => (
                <div key={item.id} className="flex items-center gap-3 rounded-xl border border-slate-200 px-3 py-3">
                  {item.done ? <CheckCircle2 size={17} className="shrink-0 text-emerald-600" /> : <Circle size={17} className="shrink-0 text-slate-300" />}
                  <div className="min-w-0 flex-1"><p className={`truncate text-xs font-bold text-ink-950 ${item.done ? 'line-through opacity-60' : ''}`}>{item.title}</p><p className="mt-1 truncate text-[10px] text-slate-400">{item.meta || item.reason}</p></div>
                </div>
              )) : <p className="py-6 text-center text-xs text-slate-500">No plan activities are available yet.</p>}
            </div>
            <button type="button" onClick={() => onNavigate('dashboard')} className="mt-5 inline-flex items-center gap-2 text-xs font-bold text-mint-500">Open Today’s Plan <ArrowRight size={14} /></button>
          </div>
        </Panel>

        <Panel>
          <SectionHeader title="Practice progress" subtitle={`${answeredIds.length} answered · ${Math.max(practiceRemote.items.length - answeredIds.length, 0)} remaining`} />
          <div className="px-5 py-5 sm:px-6">
            <div className="mb-5 flex items-center gap-3"><div className="flex-1"><ProgressBar value={practicePercent} /></div><span className="text-sm font-black text-ink-950">{practicePercent}%</span></div>
            <div className="grid gap-3 sm:grid-cols-3">
              <ProgressMetric label="Answered" value={answeredIds.length} />
              <ProgressMetric label="Checked" value={revealedIds.length} />
              <ProgressMetric label="Correct" value={correct} />
            </div>
            <div className="mt-5 rounded-xl bg-slate-50 p-4 text-xs leading-5 text-slate-600">
              Continue Practice to answer remaining questions. Your current answers and position will be restored automatically on this browser.
            </div>
            <button type="button" onClick={() => onNavigate('practice')} className="mt-5 inline-flex items-center gap-2 text-xs font-bold text-mint-500">Continue Practice <ArrowRight size={14} /></button>
          </div>
        </Panel>
      </div>}
    </div>
  )
}

function ProgressMetric({ label, value }) {
  return <div className="rounded-xl border border-slate-200 p-4 text-center"><p className="text-xl font-black text-ink-950">{value}</p><p className="mt-1 text-[10px] font-semibold uppercase tracking-wide text-slate-400">{label}</p></div>
}
