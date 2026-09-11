import { ArrowRight, CheckCircle2, FileQuestion, ShieldCheck } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import {
  extractAttemptId,
  getStudentAssessment,
  listStudentAssessments,
  listStudentAttempts,
  startAttempt,
} from '../api/assessmentCore'
import { EmptyState, ListSkeleton, PageIntro, Panel, Pill, SectionHeader, StatCard, StatGridSkeleton } from '../components/ui'

// Phase O-1: formats a backend ISO datetime for display only. The backend
// (`availability_status` / `can_start_new_attempt`) — not this — is what
// decides whether a start is actually allowed; this only labels the UI.
const formatWhen = (iso) => {
  if (!iso) return ''
  const date = new Date(iso)
  return Number.isNaN(date.getTime()) ? '' : date.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })
}

export default function Assessments({ onNavigate, pageParams }) {
  const [items, setItems] = useState([])
  const [attempts, setAttempts] = useState([])
  const [loadingAssessments, setLoadingAssessments] = useState(true)
  const [loadingAttempts, setLoadingAttempts] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState('')
  const autoStarted = useRef(false)

  useEffect(() => {
    listStudentAssessments()
      .then((assessments) => setItems(Array.isArray(assessments) ? assessments : []))
      .catch((failure) => setError(failure.message))
      .finally(() => setLoadingAssessments(false))
    listStudentAttempts()
      .then((attemptItems) => setAttempts(Array.isArray(attemptItems) ? attemptItems : []))
      .catch((failure) => setError(failure.message))
      .finally(() => setLoadingAttempts(false))
  }, [])

  const start = async (assessment) => {
    setBusy(assessment.id)
    setError('')
    try {
      const detail = await getStudentAssessment(assessment.id).catch(() => assessment)
      const activeId = detail?.active_attempt_id
      let attemptId = activeId
      if (!attemptId) {
        const attempt = await startAttempt(assessment.id)
        attemptId = extractAttemptId(attempt)
      }
      if (!attemptId) throw new Error('Unable to open this assessment attempt.')
      sessionStorage.setItem('mastery.active_attempt', attemptId)
      onNavigate('exam')
    } catch (failure) {
      setError(failure.message)
    } finally {
      setBusy('')
    }
  }

  useEffect(() => {
    const targetId = pageParams?.assessment_id || pageParams?.assessmentId
    if (!targetId || loadingAssessments || autoStarted.current || !items.length) return
    const match = items.find((item) => String(item.id) === String(targetId))
    if (!match) return
    autoStarted.current = true
    start(match)
  }, [items, loadingAssessments, pageParams])

  return (
    <div className="animate-in">
      <PageIntro eyebrow="Server-governed assessments" title="Assessments" description="Start or resume a published assessment. Attempt limits, assigned form and time are controlled by the backend." />
      {loadingAssessments ? <StatGridSkeleton count={3} className="mb-6 xl:grid-cols-3" /> : <div className="mb-6 grid gap-4 sm:grid-cols-3">
        <StatCard icon={FileQuestion} label="Available" value={String(items.length)} />
        <StatCard icon={ShieldCheck} label="Server authority" value="On" tone="violet" />
        <StatCard icon={CheckCircle2} label="Started attempts" value={loadingAttempts ? '…' : String(attempts.length || items.reduce((sum, item) => sum + Number(item.attempts_count || 0), 0))} tone="blue" />
      </div>}
      {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}
      <Panel>
        <SectionHeader title="Your assessments" subtitle="Opening the same active attempt resumes it without resetting time." />
        {loadingAssessments ? <ListSkeleton rows={4} /> : !items.length ? <EmptyState icon={FileQuestion} title="No published assessments" description="Published session quizzes and exams will appear here when they become available to your account." /> : <div className="divide-y divide-slate-100 px-5 pb-3 pt-4 sm:px-6">
          {items.map((item) => {
            // Phase O-1: availability_status/can_start_new_attempt come from
            // the backend (Assessment::availabilityStatus()) — the frontend
            // only labels the UI with them, it never recomputes the window
            // itself from `new Date()`. An active_attempt_id always keeps
            // Resume available regardless of the window, matching the backend
            // (AttemptLifecycleService::startOrResume() never blocks resuming
            // an attempt the student already legitimately started).
            const hasActiveAttempt = Boolean(item.active_attempt_id)
            const isUpcoming = item.availability_status === 'upcoming'
            const isClosed = item.availability_status === 'closed'
            const canAct = hasActiveAttempt || item.availability_status == null || item.availability_status === 'available'
            const disabled = busy === item.id || !canAct

            return (
              <div key={item.id} className="flex flex-col gap-4 py-5 sm:flex-row sm:items-center">
                <div className="grid h-11 w-11 place-items-center rounded-xl bg-teal-50 text-teal-600"><ShieldCheck size={20} /></div>
                <div className="flex-1">
                  <div className="flex flex-wrap items-center gap-2">
                    <h3 className="text-sm font-bold text-ink-950">{item.title}</h3>
                    <Pill tone="mint">{item.status || 'Available'}</Pill>
                    {isUpcoming && <Pill tone="amber">Upcoming</Pill>}
                    {isClosed && <Pill tone="slate">Closed for new attempts</Pill>}
                  </div>
                  <p className="mt-1 text-xs text-slate-500">{String(item.type || 'assessment').replaceAll('_', ' ')} · {item.duration_minutes || 'Untimed'} min · limit {item.attempt_limit ?? '—'}</p>
                  {isUpcoming && item.available_from && <p className="mt-1 text-xs font-semibold text-amber-700">Available from {formatWhen(item.available_from)}</p>}
                  {!isUpcoming && !isClosed && item.last_allowed_start && <p className="mt-1 text-xs text-slate-400">Start by {formatWhen(item.last_allowed_start)}</p>}
                  {isClosed && !hasActiveAttempt && <p className="mt-1 text-xs text-slate-400">New attempts closed {item.last_allowed_start ? `as of ${formatWhen(item.last_allowed_start)}` : ''}</p>}
                </div>
                <button disabled={disabled} title={!canAct ? (isUpcoming ? 'Not open yet' : 'Closed for new attempts') : undefined} onClick={() => start(item)} className="flex items-center justify-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-50">
                  {busy === item.id ? 'Opening…' : hasActiveAttempt ? 'Resume' : item.attempts_count ? 'Resume / Start next' : 'Start exam'}<ArrowRight size={13} />
                </button>
              </div>
            )
          })}
        </div>}
      </Panel>
      {!loadingAttempts && !!attempts.length && (
        <Panel className="mt-6">
          <SectionHeader title="Attempt history" subtitle="Submitted and in-progress attempts returned by the server." />
          <div className="divide-y divide-slate-100 px-5 pb-3 pt-4 sm:px-6">
            {attempts.map((attempt) => (
              <div key={attempt.id || attempt.attempt_id} className="flex items-center justify-between gap-3 py-4">
                <div>
                  <p className="text-sm font-bold text-ink-950">{attempt.assessment?.title || attempt.assessment_title || 'Attempt'}</p>
                  <p className="mt-1 text-xs text-slate-500">{String(attempt.state || attempt.status || '').replaceAll('_', ' ') || 'saved'}</p>
                </div>
                <Pill tone={String(attempt.state || attempt.status) === 'submitted' ? 'mint' : 'amber'}>{String(attempt.state || attempt.status || 'saved').replaceAll('_', ' ')}</Pill>
              </div>
            ))}
          </div>
        </Panel>
      )}
    </div>
  )
}
