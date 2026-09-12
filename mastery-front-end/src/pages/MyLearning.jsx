import { ArrowRight, Bot, ClipboardCheck, FileQuestion, Layers3, Lock, Target } from 'lucide-react'
import { useEffect, useMemo, useState } from 'react'
import { listStudentAssessments, listStudentMastery } from '../api/assessmentCore'
import { fetchCollection, portalPaths } from '../api/portal'
import { LearningPathPanel } from '../components/learning/LearningPathPanel'
import { EmptyState, ListSkeleton, PageIntro, Panel, Pill, ProgressBar, SectionHeader, StatCard } from '../components/ui'
import { canUseAssistant } from '../context/roleNavigation'
import { useUser } from '../context/UserContext'
import { bandFromScore, masteryBand } from '../domain/mastery'

const scoreOf = (item) => Number(item.score ?? item.mastery ?? item.percentage ?? 0)
const nameOf = (item) => item.name || item.topic_name || item.topic?.name || 'Topic'
// The API row id is the mastery-score record; practice keys off the topic.
const idOf = (item) => item.topic_id || item.topic?.id || item.id

function bandOf(item) {
  const raw = item.band ?? item.mastery_band
  return raw ? String(raw).trim().toLowerCase().replace(/\s+/g, '_') : bandFromScore(scoreOf(item))
}

function isLocked(activity) {
  const status = String(activity.status || activity.state || '').toLowerCase()
  if (['scheduled', 'draft', 'locked', 'not_released', 'upcoming'].some((flag) => status.includes(flag))) return true
  const releaseAt = activity.scheduled_release_at || activity.available_at || activity.release_at
  return Boolean(releaseAt && new Date(releaseAt).getTime() > Date.now())
}

