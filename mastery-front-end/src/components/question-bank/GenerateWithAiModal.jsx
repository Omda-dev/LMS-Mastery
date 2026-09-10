import { AlertTriangle, CheckCircle2, Loader2, Sparkles, X } from 'lucide-react'
import { useEffect, useMemo, useRef, useState } from 'react'
import { generateQuestionsWithAi } from '../../api/questionBank'
import { Modal } from '../ui'
import {
  ENABLED_GENERATION_TYPES,
  GENERATION_DIFFICULTIES,
  countValue,
  createEmptyGenerationForm,
  sumCounts,
  validateGenerationForm,
} from './aiGeneration'
import { QuestionTable } from './QuestionTable'

const inputClass = 'h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-slate-400'

const toneClass = (matches) => (matches
  ? 'border-emerald-200 bg-emerald-50 text-emerald-700'
  : 'border-amber-200 bg-amber-50 text-amber-700')

// AI module rows (/api/academic/modules) and their sessions use a couple of
// interchangeable key names; normalise both here.
const moduleTopicId = (module) => String(module?.topic_id ?? module?.id ?? '')
const sessionKey = (session) => String(session?.session_id ?? session?.id ?? '')
const sessionLabel = (session) => session?.title || session?.name || sessionKey(session)

const humanizeReason = (reason) => String(reason || 'unknown').replace(/_/g, ' ')
const skipSummary = (skipReasons = {}) => Object.entries(skipReasons)
  .map(([reason, count]) => `${humanizeReason(reason)}: ${count}`)
  .join(', ')

function CountGrid({ title, entries, counts, total, onChange, disabled }) {
  const current = sumCounts(counts)

  return (
    <div className="space-y-2">
      <div className="flex items-center justify-between">
        <p className="text-xs font-bold text-slate-700">{title}</p>
        <span className={`rounded-lg border px-2 py-0.5 text-[11px] font-bold ${toneClass(current === total)}`}>
          {current} / {total}
        </span>
      </div>
      <div className="grid gap-2 sm:grid-cols-3">
        {entries.map((entry) => (
          <label key={entry.key} className="block text-[11px] font-semibold text-slate-500">
            {entry.label}
            <input
              type="number"
              min="0"
              step="1"
              disabled={disabled}
              value={counts[entry.key]}
              onChange={(event) => onChange(entry.key, event.target.value)}
              className={`mt-1 ${inputClass}`}
            />
          </label>
        ))}
      </div>
    </div>
  )
}

