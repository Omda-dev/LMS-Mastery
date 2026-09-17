import { AlertTriangle, CheckCircle2, Loader2, Sparkles } from 'lucide-react'
import { useRef, useState } from 'react'
import { startAssessmentAiGeneration } from '../../api/assessmentCore'
import { Modal } from '../ui'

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
 *   onClose / onStarted(task)
 */
export function AssessmentGenerateModal({
  assessmentId,
  unsupportedTypeLabels = [],
  onClose,
  onStarted,
}) {
  const [status, setStatus] = useState('configuring') // configuring | submitting | started | already-covered | no-op | error
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')
  // A second POST would create a second background task, so the guard is a
  // ref: it blocks re-entry before React re-renders.
  const inFlight = useRef(false)

  const busy = status === 'submitting'

  const submit = async (force = false) => {
    if (inFlight.current) return
    inFlight.current = true
    setStatus('submitting')
    setError('')
    try {
      const result = await startAssessmentAiGeneration(assessmentId, force ? { force: true } : {})
      if (result.task) {
        onStarted?.(result.task)
        setMessage(result.message)
        setStatus('started')
      } else if (result.covered) {
        setMessage(result.message || 'Every blueprint slot is already covered by approved questions in the Question Bank.')
        setStatus('already-covered')
      } else {
        setMessage(result.message || 'No AI generation needed — every blueprint slot is already covered.')
        setStatus('no-op')
      }
    } catch (failure) {
      setError(failure.message || 'Unable to start AI generation for this blueprint.')
      setStatus('error')
    } finally {
      inFlight.current = false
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
              {busy ? <><Loader2 size={14} className="animate-spin" /> Starting…</> : <><Sparkles size={14} /> Generate with AI anyway</>}
            </button>
          </div>
        </div>
      </Modal>
    )
  }

  if (status === 'started' || status === 'no-op') {
    return (
      <Modal title="Generate with AI" onClose={onClose} size="lg">
        <div className="space-y-4">
          <div className="flex items-start gap-2 rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-xs leading-5 text-emerald-800">
            <CheckCircle2 size={15} className="mt-0.5 shrink-0" />
            <span>{message}</span>
          </div>
          {status === 'started' && (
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
    <Modal title="Generate with AI" onClose={busy ? () => {} : onClose} size="xl">
      <div className="space-y-4">
        <p className="text-sm leading-6 text-slate-600">
          The AI generates questions directly from this assessment&apos;s <strong>saved blueprint</strong>, covering
          every question type the blueprint uses — up to 5 at a time, automatically continuing in the background as the
          shared AI generation limit allows. Questions are automatically added as approved questions ready for Form Assembly.
        </p>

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

        <p className="text-xs font-semibold text-slate-500">
          AI generation will continue in the background. You can leave this page.
        </p>

        <div className="flex justify-end gap-2 pt-1">
          <button type="button" disabled={busy} onClick={onClose} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 disabled:opacity-60">Cancel</button>
          <button
            type="button"
            disabled={busy || unsupportedTypeLabels.length > 0}
            onClick={submit}
            className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60"
          >
            {busy
              ? <><Loader2 size={14} className="animate-spin" /> Starting…</>
              : <><Sparkles size={14} /> {status === 'error' ? 'Try again' : 'Generate with AI'}</>}
          </button>
        </div>
      </div>
    </Modal>
  )
}