export default function MyLearning({ onNavigate }) {
  const { profile, activeRole } = useUser()
  const assistantReady = canUseAssistant(activeRole, profile)
  const [data, setData] = useState({ mastery: [], assessments: [], assignments: [] })
  const [ready, setReady] = useState({ mastery: false, assessments: false, assignments: false })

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
    load('assignments', fetchCollection(portalPaths.assignments))

    return () => {
      cancelled = true
    }
  }, [activeRole])

  const activities = useMemo(() => [
    ...data.assessments.map((item) => ({
      id: `assessment-${item.id}`,
      title: item.title || 'Assessment',
      kind: 'Assessment',
      parent: item.academic_parent?.title || item.session || item.topic?.name || '',
      locked: isLocked(item),
      open: () => onNavigate('assessments', { assessment_id: item.id }),
    })),
    ...data.assignments.map((item) => ({
      id: `assignment-${item.id}`,
      title: item.title || 'Assignment',
      kind: 'Assignment',
      parent: item.academic_parent?.title || item.session || '',
      locked: isLocked(item),
      open: () => onNavigate('assignments', { assignment_id: item.id }),
    })),
  ], [data, onNavigate])

  const overall = data.mastery.length
    ? Math.round(data.mastery.reduce((sum, item) => sum + scoreOf(item), 0) / data.mastery.length)
    : 0

  return (
    <div className="animate-in">
      <PageIntro
        eyebrow="Your diploma"
        title="My Learning"
        description="Your learning topics and every released assessment and assignment in one place. Locked items open when the instructor releases them."
        action={assistantReady ? <button onClick={() => onNavigate('assistant')} className="flex items-center gap-2 rounded-xl bg-mint-500 px-4 py-2.5 text-xs font-bold text-white transition hover:opacity-90"><Bot size={15} /> Ask about this course</button> : null}
      />

      <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard icon={Layers3} label="Learning topics" value={ready.mastery ? String(data.mastery.length) : '…'} hint="In your mastery map" />
        <StatCard icon={FileQuestion} label="Assessments" value={ready.assessments ? String(data.assessments.length) : '…'} hint={`${activities.filter((a) => a.kind === 'Assessment' && !a.locked).length} available`} tone="violet" />
        <StatCard icon={ClipboardCheck} label="Assignments" value={ready.assignments ? String(data.assignments.length) : '…'} hint={`${activities.filter((a) => a.kind === 'Assignment' && !a.locked).length} available`} tone="blue" />
        <StatCard icon={Target} label="Overall progress" value={ready.mastery ? `${overall}%` : '…'} hint="From released evidence" tone="amber" />
      </div>

      <div className="grid gap-4 lg:grid-cols-[minmax(0,1.4fr)_minmax(280px,0.6fr)]">
        <div className="space-y-4">
          {/* Group-isolated session release: what this student's own group has
              reached, which is independent of every other group. onNavigate
              lets a checkpoint open the existing assessment flow. */}
          <LearningPathPanel onNavigate={onNavigate} />

          <Panel>
            <SectionHeader title="Course content" subtitle="Topics update from released assessment and checked practice evidence." action={<button onClick={() => onNavigate('mastery')} className="text-xs font-bold text-teal-700">Mastery map</button>} />
            {ready.mastery ? (!data.mastery.length ? (
              <EmptyState icon={Layers3} title="No topics yet" description="Learning topics appear here once your diploma structure and mastery evidence are available." />
            ) : (
              <div className="divide-y divide-slate-100 px-5 pb-3 pt-4 sm:px-6">
                {data.mastery.map((topic) => {
                  const score = scoreOf(topic)
                  const meta = masteryBand(bandOf(topic))
                  return (
                    <div key={idOf(topic) || nameOf(topic)} className="grid gap-3 py-4 sm:grid-cols-[1fr_auto_minmax(120px,200px)_auto] sm:items-center">
                      <div>
                        <p className="text-xs font-bold text-ink-950">{nameOf(topic)}</p>
                        <p className="mt-1 text-[10px] text-slate-500">{score}% mastery</p>
                      </div>
                      <Pill tone={meta.tone}>{meta.label}</Pill>
                      <ProgressBar value={score} color={meta.bar} />
                      <button onClick={() => onNavigate('practice', { topic_id: idOf(topic) })} className="flex items-center justify-center gap-1 rounded-xl border border-slate-200 px-3 py-2 text-[10px] font-bold text-slate-600 hover:border-mint-400">Practise <ArrowRight size={12} /></button>
                    </div>
                  )
                })}
              </div>
            )) : <ListSkeleton rows={4} />}
          </Panel>

          <Panel>
            <SectionHeader title="Sessions & activities" subtitle="Assessments and assignments assigned to your account." />
            {ready.assessments && ready.assignments ? (!activities.length ? (
              <EmptyState icon={FileQuestion} title="No activities yet" description="Published session quizzes, exams and assignments will appear here when released to you." />
            ) : (
              <div className="divide-y divide-slate-100 px-5 pb-3 pt-4 sm:px-6">
                {activities.map((activity) => (
                  <div key={activity.id} className="flex flex-col gap-3 py-4 sm:flex-row sm:items-center">
                    <div className={`grid h-10 w-10 shrink-0 place-items-center rounded-xl ${activity.locked ? 'bg-slate-100 text-slate-400' : 'bg-teal-50 text-teal-600'}`}>
                      {activity.locked ? <Lock size={16} /> : activity.kind === 'Assignment' ? <ClipboardCheck size={17} /> : <FileQuestion size={17} />}
                    </div>
                    <div className="min-w-0 flex-1">
                      <div className="flex items-center gap-2"><p className="truncate text-xs font-bold text-ink-950">{activity.title}</p><Pill tone={activity.locked ? 'slate' : 'mint'}>{activity.locked ? 'Locked' : 'Available'}</Pill></div>
                      <p className="mt-1 text-[10px] text-slate-500">{activity.kind}{activity.parent ? ` · ${activity.parent}` : ''}</p>
                    </div>
                    <button
                      disabled={activity.locked}
                      onClick={activity.open}
                      className="flex items-center justify-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:cursor-not-allowed disabled:bg-slate-200 disabled:text-slate-400"
                    >
                      Open <ArrowRight size={13} />
                    </button>
                  </div>
                ))}
              </div>
            )) : <ListSkeleton rows={4} />}
          </Panel>
        </div>

        <Panel className="h-fit p-6">
          <p className="text-[11px] font-bold uppercase tracking-[0.16em] text-mint-500">Current focus</p>
          <h3 className="mt-2 font-bold text-ink-950">{profile.track || 'Your diploma'}</h3>
          {profile.cohort && <p className="mt-1 text-xs text-slate-500">{profile.cohort}</p>}
          <div className="mt-4 rounded-xl bg-slate-50 p-4 text-xs leading-5 text-slate-500">
            The Diploma Assistant retrieves only from your released and indexed learning materials. Uploaded material is not available until processing completes.
          </div>
          {assistantReady
            ? <button onClick={() => onNavigate('assistant')} className="mt-4 w-full rounded-xl bg-ink-900 px-4 py-3 text-xs font-bold text-white">Open Diploma Assistant</button>
            : <p className="mt-4 text-xs font-semibold text-amber-700">The assistant opens after you are assigned to a diploma and group.</p>}
        </Panel>
      </div>
    </div>
  )
}
