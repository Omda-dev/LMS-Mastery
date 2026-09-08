import { AlertTriangle, CheckCircle2, Circle, Flag, Send, ShieldCheck, Timer } from 'lucide-react'
import { useCallback, useEffect, useMemo, useState } from 'react'
import { attemptState, getAttempt, saveAttemptAnswer, submitAttempt } from '../api/assessmentCore'
import { PageIntro, Panel, Pill, ProgressBar } from '../components/ui'

const OPEN_STATES = new Set(['in_progress', 'in-progress', 'active', 'started', ''])

function remainingSecondsFrom(attempt) {
  const direct = attempt?.remaining_seconds ?? attempt?.remainingSeconds
  if (direct != null) return direct
  const minutes = Number(
    attempt?.duration_minutes
    ?? attempt?.time_limit_minutes
    ?? attempt?.assessment?.duration_minutes
    ?? 0,
  )
  const startedAt = attempt?.started_at ?? attempt?.startedAt ?? attempt?.created_at
  if (!minutes || !startedAt) return null
  const elapsed = Math.floor((Date.now() - new Date(startedAt).getTime()) / 1000)
  return Math.max(0, minutes * 60 - elapsed)
}

function optionValue(option) {
  if (option && typeof option === 'object') return String(option.value ?? option.id ?? option.key ?? option.label ?? option.text ?? '')
  return String(option)
}

function optionLabel(option) {
  if (option && typeof option === 'object') return String(option.label ?? option.text ?? option.value ?? option.id ?? '')
  return String(option)
}

function itemAnswerKey(item) {
  return item?.assessment_form_question_id || item?.form_item_id || item?.id
}

function asAnswerList(value) {
  if (Array.isArray(value)) return value.map(String)
  if (value == null || value === '') return []
  return [String(value)]
}

function formItems(attempt) {
  const raw = attempt?.items || attempt?.form?.items || attempt?.form?.questions || attempt?.assessment?.questions || []
  return (Array.isArray(raw) ? raw : []).map((item, index) => {
    const snapshot = item.snapshot || {}
    const { answer_key: _omitted, ...safe } = item
    const questionId = item.question_id || item.questionId || item.question?.id
    const formQuestionId = item.assessment_form_question_id
    const formItemId = item.form_item_id || (!formQuestionId && item.id && item.id !== questionId ? item.id : undefined)
    return {
      ...safe,
      id: formQuestionId || formItemId || item.id || questionId,
      question_id: questionId,
      assessment_form_question_id: formQuestionId || undefined,
      form_item_id: formItemId || undefined,
      position: item.position || index + 1,
      type: item.type || snapshot.type || 'single_choice',
      content: item.content || item.prompt || item.text || snapshot.content || snapshot.text || snapshot.prompt || '',
      options: item.options || snapshot.options || [],
      option_order: item.option_order,
    }
  }).filter((item) => itemAnswerKey(item))
}

function answersFromAttempt(attempt, items) {
  const map = {}
  for (const answer of attempt?.answers || []) {
    const id = answer.question_id || answer.assessment_form_question_id || answer.form_item_id || answer.id
    if (!id) continue
    map[id] = asAnswerList(answer.answer ?? answer.value)
  }
  for (const item of items) {
    const key = itemAnswerKey(item)
    const saved = item.student_answer ?? item.saved_answer ?? item.response
    if (saved == null || map[key]?.length || map[item.form_item_id]?.length || map[item.question_id]?.length) continue
    map[key] = asAnswerList(saved)
  }
  return map
}

