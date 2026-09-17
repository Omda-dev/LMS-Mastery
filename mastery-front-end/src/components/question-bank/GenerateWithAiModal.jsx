import { AlertTriangle, Loader2, Sparkles, X } from 'lucide-react'
import { useEffect, useMemo, useRef, useState } from 'react'
import { listAcademicModules } from '../../api/assessmentCore'
import { fetchAiGenerationQuota, generateQuestionsWithAi, streamQuestionsWithAi } from '../../api/questionBank'
import { errorRingClass, fieldErrorsFromFailure, focusFirstError, isValidationFailure, nestedFieldError } from '../../domain/formErrors'
import { FieldError, Modal } from '../ui'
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
import { canRequestCount, isQuotaExhausted, normalizeQuota, overQuotaValidationMessage, quotaFilledSegments, quotaStatusMessage, quotaUsedLabel } from './aiGenerationQuota'
import { GeneratedQuestionsResults } from './GeneratedQuestionsResults'
import { isTopicSelectDisabled, topicSelectionState, TOPIC_SELECT_STATE } from './topicSelection'

// Compact, INSIDE-the-modal "AI Generation Limit" box (product spec: never
// shown as the primary quota display anywhere else). Five small segments
// rather than a continuous bar — matches the fixed limit=5 the product spec
// illustrates, and reads unambiguously at a glance.
function AiQuotaBox({ quota }) {
  const q = normalizeQuota(quota)
  const filled = quotaFilledSegments(q, q.limit)
  const exhausted = isQuotaExhausted(q)

  return (
    <div className={`space-y-2 rounded-xl border p-3 ${exhausted ? 'border-rose-200 bg-rose-50/60' : 'border-slate-200 bg-slate-50'}`}>
      <div className="flex items-center justify-between">
        <p className="text-[10px] font-bold uppercase tracking-wider text-slate-500">AI Generation Limit</p>
        <p className="text-xs font-bold text-ink-950">{quotaUsedLabel(q)}</p>
      </div>
      <div className="flex gap-1">
        {Array.from({ length: q.limit }, (_, index) => (
          <span
            key={index}
            className={`h-1.5 flex-1 rounded-full ${index < filled ? (exhausted ? 'bg-rose-500' : 'bg-mint-500') : 'bg-slate-200'}`}
          />
        ))}
      </div>
      <p className={`text-[11px] font-semibold ${exhausted ? 'text-rose-700' : 'text-slate-500'}`}>{quotaStatusMessage(q)}</p>
      <p className="text-[11px] font-semibold text-slate-400">
        Need more questions? <span className="text-slate-500">Upgrade your AI generation service.</span>
      </p>
    </div>
  )
}

const inputClass = 'h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-slate-400'

// AI module rows (/api/academic/modules) and their sessions use a couple of
// interchangeable key names; normalise both here.
const moduleTopicId = (module) => String(module?.topic_id ?? module?.id ?? '')
const sessionKey = (session) => String(session?.session_id ?? session?.id ?? '')
const sessionLabel = (session) => session?.title || session?.name || sessionKey(session)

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

