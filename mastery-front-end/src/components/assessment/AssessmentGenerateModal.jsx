import { AlertTriangle, Boxes, CheckCircle2, Loader2, Sparkles } from 'lucide-react'
import { useCallback, useEffect, useRef, useState } from 'react'
import { getAssessmentCoverage, startAssessmentAiGeneration } from '../../api/assessmentCore'
import { DIFFICULTY_LABELS, QUESTION_TYPE_LABELS } from '../../domain/assessment'
import { formatCoverageDiagnostic } from '../../domain/assessmentCoverage'
import { Modal } from '../ui'

function getTaskId(task) {
  if (!task) return null
  if (task.id) return String(task.id)
  if (task.uuid) return String(task.uuid)
  if (!task._taskKey) {
    task._taskKey = `task-${task.status}-${task.generated ?? 0}-${Math.random()}`
  }
  return task._taskKey
}

/**
 * Background, click-once batched AI generation
 * (AssessmentAiGenerationController / GenerateAssessmentAiBatchJob). This
 * modal's ONLY job is to start a task and confirm that it started — it never
 * waits for a single question to be generated, and the user is free to
 * close it or navigate away immediately afterward. Ongoing progress
 * (N generated, waiting for next batch, cancel) lives in AssessmentBuilder's
 * own progress card, not here — this modal simply hands the resulting task
 * back via onStarted() so that card can pick it up.
 *
 * This replaces the previous synchronous "Generate from blueprint" flow,
 * which called the AI service directly and told the user to "keep this tab
 * open" for several minutes — see the audit for why that could no longer
 * scale to a 5-question/60-second shared quota once a blueprint needs more
 * than 5 questions in one go.
 *
 * Props:
 *   assessmentId          the assessment whose saved blueprint drives generation
 *   unsupportedTypeLabels teacher-facing labels of blueprint types AI can't make
 *   onClose / onStarted(task) / onNavigate(page, params)
 *   aiTask                optional current background task for this assessment
 */
