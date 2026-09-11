import { AlertTriangle, CheckCircle2, Loader2, Sparkles } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { generateAssessmentQuestions } from '../../api/assessmentCore'
import { Modal } from '../ui'

const humanizeReason = (reason) => String(reason || 'unknown').replace(/_/g, ' ')
const skipSummary = (skipReasons = {}) => Object.entries(skipReasons)
  .map(([reason, count]) => `${humanizeReason(reason)}: ${count}`)
  .join(', ')

/**
 * AI generation driven by an assessment's SAVED blueprint. There is no form —
 * the blueprint is the only input, so this modal only confirms, runs, and
 * reports. Response handling is the shared Question Bank normalization
 * (`normalizeGenerationResult`), so 201 / 200 benign no-op / partial all behave
 * exactly like the Question Bank flow.
 *
 * Props:
 *   assessmentId          the assessment whose saved blueprint drives generation
 *   unsupportedTypeLabels teacher-facing labels of blueprint types AI can't make
 *   canReachReview        whether this user's role can open the Question Review page
 *   onClose / onGenerated / onNavigate
 */
export function AssessmentGenerateModal({
  assessmentId,
  unsupportedTypeLabels = [],
  canReachReview = false,
  onClose,
  onGenerated,
  onNavigate,
}) {
  const [status, setStatus] = useState('configuring') // configuring | submitting | success | error
  const [error, setError] = useState('')
  const [result, setResult] = useState(null)
  // A second POST would generate a second batch, so the guard is a ref: it blocks
  // re-entry before React re-renders.
  const inFlight = useRef(false)
  const abortRef = useRef(null)

  // Abort an in-flight generation if the modal unmounts (navigation / close).
  useEffect(() => () => abortRef.current?.abort(), [])

  const busy = status === 'submitting'

  const submit = async () => {
    if (inFlight.current) return
    inFlight.current = true
    abortRef.current = new AbortController()
    setStatus('submitting')
    setError('')
    try {
      const generated = await generateAssessmentQuestions(assessmentId, { signal: abortRef.current.signal })
      setResult(generated)
      setStatus('success')
      onGenerated?.(generated)
    } catch (failure) {
      if (abortRef.current?.signal.aborted) return
      // http.js already reduces server payloads to a safe, truncated message.
      setError(failure.message || 'Unable to generate questions for this blueprint.')
      setStatus('error')
    } finally {
      inFlight.current = false
    }
  }

  if (status === 'success' && result) {
    return (
      <Modal title={result.benignNoop ? 'Nothing new to add' : 'AI generation complete'} onClose={onClose} size="xl">
        <div className="space-y-4">
          {result.benignNoop ? (
            <div className="flex items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700">
              <AlertTriangle size={18} className="mt-0.5 shrink-0 text-slate-400" />
              <p>No new questions were added — every question the AI generated was already imported and is in review.</p>
            </div>
          ) : (
            <div className="flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4">
              <CheckCircle2 size={18} className="mt-0.5 shrink-0 text-emerald-600" />
              <div className="space-y-1 text-sm text-emerald-800">
                <p className="font-bold">{result.totalImported} of {result.totalGenerated} questions sent for review.</p>
                {result.partial && (
                  <p className="text-xs font-semibold text-amber-700">
                    {result.totalGenerated - result.totalImported} not imported
                    {skipSummary(result.skipReasons) ? ` (${skipSummary(result.skipReasons)})` : ''}.
                  </p>
                )}
              </div>
            </div>
          )}

          <p className="rounded-xl bg-slate-50 p-3 text-xs leading-5 text-slate-600">
            Generated questions are <strong>In Review</strong> (source: AI). They count toward approved pool
            coverage only after a reviewer approves them — nothing is auto-approved.
          </p>

          <div className="flex flex-wrap justify-end gap-2">
            {canReachReview && onNavigate && (
              <button type="button" onClick={() => { onClose(); onNavigate('question-review') }} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700">
                Go to question review
              </button>
            )}
            <button type="button" onClick={onClose} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white">Done</button>
          </div>
        </div>
      </Modal>
    )
  }

  return (
    <Modal title="Generate with AI" onClose={busy ? () => {} : onClose} size="xl">
      <div className="space-y-4">
        <p className="text-sm leading-6 text-slate-600">
          The AI generates questions directly from this assessment&apos;s <strong>saved blueprint</strong>. It covers
          Single Choice, True / False and Open Response items. Generated questions enter the review queue as
          <strong> In Review</strong> — they do not count as approved coverage until a reviewer approves them.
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

        {busy && (
          <p className="text-xs font-semibold text-slate-500">
            Generating questions with AI — this can take a few minutes. Keep this tab open.
          </p>
        )}

        <div className="flex justify-end gap-2 pt-1">
          <button type="button" disabled={busy} onClick={onClose} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 disabled:opacity-60">Cancel</button>
          <button
            type="button"
            disabled={busy || unsupportedTypeLabels.length > 0}
            onClick={submit}
            className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60"
          >
            {busy
              ? <><Loader2 size={14} className="animate-spin" /> Generating…</>
              : <><Sparkles size={14} /> {status === 'error' ? 'Try again' : 'Generate from blueprint'}</>}
          </button>
        </div>
      </div>
    </Modal>
  )
}
