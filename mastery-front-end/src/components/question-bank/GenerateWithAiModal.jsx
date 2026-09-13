import { AlertTriangle, CheckCircle2, Loader2, Pencil, Sparkles, X } from 'lucide-react'
import { useEffect, useMemo, useRef, useState } from 'react'
import { acceptGeneratedQuestion } from '../../api/assessmentCore'
import { generateQuestionsWithAi, streamQuestionsWithAi } from '../../api/questionBank'
import { errorRingClass, fieldErrorsFromFailure, focusFirstError, isValidationFailure, nestedFieldError } from '../../domain/formErrors'
import { mergeUpdatedQuestion, resolveAcceptanceState } from '../../domain/generationAcceptance'
import { FieldError, Modal, Pill } from '../ui'
import {
  createEmptyGenerationForm,
  createEmptyTopicEntry,
  derivedTotalQuestions,
  ENABLED_GENERATION_TYPES,
  GENERATION_DIFFICULTIES,
  sumCounts,
  topicSubtotal,
  validateGenerationForm,
} from './aiGeneration'
import { QuestionEditor } from './QuestionEditor'
import { TYPE_LABELS } from './questionForm'

const inputClass = 'h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-slate-400'
const capitalize = (value) => (value ? String(value)[0].toUpperCase() + String(value).slice(1) : value)

// AI module rows (/api/academic/modules) and their sessions use a couple of
// interchangeable key names; normalise both here.
const moduleTopicId = (module) => String(module?.topic_id ?? module?.id ?? '')
const sessionKey = (session) => String(session?.session_id ?? session?.id ?? '')
const sessionLabel = (session) => session?.title || session?.name || sessionKey(session)

const humanizeReason = (reason) => String(reason || 'unknown').replace(/_/g, ' ')
const skipSummary = (skipReasons = {}) => Object.entries(skipReasons)
  .map(([reason, count]) => `${humanizeReason(reason)}: ${count}`)
  .join(', ')

// One selected-topic card: its own module name, session scope, and
// easy/medium/hard counts (Part G). `index` is this topic's position in
// form.topics — the exact index Laravel's nested validation keys use
// (academic_context.topics.{index}.*), so inline errors land on the right card.
function TopicCard({ topic, index, module, fieldErrors, disabled, onRemove, onAddSession, onRemoveSession, onDifficultyChange }) {
  const moduleSessions = module?.sessions || []
  const selectedSessions = topic.session_ids
    .map((id) => moduleSessions.find((session) => sessionKey(session) === String(id)))
    .filter(Boolean)
  const selectableSessions = moduleSessions.filter(
    (session) => !topic.session_ids.some((id) => String(id) === sessionKey(session)),
  )

  const topicIdError = fieldErrors[`academic_context.topics.${index}.topic_id`]
  const sessionError = nestedFieldError(fieldErrors, 'academic_context.topics', index, 'session_ids')
  const difficultyError = fieldErrors[`academic_context.topics.${index}.difficulty`]
  const hasError = Boolean(topicIdError || difficultyError)

  return (
    <div
      id={`field-academic_context.topics.${index}.topic_id`}
      tabIndex={-1}
      className={`space-y-3 rounded-2xl border p-4 ${hasError ? 'border-rose-300 bg-rose-50/30' : 'border-slate-200 bg-slate-50/50'}`}
    >
      <div className="flex items-start justify-between gap-2">
        <p className="text-sm font-bold text-ink-950">{module?.name || module?.title || `Topic #${topic.topic_id}`}</p>
        <button
          type="button" disabled={disabled} onClick={() => onRemove(topic.key)} title="Remove topic"
          className="grid h-7 w-7 shrink-0 place-items-center rounded-lg text-slate-400 transition hover:bg-rose-50 hover:text-rose-600 disabled:cursor-not-allowed disabled:opacity-40"
        >
          <X size={14} />
        </button>
      </div>
      <FieldError id={`field-academic_context.topics.${index}.topic_id-error`} message={topicIdError} />

      <div className="space-y-1.5">
        <div className="flex items-center justify-between gap-2">
          <span className="text-[10px] font-bold uppercase tracking-wider text-slate-500">Sessions</span>
          <span className="text-[10px] font-semibold text-slate-400">Empty selection = all sessions for this topic</span>
        </div>
        {moduleSessions.length === 0 ? (
          <p className="text-[11px] font-semibold text-slate-400">This topic has no separate sessions — all of its content will be used.</p>
        ) : (
          <>
            <select
              disabled={disabled} value=""
              onChange={(event) => { onAddSession(topic.key, event.target.value); event.target.value = '' }}
              className={`h-9 w-full rounded-lg border bg-white px-2 text-xs outline-none focus:border-mint-400 ${sessionError ? 'border-rose-400' : 'border-slate-200'}`}
            >
              <option value="" disabled>{selectedSessions.length === 0 ? 'All Sessions (default) — add one to narrow' : 'Add another session'}</option>
              {selectableSessions.map((session) => (
                <option key={sessionKey(session)} value={sessionKey(session)}>{sessionLabel(session)}</option>
              ))}
            </select>
            {selectedSessions.length > 0 ? (
              <div className="flex flex-wrap gap-1.5">
                {selectedSessions.map((session) => (
                  <span key={sessionKey(session)} className="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-2 py-1 text-[11px] font-bold text-slate-600">
                    {sessionLabel(session)}
                    <button type="button" disabled={disabled} onClick={() => onRemoveSession(topic.key, sessionKey(session))} aria-label={`Remove ${sessionLabel(session)}`} className="text-slate-400 hover:text-slate-700">
                      <X size={11} />
                    </button>
                  </span>
                ))}
              </div>
            ) : (
              <p className="text-[10px] font-semibold text-slate-400">Sessions: All Sessions</p>
            )}
          </>
        )}
        <FieldError id={`field-academic_context.topics.${index}.session_ids-error`} message={sessionError} />
      </div>

      <div>
        <div id={`field-academic_context.topics.${index}.difficulty`} tabIndex={-1} className="grid grid-cols-3 gap-2">
          {GENERATION_DIFFICULTIES.map((entry) => (
            <label key={entry.key} className="block text-[10px] font-bold text-slate-500">
              {entry.label}
              <input
                type="number" min="0" step="1" disabled={disabled}
                value={topic.difficulty[entry.key]}
                onChange={(event) => onDifficultyChange(topic.key, entry.key, event.target.value)}
                className={`mt-1 h-9 w-full rounded-lg border bg-white px-2 text-xs outline-none focus:border-mint-400 ${difficultyError ? 'border-rose-400' : 'border-slate-200'}`}
              />
            </label>
          ))}
        </div>
        <FieldError id={`field-academic_context.topics.${index}.difficulty-error`} message={difficultyError} />
      </div>

      <p className="text-xs font-bold text-slate-700">Topic total: {topicSubtotal(topic)}</p>
    </div>
  )
}

