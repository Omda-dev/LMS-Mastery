import { AlertTriangle, CheckCircle2, Pencil } from 'lucide-react'
import { useRef, useState } from 'react'
import { acceptGeneratedQuestion } from '../../api/assessmentCore'
import { mergeUpdatedQuestion, resolveAcceptanceState } from '../../domain/generationAcceptance'
import { Modal, Pill } from '../ui'
import { QuestionEditor } from './QuestionEditor'
import { TYPE_LABELS } from './questionForm'

const capitalize = (value) => (value ? String(value)[0].toUpperCase() + String(value).slice(1) : value)
const humanizeReason = (reason) => String(reason || 'unknown').replace(/_/g, ' ')
const skipSummary = (skipReasons = {}) => Object.entries(skipReasons)
  .map(([reason, count]) => `${humanizeReason(reason)}: ${count}`)
  .join(', ')

// Generation acceptance (product intent): each card's own "Approve" is the
// generating user accepting THIS AI-generated question into the existing
// review workflow (draft -> in_review) — it is NOT governance approval
// (that stays Content Reviewer/Academic Administrator, later, in Question
// Review). The title/tooltip below exist specifically so the two are never
// confused.
function GeneratedQuestionCard({ question, acceptance, onEdit, onApprove }) {
  const state = resolveAcceptanceState(question, acceptance)

  return (
    <div className="rounded-xl border border-slate-200 bg-white p-3">
      <p className="line-clamp-2 text-xs font-semibold text-ink-950" title={question.text}>{question.text}</p>
      <div className="mt-2 flex flex-wrap items-center gap-1.5">
        <Pill tone="slate">{TYPE_LABELS[question.type] || question.type}</Pill>
        <Pill tone="slate">{question.topic?.name || 'Topic'}</Pill>
        <Pill tone="slate">{capitalize(question.difficulty)}</Pill>
        {state.accepted ? <Pill tone="mint">Accepted · In review</Pill> : <Pill tone="amber">Draft · awaiting your review</Pill>}
      </div>
      {state.error && <p className="mt-2 text-[11px] font-semibold text-rose-600">{state.error}</p>}
      <div className="mt-3 flex justify-end gap-2 border-t border-slate-100 pt-2.5">
        <button
          type="button" disabled={state.accepted || state.busy} onClick={() => onEdit(question)}
          className="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-[11px] font-bold text-slate-700 transition hover:border-slate-300 disabled:cursor-not-allowed disabled:opacity-50"
        >
          <Pencil size={12} /> Edit
        </button>
        <button
          type="button" disabled={state.accepted || state.busy} onClick={() => onApprove(question)}
          title="Accept this AI-generated question into the existing Question Bank review workflow — this is not the final governance approval."
          // Branded disabled state, never a generic gray: mint/emerald for
          // the completed ("accepted") case (a positive outcome, distinct
          // from the burgundy "blocked" disabled pattern used elsewhere in
          // this app), consistent with this codebase's `Pill tone="mint"`
          // convention for approved/ready states.
          className="rounded-lg border-2 px-3 py-1.5 text-[11px] font-bold shadow-sm transition disabled:cursor-not-allowed disabled:shadow-none enabled:border-transparent enabled:bg-ink-900 enabled:text-white enabled:hover:bg-ink-800 disabled:border-mint-400 disabled:bg-mint-50 disabled:text-mint-700"
        >
          {state.label}
        </button>
      </div>
    </div>
  )
}

/**
 * The shared post-generation preview/edit/accept screen — every AI
 * generation entry point in the app renders results through this one
 * component: direct Question Bank generation (GenerateWithAiModal) and
 * Assessment Builder generation (AssessmentGenerateModal). Both callers
 * already normalize their backend response into the identical shape
 * (api/questionBank.js's normalizeGenerationResult()) before reaching here,
 * so this component only ever needs to know about that shape — never about
 * how the request that produced it was built. The two callers' own
 * generation forms/triggers (topic/session pickers vs. a saved blueprint)
 * stay completely separate; only this results layer, its per-item edit,
 * its per-item accept state, and the generationAcceptance domain helpers
 * are shared, exactly as required.
 *
 * Props:
 *   result          normalizeGenerationResult() shape ({ benignNoop, totalImported,
 *                    totalGenerated, partial, skipReasons, questions })
 *   onResultChange  React-setState-style updater — called as
 *                    onResultChange((current) => nextResultOrCurrent). The
 *                    caller owns `result`'s state; this component never
 *                    keeps its own copy, so it can never drift from
 *                    anything else the caller shows (e.g. a generated-count
 *                    banner elsewhere on the page).
 *   topics          passed straight through to the embedded QuestionEditor
 *   diplomas        passed straight through to the embedded QuestionEditor
 *                    (Diploma → Topic cascading scope)
 *   onGenerateMore  optional — omit to hide the "Generate more" button
 *   onGoToReview    optional, pre-gated by the caller (role/page-access) —
 *                    omit to hide the "Go to question review" button
 *   onClose         closes the whole modal
 */
