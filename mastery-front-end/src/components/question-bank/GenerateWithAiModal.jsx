import { AlertTriangle, CheckCircle2, Loader2, Sparkles, X } from 'lucide-react'
import { useMemo, useRef, useState } from 'react'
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

export function GenerateWithAiModal({ topics = [], sessions = [], onClose, onNavigate, onGenerated }) {
  const [form, setForm] = useState(createEmptyGenerationForm)
  const [status, setStatus] = useState('configuring')
  const [error, setError] = useState('')
  const [result, setResult] = useState(null)
  // A second POST would generate a second batch of questions, so the guard is a
  // ref rather than state: it blocks re-entry before React re-renders.
  const inFlight = useRef(false)

  const total = countValue(form.total_questions)

  const selectableSessions = useMemo(
    () => sessions.filter((session) => !form.session_ids.some((id) => String(id) === String(session.id))),
    [sessions, form.session_ids],
  )
  const selectedSessions = useMemo(
    () => form.session_ids
      .map((id) => sessions.find((session) => String(session.id) === String(id)))
      .filter(Boolean),
    [sessions, form.session_ids],
  )

  const setCount = (group) => (key, value) => {
    setForm((current) => ({ ...current, [group]: { ...current[group], [key]: value } }))
    setError('')
  }

  const addSession = (event) => {
    const id = event.target.value
    event.target.value = ''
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

    const problem = validateGenerationForm(form, { sessionsAvailable: sessions.length > 0 })
    if (problem) {
      setError(problem)
      return
    }

    inFlight.current = true
    setStatus('submitting')
    setError('')
    try {
      const generated = await generateQuestionsWithAi(form)
      setResult(generated)
      setStatus('success')
      onGenerated?.(generated)
    } catch (failure) {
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
      <Modal title="AI generation complete" onClose={onClose} maxWidth="max-w-5xl">
        <div className="space-y-4">
          <div className="flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4">
            <CheckCircle2 size={18} className="mt-0.5 shrink-0 text-emerald-600" />
            <div className="space-y-1 text-sm text-emerald-800">
              <p className="font-bold">{result.totalGenerated} questions generated successfully.</p>
              <p className="text-xs font-semibold">{result.totalImported} questions sent to review.</p>
              {result.partial && (
                <p className="text-xs font-semibold text-amber-700">
                  {result.totalGenerated - result.totalImported} could not be imported and are not in review.
                </p>
              )}
            </div>
          </div>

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
            onChange={(event) => { setForm((current) => ({ ...current, topic_id: event.target.value })); setError('') }}
            className={`mt-1.5 ${inputClass}`}
          >
            <option value="" disabled>Select a topic</option>
            {topics.map((topic) => (
              <option key={topic.id} value={topic.id}>{topic.name || topic.title}</option>
            ))}
          </select>
        </label>

        <div className="space-y-2">
          <p className="text-xs font-bold text-slate-700">Sessions</p>
          {sessions.length === 0 ? (
            <p className="text-[11px] font-semibold text-slate-400">No sessions are available for your academic scope.</p>
          ) : (
            <>
              <select disabled={busy} defaultValue="" onChange={addSession} className={inputClass}>
                <option value="" disabled>Add a session</option>
                {selectableSessions.map((session) => (
                  <option key={session.id} value={session.id}>
                    {session.title}{session.diplomaTitle ? ` — ${session.diplomaTitle}` : ''}
                  </option>
                ))}
              </select>
              <div className="flex flex-wrap gap-1.5">
                {selectedSessions.map((session) => (
                  <span key={session.id} className="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-50 px-2 py-1 text-[11px] font-bold text-slate-600">
                    {session.title}
                    <button type="button" disabled={busy} onClick={() => removeSession(session.id)} aria-label={`Remove ${session.title}`} className="text-slate-400 hover:text-slate-700">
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