function CountGrid({ title, entries, counts, total, onChange, disabled, error }) {
  const current = sumCounts(counts)
  const matches = current === total
  const toneClass = matches ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-amber-200 bg-amber-50 text-amber-700'

  return (
    <div id="field-types" tabIndex={-1} className="space-y-2">
      <div className="flex items-center justify-between">
        <p className="text-xs font-bold text-slate-700">{title}</p>
        <span className={`rounded-lg border px-2 py-0.5 text-[11px] font-bold ${toneClass}`}>Type total: {current} / {total}</span>
      </div>
      <div className="grid gap-2 sm:grid-cols-3">
        {entries.map((entry) => (
          <label key={entry.key} className="block text-[11px] font-semibold text-slate-500">
            {entry.label}
            <input
              type="number" min="0" step="1" disabled={disabled}
              value={counts[entry.key]}
              onChange={(event) => onChange(entry.key, event.target.value)}
              className={`mt-1 ${inputClass}${errorRingClass(Boolean(error))}`}
            />
          </label>
        ))}
      </div>
      <FieldError id="field-types-error" message={error} />
    </div>
  )
}

// Generation acceptance (product intent): each card's own "Approve" is the
// generating user accepting THIS AI-generated question into the existing
// review workflow (draft -> in_review) — it is NOT governance approval
// (that stays Content Reviewer/Academic Administrator, later, in Question
// Review). The title/tooltip below exist specifically so the two are never
// confused.
function ResultCard({ question, acceptance, onEdit, onApprove }) {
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

// Compact post-generation summary (Part M/N) — replaces the old full
// QuestionTable reuse. Never shows Marks/Source/Language/Answer/Explanation/
// generation brief; only what an "accept this one" decision needs.
function ResultsView({ result, acceptanceById, onEdit, onApprove, onGenerateMore, onNavigate, onClose }) {
  return (
    <Modal title={result.benignNoop ? 'Nothing new to add' : 'AI generation complete'} onClose={onClose} maxWidth="max-w-[960px]">
      <div className="space-y-4">
        {result.benignNoop ? (
          <div className="flex items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700">
            <AlertTriangle size={18} className="mt-0.5 shrink-0 text-slate-400" />
            <p>No new questions were added because these AI questions are already in your Question Bank.</p>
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
                <ResultCard
                  key={question.id} question={question} acceptance={acceptanceById[question.id]}
                  onEdit={onEdit} onApprove={onApprove}
                />
              ))}
            </div>
          </div>
        )}

        <div className="sticky bottom-0 -mx-5 -mb-5 flex flex-wrap justify-end gap-2 border-t border-slate-100 bg-white px-5 py-4">
          <button type="button" onClick={onGenerateMore} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700">Generate more</button>
          {onNavigate && (
            <button type="button" onClick={() => { onClose(); onNavigate('question-review') }} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white">Go to question review</button>
          )}
          <button type="button" onClick={onClose} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700">Close</button>
        </div>
      </div>
    </Modal>
  )
}