export function AssessmentGenerateModal({
  assessmentId,
  unsupportedTypeLabels = [],
  onClose,
  onStarted,
  onNavigate,
  aiTask = null,
}) {
  const [status, setStatus] = useState('configuring') // configuring | submitting | started | already-covered | awaiting-review | no-op | error
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')
  // A second POST would create a second background task, so the guard is a
  // ref: it blocks re-entry before React re-renders.
  const inFlight = useRef(false)
  const [submittingAction, setSubmittingAction] = useState(null) // null | 'missing' | 'force'

  const [coverageLoading, setCoverageLoading] = useState(Boolean(assessmentId))
  const [coverage, setCoverage] = useState(null)
  const [coverageError, setCoverageError] = useState('')

  const [coverageRefreshing, setCoverageRefreshing] = useState(false)
  const [coverageRefreshError, setCoverageRefreshError] = useState('')
  const [generationCompleted, setGenerationCompleted] = useState(false)
  const [completedTask, setCompletedTask] = useState(null)
  const [currentTask, setCurrentTask] = useState(aiTask)

  const isMountedRef = useRef(true)
  useEffect(() => {
    isMountedRef.current = true
    return () => {
      isMountedRef.current = false
    }
  }, [])

  const completedTaskHandledRef = useRef(new Set())
  const initialTaskWasCompleted = useRef(aiTask?.status === 'completed')

  // Keep currentTask in sync with incoming aiTask prop
  useEffect(() => {
    if (aiTask) {
      setCurrentTask(aiTask)
    }
  }, [aiTask])

  // Initial coverage fetch on mount or assessment change
  useEffect(() => {
    let active = true

    if (!assessmentId) {
      setCoverageLoading(false)
      setCoverage(null)
      setCoverageError('')
      return
    }

    // If modal mounted with an already-completed task, mark generationCompleted but don't double-fetch
    if (initialTaskWasCompleted.current && aiTask?.status === 'completed') {
      const initialKey = getTaskId(aiTask)
      if (initialKey) {
        completedTaskHandledRef.current.add(initialKey)
      }
      setGenerationCompleted(true)
      setCompletedTask(aiTask)
    }

    setCoverageLoading(true)
    setCoverageError('')

    getAssessmentCoverage(assessmentId)
      .then((data) => {
        if (active && isMountedRef.current) {
          setCoverage(data)
          setCoverageLoading(false)
        }
      })
      .catch((err) => {
        if (active && isMountedRef.current) {
          setCoverageError(err?.message || 'Unable to check blueprint coverage.')
          setCoverageLoading(false)
        }
      })

    return () => {
      active = false
    }
  }, [assessmentId])

  // Refresh coverage when a generation task completes
  const handleTaskCompleted = useCallback(async (task) => {
    if (!isMountedRef.current) return
    setGenerationCompleted(true)
    setCompletedTask(task)
    setCoverageRefreshing(true)
    setCoverageRefreshError('')
    setStatus('configuring')

    try {
      const data = await getAssessmentCoverage(assessmentId)
      if (!isMountedRef.current) return
      setCoverage(data)
      setCoverageRefreshError('')
    } catch (err) {
      if (!isMountedRef.current) return
      setCoverage(null)
      setCoverageRefreshError('Generation completed, but coverage could not be refreshed.')
    } finally {
      if (isMountedRef.current) {
        setCoverageRefreshing(false)
      }
    }
  }, [assessmentId])

  // Watch for task status reaching 'completed' from prop or local state
  useEffect(() => {
    const task = currentTask || aiTask
    if (!task || !assessmentId) return

    if (task.status === 'completed') {
      const taskId = getTaskId(task)
      if (taskId && !completedTaskHandledRef.current.has(taskId)) {
        completedTaskHandledRef.current.add(taskId)
        handleTaskCompleted(task)
      }
    }
  }, [assessmentId, aiTask, currentTask, handleTaskCompleted])

  const diagnostic = formatCoverageDiagnostic(coverage)
  const isCovered = Boolean(coverage?.is_covered)
  const gaps = Array.isArray(coverage?.gaps) ? coverage.gaps : []
  const conflicts = Array.isArray(coverage?.conflicts) ? coverage.conflicts : []
  const totalMissing = Number(coverage?.summary?.total_missing) || 0
  const isReviewPending = Boolean(generationCompleted && !isCovered && !coverageRefreshing && !coverageRefreshError)
  const hasConflictsOnly = !isCovered && !isReviewPending && gaps.length === 0 && conflicts.length > 0
  // The backend can now resolve conflict-derived shortfalls too
  // (AssessmentGenerationBatchPlanner::planFromConflicts()), so Missing Only
  // is offered for any real shortfall — definitive gaps, conflicts, or both —
  // not only definitive gaps. Falls back to gaps/conflicts length when an
  // older coverage payload has no `summary.total_missing`.
  const canGenerateMissing = !isCovered && !isReviewPending && (totalMissing > 0 || gaps.length > 0 || conflicts.length > 0)
  const busy = status === 'submitting'

  const handleOpenFormAssembly = () => {
    onClose?.()
    onNavigate?.('form-assembly', { assessmentId })
  }

  const handleOpenQuestionReview = () => {
    onClose?.()
    onNavigate?.('question-review')
  }

  const submit = async (force = false) => {
    if (inFlight.current) return
    inFlight.current = true
    setSubmittingAction(force ? 'force' : 'missing')
    setStatus('submitting')
    setError('')
    setCoverageRefreshError('')
    setGenerationCompleted(false)
    setCompletedTask(null)
    try {
      const result = await startAssessmentAiGeneration(assessmentId, { force: Boolean(force) })
      if (result.awaiting_review || result.data?.awaiting_review) {
        if (!isMountedRef.current) return
        setMessage(
          result.message ||
          'The AI-generated questions are already in the Question Review queue. Once a reviewer approves them, this assessment will be ready to assemble.',
        )
        setStatus('awaiting-review')
        return
      }
      if (result.task) {
        onStarted?.(result.task)
        if (!isMountedRef.current) return
        setMessage(result.message)
        setCurrentTask(result.task)
        if (result.task.status === 'completed') {
          const taskId = getTaskId(result.task)
          if (taskId && !completedTaskHandledRef.current.has(taskId)) {
            completedTaskHandledRef.current.add(taskId)
            handleTaskCompleted(result.task)
          }
        } else {
          setStatus('started')
        }
      } else if (result.covered) {
        if (!isMountedRef.current) return
        setMessage(result.message || 'Every blueprint slot is already covered by approved questions in the Question Bank.')
        setStatus('already-covered')
      } else {
        if (!isMountedRef.current) return
        setMessage(result.message || 'No AI generation needed — every blueprint slot is already covered.')
        setStatus('no-op')
      }
    } catch (failure) {
      if (!isMountedRef.current) return
      setError(failure.message || 'Unable to start AI generation for this blueprint.')
      setStatus('error')
    } finally {
      inFlight.current = false
      if (isMountedRef.current) {
        setSubmittingAction(null)
      }
    }
  }

  if (status === 'already-covered') {
    return (
      <Modal title="Generate with AI" onClose={busy ? () => {} : onClose} size="lg">
        <div className="space-y-4">
          <div className="flex items-start gap-2 rounded-xl border border-blue-200 bg-blue-50 p-3 text-xs leading-5 text-blue-900">
            <CheckCircle2 size={15} className="mt-0.5 shrink-0 text-blue-600" />
            <div>
              <p className="font-bold">Blueprint is already covered</p>
              <p className="mt-0.5">{message}</p>
            </div>
          </div>
          <p className="text-xs leading-5 text-slate-600">
            You can assemble the exam forms now using existing approved questions, or generate fresh questions with AI anyway to add more variety to the question pool.
          </p>
          {error && (
            <div className="flex items-start gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs font-semibold leading-5 text-rose-700">
              <AlertTriangle size={15} className="mt-0.5 shrink-0" />
              <span>{error}</span>
            </div>
          )}
          <div className="flex justify-end gap-2 pt-1">
            <button
              type="button"
              disabled={busy}
              onClick={onClose}
              className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 disabled:opacity-60"
            >
              Use existing questions
            </button>
            <button
              type="button"
              disabled={busy}
              onClick={() => submit(true)}
              className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60"
            >
              {busy ? <><Loader2 size={14} className="animate-spin" /> Starting AI generation…</> : <><Sparkles size={14} /> Generate with AI anyway</>}
            </button>
          </div>
        </div>
      </Modal>
    )
  }

  if (status === 'awaiting-review') {
    return (
      <Modal title="Questions submitted for review" onClose={busy ? () => {} : onClose} size="lg">
        <div className="space-y-4">
          <div className="flex items-start gap-2 rounded-xl border border-blue-200 bg-blue-50 p-3 text-xs leading-5 text-blue-900" data-testid="awaiting-review-banner">
            <CheckCircle2 size={15} className="mt-0.5 shrink-0 text-blue-600" />
            <div>
              <p className="font-bold">Questions submitted for review</p>
              <p className="mt-0.5">
                The AI-generated questions are already in the Question Review queue. Once a reviewer approves them, this assessment will be ready to assemble.
              </p>
              {message && !message.includes('already in the Question Review queue') && (
                <p className="mt-1 text-blue-700">{message}</p>
              )}
            </div>
          </div>
          <p className="text-xs leading-5 text-slate-600">
            Once a reviewer approves the generated questions, this assessment will be ready to assemble. You can track or approve them in the Question Review queue.
          </p>
          <div className="flex justify-end gap-2 pt-1">
            <button
              type="button"
              disabled={busy}
              onClick={onClose}
              className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 disabled:opacity-60"
            >
              Close
            </button>
            <button
              type="button"
              disabled={busy}
              onClick={handleOpenQuestionReview}
              className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60"
            >
              Open Question Review
            </button>
          </div>
        </div>
      </Modal>
    )
  }

  if (status === 'started' || status === 'no-op') {
    const activeTask = aiTask || currentTask
    const isFailed = activeTask?.status === 'failed'
    const isCancelled = activeTask?.status === 'cancelled'

    return (
      <Modal title="Generate with AI" onClose={onClose} size="lg">
        <div className="space-y-4">
          <div className={`flex items-start gap-2 rounded-xl border p-3 text-xs leading-5 ${
            isFailed
              ? 'border-rose-200 bg-rose-50 text-rose-800'
              : isCancelled
                ? 'border-slate-200 bg-slate-50 text-slate-700'
                : 'border-emerald-200 bg-emerald-50 text-emerald-800'
          }`}>
            {isFailed ? (
              <AlertTriangle size={15} className="mt-0.5 shrink-0 text-rose-600" />
            ) : isCancelled ? (
              <AlertTriangle size={15} className="mt-0.5 shrink-0 text-slate-500" />
            ) : (
              <CheckCircle2 size={15} className="mt-0.5 shrink-0" />
            )}
            <div>
              {isFailed ? (
                <>
                  <p className="font-bold">AI generation failed</p>
                  <p className="mt-0.5">{activeTask?.last_error || 'The generation task encountered an error.'}</p>
                </>
              ) : isCancelled ? (
                <>
                  <p className="font-bold">AI generation cancelled</p>
                  <p className="mt-0.5">The generation task was cancelled.</p>
                </>
              ) : (
                <span>{message}</span>
              )}
            </div>
          </div>
          {status === 'started' && !isFailed && !isCancelled && (
            <p className="text-xs leading-5 text-slate-500">
              Generation will continue in the background — up to 5 questions at a time, automatically resuming as the shared AI generation limit allows.
              You can close this dialog, leave Assessment Builder, or refresh the page; progress is tracked on the server and will still be here when you come back.
            </p>
          )}
          <div className="flex justify-end pt-1">
            <button type="button" onClick={onClose} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white">Close</button>
          </div>
        </div>
      </Modal>
    )
  }

  return (
    <Modal title={isReviewPending ? 'Questions submitted for review' : 'Generate with AI'} onClose={busy ? () => {} : onClose} size="xl">
      <div className="space-y-4">
        {!isReviewPending && (
          <p className="text-sm leading-6 text-slate-600">
            The AI generates questions directly from this assessment&apos;s <strong>saved blueprint</strong>, covering
            every question type the blueprint uses — up to 5 at a time, automatically continuing in the background as the
            shared AI generation limit allows. Questions are imported into the Question Review queue for review and approval before Form Assembly.
          </p>
        )}

        {isReviewPending ? (
          <div className="flex items-start gap-2 rounded-xl border border-blue-200 bg-blue-50 p-3 text-xs leading-5 text-blue-900" data-testid="review-pending-banner">
            <CheckCircle2 size={15} className="mt-0.5 shrink-0 text-blue-600" />
            <div>
              <p className="font-bold">Questions submitted for review</p>
              <p className="mt-0.5 text-blue-800">
                {completedTask?.generated != null
                  ? `${completedTask.generated} question${completedTask.generated === 1 ? '' : 's'} generated and awaiting reviewer approval. Once approved, this assessment will be ready to assemble.`
                  : 'The AI-generated questions are in review awaiting reviewer approval. Once approved, this assessment will be ready to assemble.'}
              </p>
            </div>
          </div>
        ) : generationCompleted ? (
          <div className="flex items-start gap-2 rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-xs leading-5 text-emerald-900" data-testid="generation-completed">
            <CheckCircle2 size={15} className="mt-0.5 shrink-0 text-emerald-600" />
            <div>
              <p className="font-bold">AI generation completed</p>
              <p className="mt-0.5 text-emerald-800">
                {completedTask?.generated != null
                  ? `${completedTask.generated} question${completedTask.generated === 1 ? '' : 's'} generated and imported into Question Bank.`
                  : 'Questions have been generated and imported into Question Bank.'}
              </p>
            </div>
          </div>
        ) : null}

        {coverageLoading && (
          <div className="flex items-center gap-2 rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs leading-5 text-slate-600" data-testid="coverage-loading">
            <Loader2 size={14} className="animate-spin text-slate-500" />
            <span>Checking blueprint coverage…</span>
          </div>
        )}

        {coverageRefreshing && (
          <div className="flex items-center gap-2 rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs leading-5 text-slate-600" data-testid="coverage-refreshing">
            <Loader2 size={14} className="animate-spin text-slate-500" />
            <span>Refreshing blueprint coverage…</span>
          </div>
        )}

        {coverageError && (
          <div className="flex items-start gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs leading-5 text-rose-700" data-testid="coverage-error">
            <AlertTriangle size={15} className="mt-0.5 shrink-0" />
            <div>
              <p className="font-bold">Failed to check blueprint coverage</p>
              <p className="mt-0.5">{coverageError}</p>
            </div>
          </div>
        )}

        {coverageRefreshError && (
          <div className="flex items-start gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs leading-5 text-rose-700" data-testid="coverage-refresh-error">
            <AlertTriangle size={15} className="mt-0.5 shrink-0" />
            <div>
              <p className="font-bold">Failed to refresh blueprint coverage</p>
              <p className="mt-0.5">{coverageRefreshError}</p>
            </div>
          </div>
        )}

        {!coverageLoading && !coverageRefreshing && !coverageError && !coverageRefreshError && !isReviewPending && diagnostic && (
          diagnostic.isCovered ? (
            <div className="flex items-start gap-2 rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-xs leading-5 text-emerald-900" data-testid="coverage-diagnostic">
              <CheckCircle2 size={15} className="mt-0.5 shrink-0 text-emerald-600" />
              <div>
                <p className="font-bold">{diagnostic.indicator}</p>
                <p className="mt-0.5 text-emerald-800">{diagnostic.summaryText}</p>
              </div>
            </div>
          ) : (
            <div className="flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs leading-5 text-amber-900" data-testid="coverage-diagnostic">
              <AlertTriangle size={15} className="mt-0.5 shrink-0 text-amber-600" />
              <div className="space-y-0.5">
                <p className="font-bold">{diagnostic.indicator}</p>
                <p className="text-amber-800">{diagnostic.summaryText}</p>
              </div>
            </div>
          )
        )}

        {!coverageLoading && !coverageRefreshing && !coverageError && !coverageRefreshError && !isReviewPending && gaps.length > 0 && (
          <div className="space-y-2 rounded-xl border border-slate-200 bg-slate-50/50 p-3.5" data-testid="missing-requirements">
            <p className="text-xs font-bold uppercase tracking-wider text-slate-500">Missing requirements</p>
            <div className="space-y-2">
              {gaps.map((gap, idx) => {
                const topicName = gap.topic_name || (gap.topic_id ? `Module #${gap.topic_id}` : 'General')
                const diff = DIFFICULTY_LABELS[gap.difficulty] || gap.difficulty || '—'
                const type = QUESTION_TYPE_LABELS[gap.question_type] || gap.question_type || '—'
                const missingCount = gap.missing ?? 1

                return (
                  <div key={idx} className="flex items-start gap-2 text-xs leading-5">
                    <span className="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-amber-500" />
                    <div className="min-w-0 flex-1">
                      <p className="font-semibold text-slate-800">{topicName}</p>
                      <p className="text-slate-500">
                        {diff} · {type} · Missing {missingCount}
                      </p>
                    </div>
                  </div>
                )
              })}
            </div>
          </div>
        )}

        {!coverageLoading && !coverageRefreshing && !coverageError && !coverageRefreshError && hasConflictsOnly && (
          <div className="flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs leading-5 text-amber-900" data-testid="conflict-diagnostic">
            <AlertTriangle size={15} className="mt-0.5 shrink-0 text-amber-600" />
            <div>
              <p className="font-bold">Unresolved combination conflict</p>
              <p className="mt-0.5 text-amber-800">
                The blueprint has conflicting requirements across question types and difficulties, so the missing
                questions can&apos;t be pinned to one definitive slot each. Generate Missing Questions can still
                resolve this shortfall automatically, or use Generate Full Blueprint to regenerate every requirement.
              </p>
            </div>
          </div>
        )}

        {unsupportedTypeLabels.length > 0 && (
          <div className="rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs leading-5 text-amber-800">
            <p className="font-bold">Some blueprint types can&apos;t be generated by AI yet:</p>
            <ul className="mt-1 list-disc pl-4">
              {unsupportedTypeLabels.map((label) => (
                <li key={label}>{label} questions currently need to be added manually.</li>
              ))}
            </ul>
          </div>
        )}

        {error && (
          <div className="flex items-start gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs font-semibold leading-5 text-rose-700">
            <AlertTriangle size={15} className="mt-0.5 shrink-0" />
            <span>{error}</span>
          </div>
        )}

        {!generationCompleted && !isReviewPending && (
          <p className="text-xs font-semibold text-slate-500">
            AI generation will continue in the background. You can leave this page.
          </p>
        )}

        <div className="flex flex-wrap justify-end gap-2 pt-1">
          <button
            type="button"
            disabled={busy}
            onClick={onClose}
            className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 disabled:opacity-60"
          >
            {isReviewPending ? 'Close' : 'Cancel'}
          </button>

          {isReviewPending && (
            <button
              type="button"
              disabled={busy}
              onClick={handleOpenQuestionReview}
              className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white transition disabled:opacity-60"
            >
              Open Question Review
            </button>
          )}

          {!coverageRefreshing && !coverageRefreshError && isCovered && (
            <button
              type="button"
              disabled={busy}
              onClick={handleOpenFormAssembly}
              className="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 transition hover:border-slate-300 disabled:opacity-60"
            >
              <Boxes size={14} /> Open Form Assembly
            </button>
          )}

          {!isReviewPending && (
            <button
              type="button"
              disabled={busy || coverageLoading || coverageRefreshing || unsupportedTypeLabels.length > 0}
              onClick={() => submit(true)}
              className={`inline-flex items-center gap-2 rounded-xl px-4 py-2.5 text-xs font-bold transition disabled:opacity-60 ${
                isCovered && !coverageRefreshing && !coverageRefreshError
                  ? 'bg-ink-900 text-white'
                  : 'border border-slate-200 bg-white text-slate-700 hover:border-slate-300'
              }`}
            >
              {busy && submittingAction === 'force' ? (
                <>
                  <Loader2 size={14} className="animate-spin" /> Starting AI generation…
                </>
              ) : (
                <>
                  {isCovered && !coverageRefreshing && !coverageRefreshError && <Sparkles size={14} />}
                  Generate Full Blueprint
                </>
              )}
            </button>
          )}

          {!coverageRefreshing && !coverageRefreshError && canGenerateMissing && (
            <button
              type="button"
              disabled={busy || coverageLoading || unsupportedTypeLabels.length > 0}
              onClick={() => submit(false)}
              className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white transition disabled:opacity-60"
            >
              {busy && submittingAction === 'missing' ? (
                <>
                  <Loader2 size={14} className="animate-spin" /> Starting AI generation…
                </>
              ) : (
                <>
                  <Sparkles size={14} /> Generate Missing Questions
                </>
              )}
            </button>
          )}
        </div>
      </div>
    </Modal>
  )
}