export function GeneratedQuestionsResults({ result, onResultChange, topics = [], diplomas = [], onGenerateMore, onGoToReview, onClose }) {
  // Per-question request state for this screen's Approve button
  // ({[questionId]: {status: 'accepting'|'idle'|'error', error?}}) — a plain
  // object keyed by id, not a Set/Map, so it's trivial to spread and update
  // one entry without disturbing the others (the exact "editing/approving
  // Q2 must not affect the other nine" requirement).
  const [acceptanceById, setAcceptanceById] = useState({})
  // The generated question currently open in QuestionEditor, or null. Kept
  // as the canonical (already-persisted) question object itself — editing a
  // generated draft reuses the exact same endpoint/component as editing any
  // other question, since it already is a real Question row by this point.
  const [editingQuestion, setEditingQuestion] = useState(null)
  // Prevents a true double-click from firing two accept-generated requests
  // before React re-renders the disabled button.
  const acceptingRef = useRef(new Set())

  // Generation acceptance — NOT governance approval (see this file's other
  // comments and QuestionController::acceptGenerated()'s docblock). Updates
  // only this one card's local state; every other generated question in
  // `result.questions` is untouched.
  const approveGenerated = async (question) => {
    if (acceptingRef.current.has(question.id)) return
    acceptingRef.current.add(question.id)
    setAcceptanceById((current) => ({ ...current, [question.id]: { status: 'accepting' } }))
    try {
      const updated = await acceptGeneratedQuestion(question.id)
      onResultChange((current) => current && { ...current, questions: mergeUpdatedQuestion(current.questions, updated) })
      setAcceptanceById((current) => ({ ...current, [question.id]: { status: 'idle' } }))
    } catch (failure) {
      // A 409 means "no longer awaiting acceptance" — most commonly this
      // exact question already succeeded (a retried request after a dropped
      // response, or a genuine double click that got through). Treat that
      // as already-accepted rather than an error: it is the truth.
      if (failure.status === 409) {
        onResultChange((current) => current && {
          ...current,
          questions: current.questions.map((entry) => entry.id === question.id ? { ...entry, status: 'in_review' } : entry),
        })
        setAcceptanceById((current) => ({ ...current, [question.id]: { status: 'idle' } }))
      } else {
        setAcceptanceById((current) => ({ ...current, [question.id]: { status: 'error', error: failure.message || 'Could not accept this question. Try again.' } }))
      }
    } finally {
      acceptingRef.current.delete(question.id)
    }
  }

  const editGenerated = (question) => setEditingQuestion(question)

  const editSaved = (saved) => {
    setEditingQuestion(null)
    if (!saved) return
    onResultChange((current) => current && { ...current, questions: mergeUpdatedQuestion(current.questions, saved) })
  }

  return (
    <>
      <Modal title={result.benignNoop ? 'Nothing new to add' : 'AI generation complete'} onClose={onClose} maxWidth="max-w-[960px]">
        <div className="space-y-4">
          {result.benignNoop ? (
            <div className="flex items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700">
              <AlertTriangle size={18} className="mt-0.5 shrink-0 text-slate-400" />
              <p>No new questions were added — every question the AI generated was already imported.</p>
            </div>
          ) : (
            <div className="flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4">
              <CheckCircle2 size={18} className="mt-0.5 shrink-0 text-emerald-600" />
              <div className="space-y-1 text-sm text-emerald-800">
                <p className="font-bold">{result.totalImported} of {result.totalGenerated} questions generated.</p>
                <p className="text-xs font-semibold text-emerald-700">Edit any of them, then Approve the ones you want to send into the review workflow. Untouched questions stay as drafts — nothing is sent to review automatically.</p>
                {result.partial && (
                  <p className="text-xs font-semibold text-amber-700">
                    {result.totalGenerated - result.totalImported} not imported
                    {skipSummary(result.skipReasons) ? ` (${skipSummary(result.skipReasons)})` : ''}.
                  </p>
                )}
              </div>
            </div>
          )}

          {!!result.questions.length && (
            <div className="max-h-[50vh] overflow-y-auto pr-1">
              <div className="grid gap-2 sm:grid-cols-2">
                {result.questions.map((question) => (
                  <GeneratedQuestionCard
                    key={question.id} question={question} acceptance={acceptanceById[question.id]}
                    onEdit={editGenerated} onApprove={approveGenerated}
                  />
                ))}
              </div>
            </div>
          )}

          <div className="sticky bottom-0 -mx-5 -mb-5 flex flex-wrap justify-end gap-2 border-t border-slate-100 bg-white px-5 py-4">
            {onGenerateMore && (
              <button type="button" onClick={onGenerateMore} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700">Generate more</button>
            )}
            {onGoToReview && (
              <button type="button" onClick={onGoToReview} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white">Go to question review</button>
            )}
            <button type="button" onClick={onClose} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700">Close</button>
          </div>
        </div>
      </Modal>
      {/* Stacked on top of the results modal — the same established pattern
          QuestionReview.jsx already uses (ReviewDetails + QuestionEditor
          simultaneously) — so approving/reviewing the rest of the batch is
          never lost while one question is being edited. */}
      {editingQuestion && (
        <QuestionEditor question={editingQuestion} topics={topics} diplomas={diplomas} busy={false} onClose={() => setEditingQuestion(null)} onSaved={editSaved} />
      )}
    </>
  )
}