// `canReachReview` mirrors AssessmentBuilder.jsx's exact existing pattern
// (isPageAllowed(activeRole, 'question-review')) — computed by the caller
// (QuestionBank.jsx) and passed down, never re-derived here, so the "Go to
// question review" action never appears for a role (Instructor) that cannot
// open that page — no dead link after a successful generation.
export function GenerateWithAiModal({ modules = [], topics = [], onClose, onNavigate, onGenerated, canReachReview = false }) {
  const [form, setForm] = useState(createEmptyGenerationForm)
  const [status, setStatus] = useState('configuring')
  const [error, setError] = useState('')
  const [fieldErrors, setFieldErrors] = useState({})
  const [result, setResult] = useState(null)
  // Integration-audit Step 7: live progress from Laravel's SSE proxy
  // (questions/generate-stream) — null until the first event arrives, and
  // only ever set while `status === 'submitting'`.
  const [streamEvent, setStreamEvent] = useState(null)
  // Generation acceptance: per-question request state for the results
  // screen's Approve button ({[questionId]: {status: 'accepting'|'error', error?}}) —
  // a plain object keyed by id, not a Set/Map, so it's trivial to spread and
  // update one entry without disturbing the others (the exact "editing/
  // approving Q2 must not affect the other nine" requirement).
  const [acceptanceById, setAcceptanceById] = useState({})
  // The generated question currently open in QuestionEditor, or null. Kept
  // as the canonical (already-persisted) question object itself — editing a
  // generated draft reuses the exact same endpoint/component as editing any
  // other question, since it already is a real Question row by this point.
  const [editingQuestion, setEditingQuestion] = useState(null)
  // A second POST would generate a second batch of questions, so the guard is a
  // ref rather than state: it blocks re-entry before React re-renders.
  const inFlight = useRef(false)
  const abortRef = useRef(null)
  // Prevents a true double-click from firing two accept-generated requests
  // before React re-renders the disabled button (mirrors `inFlight` above).
  const acceptingRef = useRef(new Set())

  // Abort an in-flight generation if the modal unmounts (navigation / close).
  useEffect(() => () => abortRef.current?.abort(), [])

  const selectedTopicIds = useMemo(() => new Set(form.topics.map((topic) => topic.topic_id)), [form.topics])
  const availableModulesToAdd = useMemo(
    () => modules.filter((module) => !selectedTopicIds.has(moduleTopicId(module))),
    [modules, selectedTopicIds],
  )
  const modulesByTopicId = useMemo(() => new Map(modules.map((module) => [moduleTopicId(module), module])), [modules])

  const total = derivedTotalQuestions(form.topics)
  const typeTotal = sumCounts(form.types)

  const clearFieldError = (...keys) => setFieldErrors((current) => {
    if (!keys.some((key) => current[key])) return current
    const next = { ...current }
    keys.forEach((key) => delete next[key])
    return next
  })

  const addTopic = (event) => {
    const topicId = event.target.value
    if (!topicId) return
    setForm((current) => ({ ...current, topics: [...current.topics, createEmptyTopicEntry(topicId)] }))
    event.target.value = ''
    clearFieldError('academic_context.topics')
  }

  const removeTopic = (key) => {
    setForm((current) => ({ ...current, topics: current.topics.filter((topic) => topic.key !== key) }))
    // Indexes shift on removal, so stale per-index errors could now point at
    // the wrong card — clear every topic-scoped error rather than risk that.
    setFieldErrors((current) => Object.fromEntries(
      Object.entries(current).filter(([key]) => !key.startsWith('academic_context.topics')),
    ))
  }

  const addSessionToTopic = (key, sessionId) => {
    if (!sessionId) return
    setForm((current) => ({
      ...current,
      topics: current.topics.map((topic) => {
        if (topic.key !== key) return topic
        if (topic.session_ids.some((id) => String(id) === String(sessionId))) return topic
        return { ...topic, session_ids: [...topic.session_ids, sessionId] }
      }),
    }))
  }

  const removeSessionFromTopic = (key, sessionId) => {
    setForm((current) => ({
      ...current,
      topics: current.topics.map((topic) => (
        topic.key === key ? { ...topic, session_ids: topic.session_ids.filter((id) => String(id) !== String(sessionId)) } : topic
      )),
    }))
  }

  const changeTopicDifficulty = (key, difficultyKey, value) => {
    setForm((current) => ({
      ...current,
      topics: current.topics.map((topic) => (
        topic.key === key ? { ...topic, difficulty: { ...topic.difficulty, [difficultyKey]: value } } : topic
      )),
    }))
    const index = form.topics.findIndex((topic) => topic.key === key)
    if (index !== -1) clearFieldError(`academic_context.topics.${index}.difficulty`)
  }

  const setTypeCount = (typeKey, value) => {
    setForm((current) => ({ ...current, types: { ...current.types, [typeKey]: value } }))
    clearFieldError('types')
  }

  const submit = async (event) => {
    event.preventDefault()
    if (inFlight.current) return

    const clientErrors = validateGenerationForm(form)
    if (Object.keys(clientErrors).length > 0) {
      setFieldErrors(clientErrors)
      focusFirstError(clientErrors)
      return
    }

    inFlight.current = true
    abortRef.current = new AbortController()
    setStatus('submitting')
    setError('')
    setFieldErrors({})
    setStreamEvent(null)
    // Integration-audit Step 7: prefer the live-progress streaming endpoint;
    // fall back to the synchronous one only when the browser genuinely lacks
    // the Streams API (never as a retry after a stream has already started —
    // that would risk a second generation batch, exactly what `inFlight`
    // above already guards against for the synchronous path alone).
    const canStream = typeof window !== 'undefined'
      && typeof window.fetch === 'function'
      && typeof window.ReadableStream === 'function'
    try {
      const generated = canStream
        ? await streamQuestionsWithAi(form, { signal: abortRef.current.signal, onEvent: setStreamEvent })
        : await generateQuestionsWithAi(form, { signal: abortRef.current.signal })
      setResult(generated)
      setStatus('success')
      onGenerated?.(generated)
    } catch (failure) {
      // A user-triggered abort (unmount) must not write state on a dead component.
      if (abortRef.current?.signal.aborted) return
      if (isValidationFailure(failure)) {
        const mapped = fieldErrorsFromFailure(failure)
        setFieldErrors(mapped)
        focusFirstError(mapped)
        setStatus('configuring')
      } else {
        // http.js / streamQuestionsWithAi() already reduce server payloads to
        // a safe, truncated message, so no traceback or SQL text can reach
        // the screen either way.
        setError(failure.message || 'Unable to generate questions for the selected content.')
        setStatus('error')
      }
    } finally {
      inFlight.current = false
    }
  }

  // Part O: preserving the topic/type configuration on "Generate more" (the
  // existing single-topic modal already did this — form state is simply
  // never reset) makes iterating on the same academic scope faster.
  const generateMore = () => {
    setResult(null)
    setError('')
    setFieldErrors({})
    setStreamEvent(null)
    setAcceptanceById({})
    setEditingQuestion(null)
    setStatus('configuring')
  }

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
      setResult((current) => current && { ...current, questions: mergeUpdatedQuestion(current.questions, updated) })
      setAcceptanceById((current) => ({ ...current, [question.id]: { status: 'idle' } }))
    } catch (failure) {
      // A 409 means "no longer awaiting acceptance" — most commonly this
      // exact question already succeeded (a retried request after a dropped
      // response, or a genuine double click that got through). Treat that
      // as already-accepted rather than an error: it is the truth.
      if (failure.status === 409) {
        setResult((current) => current && {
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
    setResult((current) => current && { ...current, questions: mergeUpdatedQuestion(current.questions, saved) })
  }

  const busy = status === 'submitting'

  if (status === 'success' && result) {
    return (
      <>
        <ResultsView
          result={result}
          acceptanceById={acceptanceById}
          onEdit={editGenerated}
          onApprove={approveGenerated}
          onGenerateMore={generateMore}
          onNavigate={canReachReview ? onNavigate : undefined}
          onClose={onClose}
        />
        {/* Stacked on top of the results modal — the same established pattern
            QuestionReview.jsx already uses (ReviewDetails + QuestionEditor
            simultaneously) — so approving/reviewing the rest of the batch
            is never lost while one question is being edited. */}
        {editingQuestion && (
          <QuestionEditor question={editingQuestion} topics={topics} busy={false} onClose={() => setEditingQuestion(null)} onSaved={editSaved} />
        )}
      </>
    )
  }

  const topicsError = fieldErrors['academic_context.topics']

  return (
    <Modal title="Generate with AI" onClose={busy ? () => {} : onClose} maxWidth="max-w-[960px]">
      <form onSubmit={submit} className="space-y-5" noValidate>
        <p className="text-[11px] font-semibold text-slate-400">
          Generated questions start as drafts on the next screen — edit and approve the ones you want, then a Content Reviewer or Academic Administrator still has to approve them before they're available for graded work.
        </p>
        {error && <p className="rounded-xl bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">{error}</p>}
        {busy && streamEvent && streamEvent.status !== 'completed' && streamEvent.status !== 'error' && (
          <div className="rounded-xl border border-slate-200 bg-slate-50 p-3">
            <div className="flex items-center justify-between text-[11px] font-bold text-slate-600">
              <span className="flex items-center gap-2"><Loader2 size={13} className="animate-spin" />{streamEvent.message || 'Generating…'}</span>
              <span>{Number.isFinite(streamEvent.progress) ? `${streamEvent.progress}%` : ''}</span>
            </div>
            <div className="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-slate-200">
              <div className="h-full rounded-full bg-mint-500 transition-all" style={{ width: `${Math.min(100, Math.max(0, Number(streamEvent.progress) || 0))}%` }} />
            </div>
          </div>
        )}

        <section className="space-y-3">
          <p className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Academic Scope</p>
          <label className="block text-xs font-bold text-slate-700">
            Add a topic
            <select disabled={busy} value="" onChange={addTopic} className={`mt-1.5 ${inputClass}${errorRingClass(Boolean(topicsError))}`}>
              <option value="" disabled>
                {availableModulesToAdd.length === 0 && form.topics.length > 0 ? '-- All available topics added --' : 'Select a topic to add'}
              </option>
              {availableModulesToAdd.map((module) => (
                <option key={moduleTopicId(module)} value={moduleTopicId(module)}>{module.name || module.title}</option>
              ))}
            </select>
            {modules.length === 0 && (
              <span className="mt-1 block text-[11px] font-semibold text-slate-400">
                No AI-ready modules were found for your academic scope. Upload and index course material first.
              </span>
            )}
          </label>
          <FieldError id="field-academic_context.topics-error" message={topicsError} />

          {form.topics.length > 0 && (
            <div id="field-academic_context.topics" tabIndex={-1} className="grid gap-3 sm:grid-cols-2">
              {form.topics.map((topic, index) => (
                <TopicCard
                  key={topic.key}
                  topic={topic}
                  index={index}
                  module={modulesByTopicId.get(String(topic.topic_id))}
                  fieldErrors={fieldErrors}
                  disabled={busy}
                  onRemove={removeTopic}
                  onAddSession={addSessionToTopic}
                  onRemoveSession={removeSessionFromTopic}
                  onDifficultyChange={changeTopicDifficulty}
                />
              ))}
            </div>
          )}

          <div className="flex items-center justify-between rounded-xl border border-slate-200 bg-white px-4 py-2.5">
            <span className="text-xs font-bold text-slate-700">Overall total</span>
            <span className="text-sm font-bold text-ink-950">Total Questions = {total}</span>
          </div>
        </section>

        <section className="space-y-3 border-t border-slate-100 pt-4">
          <p className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Question Type Distribution</p>
          <CountGrid
            title="Question type" entries={ENABLED_GENERATION_TYPES} counts={form.types} total={total}
            onChange={setTypeCount} disabled={busy} error={fieldErrors.types}
          />
          {typeTotal !== total && !fieldErrors.types && (
            <p className="text-[11px] font-semibold text-amber-600">Type total must equal the overall total ({total}) before generating.</p>
          )}
        </section>

        <div className="flex justify-end gap-2 border-t border-slate-100 pt-4">
          <button type="button" disabled={busy} onClick={onClose} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 disabled:opacity-60">Cancel</button>
          <button type="submit" disabled={busy} className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60">
            {busy
              ? <><Loader2 size={14} className="animate-spin" /> Generating…</>
              : <><Sparkles size={14} /> {status === 'error' ? 'Try again' : 'Generate Questions'}</>}
          </button>
        </div>
      </form>
    </Modal>
  )
}
