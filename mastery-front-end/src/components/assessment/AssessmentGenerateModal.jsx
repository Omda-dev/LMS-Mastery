import { AlertTriangle, Loader2, Sparkles } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { generateAssessmentQuestions } from '../../api/assessmentCore'
import { GeneratedQuestionsResults } from '../question-bank'
import { Modal } from '../ui'

/**
 * AI generation driven by an assessment's SAVED blueprint. There is no form —
 * the blueprint is the only input, so this modal only confirms and runs
 * generation. The post-generation preview/edit/accept screen itself is the
 * SAME shared component the direct Question Bank generation modal
 * (GenerateWithAiModal) uses (GeneratedQuestionsResults) — only the
 * request-building half differs between the two entry points; the results/
 * edit/accept layer, and the generationAcceptance domain helpers it relies
 * on, are never duplicated. Response handling is the shared Question Bank
 * normalization (`normalizeGenerationResult`), so 201 / 200 benign no-op /
 * partial all behave exactly like the Question Bank flow.
 *
 * Generation-acceptance workflow (Assessment Builder Phase 1): generated
 * questions persist immediately as canonical Question rows with
 * status = draft (source = ai) — never auto-approved, never auto-entered
 * into the QuestionReview queue. The generating Instructor/Academic previews
 * every candidate here and may Edit it (existing QuestionController::update())
 * or Approve it (generation acceptance: draft -> in_review, via the
 * existing, unmodified QuestionController::acceptGenerated()). Governance
 * review (in_review -> approved/rejected, QuestionReviewController::decide())
 * remains entirely separate and unchanged, and none of this ever changes
 * "Approved pool coverage", which only ever counts APPROVED questions.
 *
 * Props:
 *   assessmentId          the assessment whose saved blueprint drives generation
 *   topics                passed straight through to the results screen's embedded QuestionEditor
 *   unsupportedTypeLabels teacher-facing labels of blueprint types AI can't make
 *   canReachReview        whether this user's role can open the Question Review page
 *   onClose / onGenerated / onNavigate
 */
export function AssessmentGenerateModal({
  assessmentId,
  topics = [],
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

  // Generated-results screen: identical to the direct Question Bank
  // generation modal's own success state — same shared component, same
  // per-item Edit/Approve cards, same generationAcceptance state machine.
  // Does NOT auto-close and does NOT collapse to a bare "N sent for review"
  // summary — every generated candidate is shown individually.
  if (status === 'success' && result) {
    return (
      <GeneratedQuestionsResults
        result={result}
        onResultChange={setResult}
        topics={topics}
        onGenerateMore={submit}
        onGoToReview={canReachReview && onNavigate ? () => { onClose(); onNavigate('question-review') } : undefined}
        onClose={onClose}
      />
    )
  }

  return (
    <Modal title="Generate with AI" onClose={busy ? () => {} : onClose} size="xl">
      <div className="space-y-4">
        <p className="text-sm leading-6 text-slate-600">
          The AI generates questions directly from this assessment&apos;s <strong>saved blueprint</strong>, covering
          every question type the blueprint uses. Generated questions start as <strong>drafts</strong> on the next
          screen — edit or approve each one there before it enters the review queue; nothing is sent to review
          automatically.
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