export default function ExamPlayer({ onNavigate }) {
  const attemptId = sessionStorage.getItem('mastery.active_attempt')
  const [attempt, setAttempt] = useState(null)
  const [current, setCurrent] = useState(0)
  const [answers, setAnswers] = useState({})
  const [flagged, setFlagged] = useState([])
  const [seconds, setSeconds] = useState(null)
  const [confirm, setConfirm] = useState(false)
  const [error, setError] = useState('')
  const [saving, setSaving] = useState(false)

  const questions = useMemo(() => formItems(attempt), [attempt])
  const state = attemptState(attempt)
  const locked = !OPEN_STATES.has(state)

  const load = useCallback(async () => {
    if (!attemptId) return
    try {
      const data = await getAttempt(attemptId)
      const items = formItems(data)
      setAttempt(data)
      setSeconds(remainingSecondsFrom(data))
      setAnswers(answersFromAttempt(data, items))
    } catch (failure) {
      setError(failure.message)
    }
  }, [attemptId])

  useEffect(() => { load() }, [load])
  useEffect(() => {
    if (seconds === null || locked) return undefined
    const timer = setInterval(() => setSeconds((value) => Math.max(0, value - 1)), 1000)
    return () => clearInterval(timer)
  }, [seconds === null, locked])
  useEffect(() => {
    if (!attemptId) return undefined
    const poll = setInterval(load, 15000)
    return () => clearInterval(poll)
  }, [attemptId, load])
  useEffect(() => { if (seconds === 0 && !locked) load() }, [seconds, locked, load])

  const question = questions[current]
  const selected = answers[itemAnswerKey(question)] || answers[question?.form_item_id] || []
  const optionValues = useMemo(() => {
    const options = question?.options || []
    if (!question?.option_order?.length) return options
    return question.option_order.map((entry) => {
      if (typeof entry === 'number' || (typeof entry === 'string' && /^\d+$/.test(entry))) {
        return options[Number(entry)]
      }
      return options.includes(entry) ? entry : options.find((option) => optionValue(option) === String(entry)) || entry
    }).filter((option) => option !== undefined && option !== null && option !== '')
  }, [question])

  const save = async (value) => {
    if (!question || locked) return
    const payload = Array.isArray(value) ? value.map(String) : [String(value)]
    const key = itemAnswerKey(question)
    setAnswers((all) => ({ ...all, [key]: payload }))
    setSaving(true)
    setError('')
    try {
      await saveAttemptAnswer(attempt.id, question, payload)
      setAttempt((currentAttempt) => ({ ...currentAttempt, last_saved_at: new Date().toISOString() }))
    } catch (failure) {
      setError(failure.message)
      await load()
    } finally {
      setSaving(false)
    }
  }

  const choose = (option) => {
    const value = optionValue(option)
    const multiple = ['multiple_response', 'multiple_choice'].includes(String(question.type))
    save(multiple
      ? selected.includes(value) ? selected.filter((item) => item !== value) : [...selected, value]
      : [value])
  }

  const submit = async () => {
    setConfirm(false)
    try {
      const data = await submitAttempt(attempt.id)
      setAttempt(data)
      setSeconds(0)
    } catch (failure) {
      setError(failure.message)
    }
  }

  if (!attemptId) {
    return (
      <div className="animate-in">
        <PageIntro eyebrow="Secure exam session" title="No active attempt" description="Open Assessments and start an available exam first." action={<button onClick={() => onNavigate('assessments')} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white">Open assessments</button>} />
      </div>
    )
  }

  if (!attempt || !question) {
    return (
      <div className="animate-in">
        <PageIntro eyebrow="Secure exam session" title={state === 'submitted' || state === 'auto_submitted' ? 'Attempt submitted' : 'Exam'} description={error || (attempt ? 'This attempt contains no questions.' : 'Loading the authoritative attempt from the server…')} />
      </div>
    )
  }

  const time = seconds === null ? 'Untimed' : `${String(Math.floor(seconds / 60)).padStart(2, '0')}:${String(seconds % 60).padStart(2, '0')}`
  const answered = Object.values(answers).filter((value) => value?.length).length

  return (
    <div className="animate-in">
      <PageIntro eyebrow="Secure exam session" title={attempt.assessment?.title || attempt.assessment_title || 'Exam'} description={`Attempt ${attempt.attempt_number ?? 1} of ${attempt.attempt_limit ?? '—'} · Form ${attempt.form_version || 'standard'}`} action={<Pill tone={locked ? 'amber' : 'rose'}><ShieldCheck size={11} className="mr-1" />{(state || 'in_progress').replaceAll('_', ' ')}</Pill>} />
      {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}
      <div className="mb-5 flex flex-col gap-3 rounded-2xl bg-ink-900 px-5 py-4 text-white sm:flex-row sm:items-center sm:justify-between">
        <div className="flex items-center gap-2 text-xs font-bold"><Timer size={16} className={seconds !== null && seconds < 300 ? 'text-rose-400' : 'text-mint-400'} />Time remaining <span className="ml-1 text-base tabular-nums">{time}</span></div>
        <span className="flex items-center gap-1 text-[10px] text-emerald-300"><CheckCircle2 size={13} />{saving ? 'Saving…' : attempt.last_saved_at ? 'Answer confirmed by server' : 'No answer saved yet'}</span>
        <button disabled={locked} onClick={() => setConfirm(true)} className="flex items-center justify-center gap-2 rounded-xl bg-rose-600 px-4 py-2.5 text-xs font-bold disabled:opacity-40"><Send size={14} />Submit exam</button>
      </div>
      <div className="grid gap-6 lg:grid-cols-[250px_1fr]">
        <Panel className="h-fit p-5">
          <h2 className="mb-4 text-xs font-bold">Question navigator</h2>
          <div className="grid grid-cols-5 gap-2">
            {questions.map((item, index) => (
              <button key={itemAnswerKey(item)} onClick={() => setCurrent(index)} className={`relative grid h-8 place-items-center rounded-lg text-[9px] font-bold ${current === index ? 'bg-ink-900 text-white' : (answers[itemAnswerKey(item)] || answers[item.form_item_id])?.length ? 'bg-teal-100 text-teal-700' : 'bg-slate-100 text-slate-500'}`}>
                {index + 1}
                {flagged.includes(itemAnswerKey(item)) && <span className="absolute -right-0.5 -top-0.5 h-2 w-2 rounded-full bg-amber-500" />}
              </button>
            ))}
          </div>
          <div className="mt-5 border-t border-slate-100 pt-4 text-[10px] text-slate-500"><p>{answered} answered · {flagged.length} flagged</p><ProgressBar value={(answered / questions.length) * 100} height="h-1.5" /></div>
        </Panel>
        <Panel>
          <div className="flex flex-wrap items-start justify-between gap-3 border-b border-slate-100 px-5 py-4">
            <div className="flex min-w-0 flex-wrap items-center gap-3">
              <h2 className="font-bold">Question {current + 1} of {questions.length}</h2>
              <Pill tone="violet">{String(question.type).replaceAll('_', ' ')}</Pill>
            </div>
            <button onClick={() => setFlagged((all) => all.includes(itemAnswerKey(question)) ? all.filter((id) => id !== itemAnswerKey(question)) : [...all, itemAnswerKey(question)])} className="flex shrink-0 items-center gap-2 rounded-xl border border-slate-200 px-3 py-2 text-[10px] font-bold"><Flag size={13} />Flag</button>
          </div>
          <div className="p-5 sm:p-6">
            <h3 className="text-lg font-bold">{question.content}</h3>
            {optionValues.length ? (
              <div className="mt-5 space-y-3">
                {optionValues.map((option) => {
                  const value = optionValue(option)
                  const chosen = selected.includes(value)
                  return (
                    <button disabled={locked} key={value} onClick={() => choose(option)} className={`flex w-full items-center gap-3 rounded-xl border p-4 text-left text-sm ${chosen ? 'border-mint-400 bg-teal-50 text-teal-800' : 'border-slate-200 text-slate-600'}`}>
                      {chosen ? <CheckCircle2 size={18} /> : <Circle size={18} />}
                      {optionLabel(option)}
                    </button>
                  )
                })}
              </div>
            ) : (
              <textarea disabled={locked} value={selected[0] || ''} onChange={(event) => setAnswers((all) => ({ ...all, [itemAnswerKey(question)]: [event.target.value] }))} onBlur={(event) => save([event.target.value])} rows={5} className="mt-5 w-full rounded-xl border border-slate-200 p-3 text-sm" />
            )}
          </div>
          <div className="flex flex-col gap-3 border-t border-slate-100 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
            <button onClick={() => setCurrent((value) => Math.max(0, value - 1))} disabled={current === 0} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold disabled:opacity-30">Previous</button>
            <button onClick={() => setCurrent((value) => Math.min(questions.length - 1, value + 1))} className="rounded-xl bg-mint-500 px-4 py-2.5 text-xs font-bold text-white">Next</button>
          </div>
        </Panel>
      </div>
      {confirm && (
        <div className="fixed inset-0 z-50 grid place-items-center bg-slate-950/50 p-5">
          <div className="w-full max-w-md rounded-3xl bg-white p-6">
            <AlertTriangle className="text-amber-600" />
            <h2 className="mt-4 text-xl font-bold">Submit this attempt?</h2>
            <p className="mt-2 text-sm text-slate-500">Saved answers remain immutable in attempt history.</p>
            <div className="mt-6 flex gap-3">
              <button onClick={() => setConfirm(false)} className="flex-1 rounded-xl border px-4 py-3 text-xs font-bold">Continue</button>
              <button onClick={submit} className="flex-1 rounded-xl bg-rose-600 px-4 py-3 text-xs font-bold text-white">Submit now</button>
            </div>
          </div>
        </div>
      )}
    </div>
  )
}