// `canReachReview` mirrors AssessmentBuilder.jsx's exact existing pattern
// (isPageAllowed(activeRole, 'question-review')) — computed by the caller
// (QuestionBank.jsx) and passed down, never re-derived here, so the "Go to
// question review" action never appears for a role (Instructor) that cannot
// open that page — no dead link after a successful generation.
export function GenerateWithAiModal({ diplomas = [], topics = [], onClose, onNavigate, onGenerated, canReachReview = false, quota = null, onQuotaChange }) {
  const normalizedQuota = normalizeQuota(quota)
  const [form, setForm] = useState(createEmptyGenerationForm)
  const [status, setStatus] = useState('configuring')
  const [error, setError] = useState('')
  const [fieldErrors, setFieldErrors] = useState({})
  const [result, setResult] = useState(null)

  // Diploma → Topic cascading scope. One Diploma is selected globally for
  // the whole modal (product decision — never per topic-row); AI generation
  // only ever targets modules backed by indexed AI content, so this reads
  // /api/academic/modules (never /api/topics) once a diploma is chosen.
  const [diplomaId, setDiplomaId] = useState('')
  const [modules, setModules] = useState([])
  const [loadingModules, setLoadingModules] = useState(false)
  const [modulesError, setModulesError] = useState('')

  useEffect(() => {
    if (!diplomaId) {
      setModules([])
      setModulesError('')
      return undefined
    }
    let cancelled = false
    setLoadingModules(true)
    setModulesError('')
    listAcademicModules({ diploma_id: diplomaId })
      .then((items) => { if (!cancelled) setModules(Array.isArray(items) ? items : items?.items || []) })
      .catch((failure) => { if (!cancelled) setModulesError(failure.message || 'Unable to load AI-ready topics for this diploma.') })
      .finally(() => { if (!cancelled) setLoadingModules(false) })
    return () => { cancelled = true }
  }, [diplomaId])

  const topicState = topicSelectionState({ diplomaId, loading: loadingModules, optionCount: modules.length })
  // Integration-audit Step 7: live progress from Laravel's SSE proxy
  // (questions/generate-stream) — null until the first event arrives, and
  // only ever set while `status === 'submitting'`.
  const [streamEvent, setStreamEvent] = useState(null)
  // A second POST would generate a second batch of questions, so the guard is a
  // ref rather than state: it blocks re-entry before React re-renders.
  const inFlight = useRef(false)
  const abortRef = useRef(null)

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

  const changeDiploma = (event) => {
    const value = event.target.value
    setDiplomaId(value)
    // One diploma applies to the whole modal — switching it must never
    // silently carry topics from the previous diploma forward.
    setForm((current) => ({ ...current, topics: [] }))
    clearFieldError('academic_context.topics')
  }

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

    // Client-side mirror of the server's own quota gate (defense in depth —
    // the Generate button is already disabled for this case, but a stale
    // quota prop between renders must never let a request through anyway).
    if (!canRequestCount(normalizedQuota, total)) {
      setFieldErrors({ 'academic_context.topics': overQuotaValidationMessage(normalizedQuota) })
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
      // Sync from the server's own post-generation snapshot rather than
      // guessing locally — it reflects exactly what was actually generated
      // (which can be fewer than requested; see AiGenerationQuotaService).
      if (generated.quota) onQuotaChange?.(generated.quota)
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
        // A quota-exceeded rejection (429) carries the authoritative quota
        // snapshot right on the error — sync the box/outer-button from it
        // immediately instead of waiting on a separate refetch.
        if (failure.status === 429 && failure.errors?.quota) {
          onQuotaChange?.(failure.errors.quota)
        } else {
          fetchAiGenerationQuota().then((q) => onQuotaChange?.(q)).catch(() => {})
        }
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
  // never reset) makes iterating on the same academic scope faster. Per-item
  // accept/edit state lives entirely inside GeneratedQuestionsResults below —
  // it unmounts when `status` leaves 'success', so there is nothing of its
  // own left to reset here.
  const generateMore = () => {
    setResult(null)
    setError('')
    setFieldErrors({})
    setStreamEvent(null)
    setStatus('configuring')
  }

  const busy = status === 'submitting'

  if (status === 'success' && result) {
    return (
      <GeneratedQuestionsResults
        result={result}
        onResultChange={setResult}
        topics={topics}
        diplomas={diplomas}
        onGenerateMore={generateMore}
        onGoToReview={canReachReview && onNavigate ? () => { onClose(); onNavigate('question-review') } : undefined}
        onClose={onClose}
      />
    )
  }

  const topicsError = fieldErrors['academic_context.topics']
  // Exhausted always blocks; a configured total only blocks once it's
  // actually been set above what remains (total === 0 falls through to the
  // existing "select a topic" validation instead of this quota copy).
  const quotaBlocksSubmit = isQuotaExhausted(normalizedQuota) || (total > 0 && !canRequestCount(normalizedQuota, total))

  return (
    <Modal title="Generate with AI" onClose={busy ? () => {} : onClose} maxWidth="max-w-[960px]">
      <form onSubmit={submit} className="space-y-5" noValidate>
        <p className="text-[11px] font-semibold text-slate-400">
          Generated questions start as drafts on the next screen — edit and approve the ones you want, then a Content Reviewer or Academic Administrator still has to approve them before they're available for graded work.
        </p>
        <AiQuotaBox quota={normalizedQuota} />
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
            Diploma
            <select disabled={busy} value={diplomaId} onChange={changeDiploma} className={`mt-1.5 ${inputClass}`}>
              <option value="">Select diploma</option>
              {diplomas.map((diploma) => <option key={diploma.id} value={diploma.id}>{diploma.name || diploma.title}</option>)}
            </select>
          </label>
          <label className="block text-xs font-bold text-slate-700">
            Topics
            <select
              disabled={busy || isTopicSelectDisabled(topicState)} value="" onChange={addTopic}
              className={`mt-1.5 ${inputClass}${errorRingClass(Boolean(topicsError))}`}
            >
              <option value="" disabled>
                {topicState === TOPIC_SELECT_STATE.NO_DIPLOMA
                  ? 'Select diploma first'
                  : topicState === TOPIC_SELECT_STATE.LOADING
                    ? 'Loading topics...'
                    : topicState === TOPIC_SELECT_STATE.EMPTY
                      ? 'No AI-ready topics available for this diploma — upload and index course material first.'
                      : availableModulesToAdd.length === 0 && form.topics.length > 0
                        ? '-- All available topics added --'
                        : 'Select a topic to add'}
              </option>
              {availableModulesToAdd.map((module) => (
                <option key={moduleTopicId(module)} value={moduleTopicId(module)}>{module.name || module.title}</option>
              ))}
            </select>
            <FieldError id="field-academic-modules-error" message={modulesError} />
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
          {total > 0 && !canRequestCount(normalizedQuota, total) && (
            <p className="text-[11px] font-semibold text-rose-600">{overQuotaValidationMessage(normalizedQuota)}</p>
          )}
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
          <button type="submit" disabled={busy || quotaBlocksSubmit} className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60">
            {busy
              ? <><Loader2 size={14} className="animate-spin" /> Generating…</>
              : <><Sparkles size={14} /> {status === 'error' ? 'Try again' : 'Generate Questions'}</>}
          </button>
        </div>
      </form>
    </Modal>
  )
}