export function GenerateWithAiModal({ modules = [], onClose, onNavigate, onGenerated }) {
  const [form, setForm] = useState(createEmptyGenerationForm)
  const [status, setStatus] = useState('configuring')
  const [error, setError] = useState('')
  const [result, setResult] = useState(null)
  // A second POST would generate a second batch of questions, so the guard is a
  // ref rather than state: it blocks re-entry before React re-renders.
  const inFlight = useRef(false)
  const abortRef = useRef(null)

  // Abort an in-flight generation if the modal unmounts (navigation / close).
  useEffect(() => () => abortRef.current?.abort(), [])

  const total = countValue(form.total_questions)

  const selectedModule = useMemo(
    () => modules.find((module) => moduleTopicId(module) === String(form.topic_id)) || null,
    [modules, form.topic_id],
  )
  const moduleSessions = useMemo(() => selectedModule?.sessions || [], [selectedModule])

  const selectableSessions = useMemo(
    () => moduleSessions.filter((session) => !form.session_ids.some((id) => String(id) === sessionKey(session))),
    [moduleSessions, form.session_ids],
  )
  const selectedSessions = useMemo(
    () => form.session_ids
      .map((id) => moduleSessions.find((session) => sessionKey(session) === String(id)))
      .filter(Boolean),
    [moduleSessions, form.session_ids],
  )

  const setCount = (group) => (key, value) => {
    setForm((current) => ({ ...current, [group]: { ...current[group], [key]: value } }))
    setError('')
  }

  const changeTopic = (event) => {
    const topicId = event.target.value
    const nextModule = modules.find((module) => moduleTopicId(module) === String(topicId))
    const allowed = new Set((nextModule?.sessions || []).map(sessionKey))
    setForm((current) => ({
      ...current,
      topic_id: topicId,
      // keep only sessions that still belong to the newly selected module
      session_ids: current.session_ids.filter((id) => allowed.has(String(id))),
    }))
    setError('')
  }

  const addSession = (event) => {
    const id = event.target.value
    if (!id) return
    setForm((current) => (
      current.session_ids.some((item) => String(item) === String(id))
        ? current
        : { ...current, session_ids: [...current.session_ids, id] }
    ))
    setError('')
  }

  const removeSession = (id) => {
    setForm((current) => ({
      ...current,
      session_ids: current.session_ids.filter((item) => String(item) !== String(id)),
    }))
  }

  const submit = async (event) => {
    event.preventDefault()
    if (inFlight.current) return

    const problem = validateGenerationForm(form)
    if (problem) {
      setError(problem)
      return
    }

    inFlight.current = true
    abortRef.current = new AbortController()
    setStatus('submitting')
    setError('')
    try {
      const generated = await generateQuestionsWithAi(form, { signal: abortRef.current.signal })
      setResult(generated)
      setStatus('success')
      onGenerated?.(generated)
    } catch (failure) {
      // A user-triggered abort (unmount) must not write state on a dead component.
      if (abortRef.current?.signal.aborted) return
      // http.js already reduces server payloads to a safe, truncated message,
      // so no traceback or SQL text can reach the screen.
      setError(failure.message || 'Unable to generate questions for the selected content.')
      setStatus('error')
    } finally {
      inFlight.current = false
    }
  }

  const generateMore = () => {
    setResult(null)
    setError('')
    setStatus('configuring')
  }

  const busy = status === 'submitting'

  if (status === 'success' && result) {
    return (
      <Modal title={result.benignNoop ? 'Nothing new to add' : 'AI generation complete'} onClose={onClose} maxWidth="max-w-5xl">
        <div className="space-y-4">
          {result.benignNoop ? (
            <div className="flex items-start gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700">
              <AlertTriangle size={18} className="mt-0.5 shrink-0 text-slate-400" />
              <p>No new questions were added because these AI questions were already imported and are in review.</p>
            </div>
          ) : (
            <div className="flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4">
              <CheckCircle2 size={18} className="mt-0.5 shrink-0 text-emerald-600" />
              <div className="space-y-1 text-sm text-emerald-800">
                <p className="font-bold">{result.totalImported} of {result.totalGenerated} questions sent to review.</p>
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
            <div className="rounded-2xl border border-slate-200">
              <QuestionTable questions={result.questions} topicNames={{}} busy onEdit={() => {}} onSubmitForReview={() => {}} />
            </div>
          )}

          <div className="flex flex-wrap justify-end gap-2">
            <button type="button" onClick={generateMore} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700">Generate more</button>
            {onNavigate && (
              <button type="button" onClick={() => { onClose(); onNavigate('question-review') }} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white">Go to question review</button>
            )}
            <button type="button" onClick={onClose} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700">Close</button>
          </div>
        </div>
      </Modal>
    )
  }

  return (
    <Modal title="Generate with AI" onClose={busy ? () => {} : onClose} maxWidth="max-w-3xl">
      <form onSubmit={submit} className="space-y-4">
        <p className="text-[11px] font-semibold text-slate-400">
          Generated questions enter the existing review workflow as In Review. They are not available for graded work until a reviewer approves them.
        </p>

        <label className="block text-xs font-bold text-slate-700">
          Topic
          <select
            required
            disabled={busy}
            value={form.topic_id}
            onChange={changeTopic}
            className={`mt-1.5 ${inputClass}`}
          >
            <option value="" disabled>Select a topic</option>
            {modules.map((module) => (
              <option key={moduleTopicId(module)} value={moduleTopicId(module)}>{module.name || module.title}</option>
            ))}
          </select>
          {modules.length === 0 && (
            <span className="mt-1 block text-[11px] font-semibold text-slate-400">
              No AI-ready modules were found for your academic scope. Upload and index course material first.
            </span>
          )}
        </label>

        <div className="space-y-2">
          <div className="flex items-center justify-between gap-2">
            <p className="text-xs font-bold text-slate-700">Sessions</p>
            <span className="text-[10px] font-semibold text-slate-400">No sessions selected = all sessions</span>
          </div>
          {!form.topic_id ? (
            <p className="text-[11px] font-semibold text-slate-400">Select a topic to choose sessions.</p>
          ) : moduleSessions.length === 0 ? (
            <p className="text-[11px] font-semibold text-slate-400">This topic has no separate sessions — all of its content will be used.</p>
          ) : (
            <>
              <select disabled={busy} value="" onChange={addSession} className={inputClass}>
                <option value="" disabled>Add a session (optional)</option>
                {selectableSessions.map((session) => (
                  <option key={sessionKey(session)} value={sessionKey(session)}>{sessionLabel(session)}</option>
                ))}
              </select>
              <div className="flex flex-wrap gap-1.5">
                {selectedSessions.map((session) => (
                  <span key={sessionKey(session)} className="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-50 px-2 py-1 text-[11px] font-bold text-slate-600">
                    {sessionLabel(session)}
                    <button type="button" disabled={busy} onClick={() => removeSession(sessionKey(session))} aria-label={`Remove ${sessionLabel(session)}`} className="text-slate-400 hover:text-slate-700">
                      <X size={12} />
                    </button>
                  </span>
                ))}
              </div>
            </>
          )}
        </div>

        <label className="block text-xs font-bold text-slate-700 sm:max-w-[12rem]">
          Total questions
          <input
            type="number"
            min="1"
            step="1"
            disabled={busy}
            value={form.total_questions}
            onChange={(event) => { setForm((current) => ({ ...current, total_questions: event.target.value })); setError('') }}
            className={`mt-1.5 ${inputClass}`}
          />
        </label>

        <CountGrid title="Difficulty distribution" entries={GENERATION_DIFFICULTIES} counts={form.difficulty} total={total} onChange={setCount('difficulty')} disabled={busy} />
        <CountGrid title="Question type distribution" entries={ENABLED_GENERATION_TYPES} counts={form.types} total={total} onChange={setCount('types')} disabled={busy} />

        {error && (
          <div className="flex items-start gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs font-semibold leading-5 text-rose-700">
            <AlertTriangle size={15} className="mt-0.5 shrink-0" />
            <span>{error}</span>
          </div>
        )}

        <div className="flex justify-end gap-2 pt-1">
          <button type="button" disabled={busy} onClick={onClose} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 disabled:opacity-60">Cancel</button>
          <button type="submit" disabled={busy} className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60">
            {busy
              ? <><Loader2 size={14} className="animate-spin" /> Generating questions with AI…</>
              : <><Sparkles size={14} /> {status === 'error' ? 'Try again' : 'Generate questions'}</>}
          </button>
        </div>
      </form>
    </Modal>
  )
}
