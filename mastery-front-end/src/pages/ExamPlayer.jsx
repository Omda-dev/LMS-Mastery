import { AlertTriangle, CheckCircle2, Circle, Flag, Loader2, Send, ShieldCheck, Timer } from 'lucide-react'
import { memo, useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { attemptState, getAttempt, recordAttemptViolation, saveAttemptAnswer, submitAttempt } from '../api/assessmentCore'
import { PageIntro, Panel, Pill, ProgressBar } from '../components/ui'
import { useExamLock } from '../context/ExamLockContext'
import { applyOptionOrder } from '../domain/assessment'
import {
  MAX_VIOLATIONS,
  decideViolationSignal,
  describeViolationState,
  shouldTreatFullscreenExitAsViolation,
  shouldUseLockMode,
} from '../domain/examLock'
import { computeSubmitSummary, formatDuration, isSubmittedState, isTimeCritical, mergeServerAnswers, shouldShowResultsButton } from '../domain/examPlayer'

const OPEN_STATES = new Set(['in_progress', 'in-progress', 'active', 'started', ''])

// Anti-cheat lock mode V1 (audit sections 6, 9, 16, 25). Feature-detected
// once at module load — browser capability doesn't change mid-session.
// Safari (desktop and iPadOS) needs the webkit-prefixed names; iPhone
// Safari exposes neither for arbitrary elements, which this correctly
// reports as unsupported rather than throwing when Start Exam is clicked.
const FULLSCREEN_SUPPORTED = typeof document !== 'undefined' && Boolean(
  document.documentElement?.requestFullscreen || document.documentElement?.webkitRequestFullscreen,
)

function isCurrentlyFullscreen() {
  return Boolean(document.fullscreenElement || document.webkitFullscreenElement)
}

// Must be called SYNCHRONOUSLY from inside a user-gesture handler (the
// Start Exam button's onClick, before any `await`) — browsers refuse a
// fullscreen request made outside that call stack. Never throws and never
// blocks the exam: an unsupported browser or a denied/rejected request both
// resolve `false` instead of rejecting, so the caller can always continue
// in degraded (non-fullscreen) lock mode.
function requestFullscreenSafely() {
  const element = document.documentElement
  const request = element?.requestFullscreen || element?.webkitRequestFullscreen
  if (!request) return Promise.resolve(false)
  try {
    const result = request.call(element)
    if (result && typeof result.then === 'function') {
      return result.then(() => true).catch(() => false)
    }
    // Older Safari's webkitRequestFullscreen returns nothing — the
    // fullscreenchange listener is what actually confirms entry.
    return Promise.resolve(true)
  } catch {
    return Promise.resolve(false)
  }
}

function exitFullscreenSafely() {
  if (!isCurrentlyFullscreen()) return
  const exit = document.exitFullscreen || document.webkitExitFullscreen
  try {
    exit?.call(document)
  } catch {
    // Nothing useful to do with a rejected/unsupported exit — the student
    // is leaving the locked flow regardless (submit already succeeded).
  }
}

// Root cause (Phase 1 trace): the backend's `remaining_seconds`
// (AttemptResource) is computed via Carbon 3's diffInSeconds(), which
// returns a float in this Carbon major version — the source of the
// reported "05:53.63236999999998" display. Flooring here, at the single
// point this value enters component state, means every consumer
// downstream (the timer display, the <5-minute warning check) only ever
// sees a clean integer — never a decimal, however that value was produced.
function remainingSecondsFrom(attempt) {
  const direct = attempt?.remaining_seconds ?? attempt?.remainingSeconds
  if (direct != null) return Math.max(0, Math.floor(Number(direct)))
  const minutes = Number(
    attempt?.duration_minutes
    ?? attempt?.time_limit_minutes
    ?? attempt?.assessment?.duration_minutes
    ?? 0,
  )
  const startedAt = attempt?.started_at ?? attempt?.startedAt ?? attempt?.created_at
  if (!minutes || !startedAt) return null
  const elapsed = Math.floor((Date.now() - new Date(startedAt).getTime()) / 1000)
  return Math.max(0, Math.floor(minutes * 60 - elapsed))
}

// Owns its own per-second tick so a countdown update only re-renders this
// small leaf, not the whole exam page (question panel, navigator, etc.) —
// the "avoid unnecessary re-renders" goal. `initialSeconds` is still fully
// server-authoritative: every ~15s poll passes down a fresh value from
// AttemptResource, and the effect below resyncs the internal countdown to
// it, so server truth always wins over client drift. Anti-cheat lock mode
// never touches this component or its effects — the countdown keeps
// ticking regardless of tab visibility, fullscreen state, or an open
// warning modal (audit section 23).
const ExamTimer = memo(function ExamTimer({ initialSeconds, locked, onExpire }) {
  const [seconds, setSeconds] = useState(initialSeconds)

  useEffect(() => { setSeconds(initialSeconds) }, [initialSeconds])

  useEffect(() => {
    if (seconds === null || locked) return undefined
    const timer = setInterval(() => setSeconds((value) => (value === null ? value : Math.max(0, value - 1))), 1000)
    return () => clearInterval(timer)
  }, [seconds === null, locked])

  useEffect(() => { if (seconds === 0 && !locked) onExpire?.() }, [seconds, locked, onExpire])

  const critical = isTimeCritical(seconds)

  return (
    <div className="flex items-center gap-2 text-xs font-bold">
      <Timer size={16} className={critical ? 'text-rose-400' : 'text-mint-400'} />
      Time remaining
      <span className={`ml-1 text-base tabular-nums ${critical ? 'text-rose-300' : ''}`}>{formatDuration(seconds)}</span>
      {critical && <span className="rounded-full bg-rose-500/20 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide text-rose-300">Less than 5 min</span>}
    </div>
  )
})

// The current question's own save state, in the exact three wordings
// requested — never "Saved" until the server has actually confirmed it,
// never silent about a failure, always offering an immediate retry.
function SaveStatusIndicator({ status, onRetry }) {
  if (status === 'saving') {
    return <span className="flex items-center gap-1.5 text-[10px] font-bold text-slate-300"><Loader2 size={13} className="animate-spin" />Saving...</span>
  }
  if (status === 'error') {
    return (
      <button onClick={onRetry} className="flex items-center gap-1.5 text-[10px] font-bold text-rose-300 hover:text-rose-200">
        <AlertTriangle size={13} />Save failed — Retry
      </button>
    )
  }
  if (status === 'saved') {
    return <span className="flex items-center gap-1.5 text-[10px] font-bold text-emerald-300"><CheckCircle2 size={13} />Saved</span>
  }
  return <span className="flex items-center gap-1.5 text-[10px] text-slate-400"><CheckCircle2 size={13} className="opacity-40" />No answer saved yet</span>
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

// True/False questions are stored with correct_answer = { correct: bool } and
// no `options` column (QuestionBankQuestionMapper.php / questionForm.js both
// omit options for this type), so the snapshot the student receives never has
// an options array to render from. Rather than change that stored shape,
// deliver an explicit True/False control here and submit the exact lowercase
// string tokens Question::normalizeAnswerKey()/GradingService::gradeTrueFalse()
// already compare against (`'true'` / `'false'`).
const TRUE_FALSE_OPTIONS = [
  { value: 'true', label: 'True' },
  { value: 'false', label: 'False' },
]

function isTrueFalseQuestion(question) {
  return String(question?.type || '').toLowerCase() === 'true_false'
}

// Integration-audit Step 11: a numeric-oriented input, not the generic
// free-text fallback every other open-ended type still uses. Tolerance/unit
// are never delivered to the student here (DeterministicAssemblyService's
// frozen snapshot never carries them — see GradingService::numericTolerance()
// for why grading still works without them reaching this page); only the
// question's own text is expected to state any required unit.
function isNumericQuestion(question) {
  return String(question?.type || '').toLowerCase() === 'numeric'
}

// Code V2. `language` / `starter_code` / `visible_tests` are delivered as
// plain top-level fields on the item (see AttemptLifecycleService's
// studentSafeCodeFields()) — formItems()'s `...safe` spread already carries
// them through unchanged, so no extra mapping is needed here.
function isCodeQuestion(question) {
  return String(question?.type || '').toLowerCase() === 'code'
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
  // Per-question save state — replaces a single page-wide `saving` boolean,
  // which could only ever describe the LAST save call, never "is THIS
  // question's currently-displayed answer actually confirmed by the
  // server". Values: 'saving' | 'saved' | 'error' (absent = never attempted).
  const [saveStatus, setSaveStatus] = useState({})

  // Keys whose local answer is not yet confirmed identical to the server —
  // set the instant a local edit happens, cleared only once that exact save
  // succeeds. The periodic poll/full reload consults this so it can never
  // clobber an answer the student is mid-typing, waiting to save, or
  // retrying after a failure (root cause of "answers sometimes appearing
  // unsaved after navigation" — see mergeServerAnswers()).
  const dirtyKeysRef = useRef(new Set())
  // One increasing ticket per question key — guards against an OLDER save
  // request's response (success or failure) landing after a NEWER one for
  // the same question and incorrectly overwriting its status.
  const saveTicketsRef = useRef({})

  // --- Anti-cheat lock mode V1 (audit sections 7-22) ---------------------
  const { setExamLock } = useExamLock()
  // Whether the student has clicked "Start/Resume Exam" THIS page load —
  // always starts false, including after a refresh, so the gate (and a
  // fresh fullscreen request) always reappears on resume (audit section 21).
  const [gatePassed, setGatePassed] = useState(false)
  // Server-derived, never a locally-incremented number (audit section 12) —
  // initialized from AttemptResource's exam_violation_count on every load(),
  // so a refresh shows the true count, never a reset-to-zero.
  const [violationCount, setViolationCount] = useState(0)
  // The transient warning/final-warning/auto-submitting modal — null when
  // nothing is being shown. Only ever set from a SERVER-CONFIRMED response.
  const [violationModal, setViolationModal] = useState(null)
  // A failed violation POST shows here (non-destructive) — never affects
  // violationCount and never triggers auto-submit on its own.
  const [violationError, setViolationError] = useState('')
  const [fullscreenNote, setFullscreenNote] = useState('')
  const [autoSubmitting, setAutoSubmitting] = useState(false)

  const everEnteredFullscreenRef = useRef(false)
  const lastSignalRef = useRef(null) // dedup state machine's {type, at}
  const recordingRef = useRef(false) // one violation POST in flight at a time
  const autoSubmitTriggeredRef = useRef(false)
  const submittingRef = useRef(false)
  // The latest in-flight saveAttemptAnswer() promise, if any — the minimal
  // addition needed so auto-submit can best-effort await it (audit section
  // 14) without inventing a second autosave-tracking mechanism.
  const inFlightSaveRef = useRef(null)
  const attemptRef = useRef(attempt)
  const lockActiveRef = useRef(false)

  const questions = useMemo(() => formItems(attempt), [attempt])
  const state = attemptState(attempt)
  const locked = !OPEN_STATES.has(state)

  // practice_quiz is explicitly excluded; only the graded types the audit
  // confirmed share ExamPlayer (session_quiz/course_exam/diploma_final_exam)
  // ever activate lock mode — never derived from "this is ExamPlayer" alone.
  const assessmentType = attempt?.assessment?.type
  const lockEligible = shouldUseLockMode(assessmentType)
  const lockActive = lockEligible && !locked && gatePassed
  const showGate = lockEligible && !locked && !gatePassed

  useEffect(() => { attemptRef.current = attempt }, [attempt])
  useEffect(() => { lockActiveRef.current = lockActive }, [lockActive])

  const load = useCallback(async () => {
    if (!attemptId) return
    try {
      const data = await getAttempt(attemptId)
      const items = formItems(data)
      setAttempt(data)
      setSeconds(remainingSecondsFrom(data))
      // Audit section 22: always trust the server's own count, never reset
      // it locally — this is what makes a refreshed page show the correct
      // remaining-violations state instead of silently starting over at 0.
      const serverViolationCount = Number(data?.exam_violation_count)
      if (Number.isFinite(serverViolationCount)) setViolationCount(serverViolationCount)
      const serverAnswers = answersFromAttempt(data, items)
      setAnswers((currentAnswers) => mergeServerAnswers(currentAnswers, serverAnswers, dirtyKeysRef.current))
      // A question answered in an earlier session (or by a prior load()
      // before this component tracked per-question status at all) already
      // has a server-confirmed answer with no local status entry yet —
      // show it as 'saved', not the more alarming "No answer saved yet".
      // Never touches a key with an existing status (a dirty/in-flight/
      // failed edit always wins).
      setSaveStatus((currentStatus) => {
        let changed = false
        const next = { ...currentStatus }
        for (const key of Object.keys(serverAnswers)) {
          if (next[key] || dirtyKeysRef.current.has(key)) continue
          if ((serverAnswers[key] || []).length > 0) {
            next[key] = 'saved'
            changed = true
          }
        }
        return changed ? next : currentStatus
      })
    } catch (failure) {
      setError(failure.message)
    }
  }, [attemptId])

  useEffect(() => { load() }, [load])
  useEffect(() => {
    if (!attemptId) return undefined
    const poll = setInterval(load, 15000)
    return () => clearInterval(poll)
  }, [attemptId, load])

  const question = questions[current]
  const selected = answers[itemAnswerKey(question)] || answers[question?.form_item_id] || []
  const optionValues = useMemo(
    () => applyOptionOrder(question?.options, question?.option_order),
    [question],
  )

  // Phase 1 rewrite. Root causes fixed here:
  //  1. A failed save used to call load(), which replaces the ENTIRE
  //     answers map from the server — silently reverting the very answer
  //     that just failed to save (and anything else not yet confirmed).
  //     Now a failure only marks that one question 'error' and leaves the
  //     local answer exactly as the student left it, ready to retry.
  //  2. Nothing prevented an older, slower save request's response from
  //     landing after a newer one and (a) showing "Saved" for data the
  //     student has since changed again, or (b) marking a newer edit as
  //     failed because an old, already-superseded request errored. The
  //     per-key ticket below discards any response that is no longer the
  //     latest request for that question.
  //  3. A duplicate save (e.g. a blur firing with an unchanged value) is
  //     skipped once that exact value is already confirmed saved.
  const save = async (value, { targetQuestion = question } = {}) => {
    if (!targetQuestion || locked) return
    const payload = Array.isArray(value) ? value.map(String) : [String(value)]
    const key = itemAnswerKey(targetQuestion)
    if (!key) return

    const unchanged = JSON.stringify(answers[key] || []) === JSON.stringify(payload)
    if (unchanged && saveStatus[key] === 'saved') return

    setAnswers((all) => ({ ...all, [key]: payload }))
    dirtyKeysRef.current.add(key)
    setSaveStatus((all) => ({ ...all, [key]: 'saving' }))
    setError('')

    const ticket = (saveTicketsRef.current[key] || 0) + 1
    saveTicketsRef.current[key] = ticket
    const isLatest = () => saveTicketsRef.current[key] === ticket

    const savePromise = saveAttemptAnswer(attempt.id, targetQuestion, payload)
    inFlightSaveRef.current = savePromise

    try {
      await savePromise
      if (!isLatest()) return // a newer edit already superseded this request
      dirtyKeysRef.current.delete(key)
      setSaveStatus((all) => ({ ...all, [key]: 'saved' }))
      setAttempt((currentAttempt) => ({ ...currentAttempt, last_saved_at: new Date().toISOString() }))
    } catch (failure) {
      if (!isLatest()) return // a newer edit is already in flight/resolved — don't mark it failed
      setSaveStatus((all) => ({ ...all, [key]: 'error' }))
      setError(failure.message)
    } finally {
      if (inFlightSaveRef.current === savePromise) inFlightSaveRef.current = null
    }
  }

  const retry = () => {
    if (!question) return
    save(selected, { targetQuestion: question })
  }

  // Reuses the EXACT existing submitAttempt() the manual Submit button
  // calls — never a second/parallel submit implementation (audit section
  // 14). Best-effort awaits whatever answer save is currently in flight
  // first; guarded so only one auto-submit can ever actually fire.
  const triggerAutoSubmit = useCallback(async () => {
    if (submittingRef.current || autoSubmitTriggeredRef.current) return
    autoSubmitTriggeredRef.current = true
    submittingRef.current = true
    setAutoSubmitting(true)
    try {
      if (inFlightSaveRef.current) {
        try {
          await inFlightSaveRef.current
        } catch {
          // save() itself already surfaces this via saveStatus/error —
          // auto-submit proceeds regardless, best-effort only.
        }
      }
      const currentAttempt = attemptRef.current
      const data = await submitAttempt(currentAttempt.id)
      setAttempt(data)
      setSeconds(0)
    } catch (failure) {
      if (Number(failure?.status) === 422) {
        // SubmitAttempt's own idempotent guard ("Attempt has already been
        // submitted.") is terminal, not an error to retry — reload the
        // authoritative attempt exactly like any other resume would.
        await load()
      } else {
        setError(failure.message)
        // Transient failure (e.g. network) — allow a later violation/poll
        // to try again rather than being stuck forever.
        autoSubmitTriggeredRef.current = false
      }
    } finally {
      submittingRef.current = false
      setAutoSubmitting(false)
    }
  }, [load])

  // The one internal handler every violation signal funnels through (audit
  // section 12). Ignores anything while lock is inactive or the attempt is
  // no longer in_progress, never trusts/increments a local count, and
  // always defers to the server's own violation_count for both the warning
  // UI and the auto-submit decision.
  const recordViolation = useCallback(async (type) => {
    if (!lockActiveRef.current) return
    const currentAttempt = attemptRef.current
    if (!currentAttempt || attemptState(currentAttempt) !== 'in_progress') return
    if (recordingRef.current) return

    recordingRef.current = true
    setViolationError('')
    try {
      const response = await recordAttemptViolation(currentAttempt.id, type)
      const count = Number(response?.violation_count)
      const maxViolations = Number(response?.max_violations) || MAX_VIOLATIONS
      if (Number.isFinite(count)) {
        setViolationCount(count)
        const nextState = describeViolationState(count, maxViolations)
        if (nextState.severity !== 'none') setViolationModal(nextState)
        if (nextState.shouldAutoSubmit) triggerAutoSubmit()
      }
    } catch (failure) {
      // Non-destructive: the lock stays fully active, and no unconfirmed
      // local count is ever used to decide anything.
      setViolationError(failure.message || 'Could not record this event. Your exam lock remains active.')
    } finally {
      recordingRef.current = false
    }
  }, [triggerAutoSubmit])

  // The dedup state machine (domain/examLock.js's decideViolationSignal)
  // decides whether a raw browser signal becomes a recorded violation —
  // this is the one place that calls it and updates its running state.
  const handleSignal = useCallback((signal) => {
    const decision = decideViolationSignal(signal, {
      documentHidden: document.hidden,
      previous: lastSignalRef.current,
      now: Date.now(),
    })
    lastSignalRef.current = decision.next
    if (decision.record) recordViolation(decision.type)
  }, [recordViolation])

  // Reports lock state up to App.jsx's single navigation chokepoint (audit
  // sections 18/19) via the ExamLockContext ref bridge. Deactivating is
  // automatic the instant lockActive turns false (submit success flips
  // `state`, which recomputes lockActive on the very next render) — no
  // imperative "deactivate" call is needed anywhere else.
  useEffect(() => {
    setExamLock(lockActive, lockActive ? () => handleSignal('navigation_attempt') : null)
    return () => setExamLock(false)
  }, [lockActive, setExamLock, handleSignal])

  // The actual browser-level violation listeners — registered only while
  // lock mode is active, and fully torn down the instant it is not
  // (attempt submitted, expired, or component unmounted).
  useEffect(() => {
    if (!lockActive) return undefined

    const onVisibilityChange = () => {
      if (document.hidden) handleSignal('hidden')
    }
    const onBlur = () => handleSignal('blur')
    const onFullscreenChange = () => {
      const active = isCurrentlyFullscreen()
      if (active) everEnteredFullscreenRef.current = true
      if (shouldTreatFullscreenExitAsViolation(everEnteredFullscreenRef.current, active)) {
        handleSignal('fullscreen_exit')
      }
    }
    const onBeforeUnload = (event) => {
      // Native browser warning only (audit section 16) — an async
      // violation POST is not reliable during unload, so nothing is
      // recorded here; the primary authoritative signals stay
      // visibilitychange/fullscreenchange/deduped blur/navigation_attempt.
      event.preventDefault()
      event.returnValue = ''
    }

    document.addEventListener('visibilitychange', onVisibilityChange)
    window.addEventListener('blur', onBlur)
    document.addEventListener('fullscreenchange', onFullscreenChange)
    document.addEventListener('webkitfullscreenchange', onFullscreenChange)
    window.addEventListener('beforeunload', onBeforeUnload)

    return () => {
      document.removeEventListener('visibilitychange', onVisibilityChange)
      window.removeEventListener('blur', onBlur)
      document.removeEventListener('fullscreenchange', onFullscreenChange)
      document.removeEventListener('webkitfullscreenchange', onFullscreenChange)
      window.removeEventListener('beforeunload', onBeforeUnload)
    }
  }, [lockActive, handleSignal])

  // Exiting fullscreen is the one lock-teardown side effect that still
  // needs an explicit call once lockActive turns false (manual submit,
  // auto-submit, or expiry) — a no-op if not currently in fullscreen.
  useEffect(() => {
    if (!lockActive) exitFullscreenSafely()
  }, [lockActive])

  // For free-text fields (numeric/text/code), typing updates local state on
  // every keystroke but only saves on blur — this key must be marked dirty
  // the instant a keystroke happens, not just when save() eventually fires,
  // otherwise a poll landing mid-typing (before the first blur) would
  // overwrite what the student is actively typing with the older, still-
  // confirmed server value.
  const setLocalDraft = (key, payload) => {
    dirtyKeysRef.current.add(key)
    setAnswers((all) => ({ ...all, [key]: payload }))
  }

  // Code V2: Tab inserts 4 spaces at the caret instead of moving focus away
  // — the one thing a plain <textarea> needs help with for code entry.
  // Routed through the same setLocalDraft() the textarea's onChange uses
  // (never a direct, React-bypassing DOM mutation) so the value stays in
  // sync with what gets saved on blur.
  const handleCodeTab = (event) => {
    if (event.key !== 'Tab') return
    event.preventDefault()
    const { selectionStart, selectionEnd, value } = event.target
    const next = `${value.slice(0, selectionStart)}    ${value.slice(selectionEnd)}`
    setLocalDraft(itemAnswerKey(question), [next])
    requestAnimationFrame(() => {
      event.target.selectionStart = event.target.selectionEnd = selectionStart + 4
    })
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

  // Start Exam gate button (audit section 8). Order matters:
  //   1. request fullscreen SYNCHRONOUSLY, before any await, from this same
  //      user-gesture call stack — browsers refuse it otherwise;
  //   2. activate lock mode (gatePassed=true, in this same tick);
  //   3. the exam content renders immediately from that state update —
  //      never blocked on whether the fullscreen promise has resolved yet.
  const handleStartExam = () => {
    const fullscreenPromise = requestFullscreenSafely()
    setGatePassed(true)
    fullscreenPromise.then((entered) => {
      everEnteredFullscreenRef.current = entered && isCurrentlyFullscreen()
      if (!entered) {
        setFullscreenNote(
          FULLSCREEN_SUPPORTED
            ? 'Fullscreen could not be enabled. Your exam continues in locked mode without it.'
            : "Fullscreen isn't available on this browser. Your exam continues in locked mode without it.",
        )
      }
    })
  }

  if (!attemptId) {
    return (
      <div className="animate-in">
        <PageIntro eyebrow="Secure exam session" title="No active attempt" description="Open Assessments and start an available exam first." action={<button onClick={() => onNavigate('assessments')} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white">Open assessments</button>} />
      </div>
    )
  }

  if (!attempt) {
    return (
      <div className="animate-in">
        <PageIntro eyebrow="Secure exam session" title="Exam" description={error || 'Loading the authoritative attempt from the server…'} />
      </div>
    )
  }

  // Post-submission exit flow. This is a server-confirmed state (`state`
  // comes straight from attemptState(attempt), the same source every other
  // lock check already uses) — reached both immediately after a successful
  // submit() and on reopening an already-submitted attempt directly. The
  // question UI (and its Submit Exam button, and the ticking ExamTimer) is
  // never rendered here at all, not merely disabled — nothing left to
  // accidentally look "still active" or "still actionable". No automatic
  // redirect: the student explicitly chooses when to leave via the buttons
  // below. lockActive is already false by the time this renders (state is
  // no longer in_progress), which already tore down every listener and
  // exited fullscreen — see the effects above.
  if (isSubmittedState(state)) {
    const resultsReleased = shouldShowResultsButton(attempt)
    const backToAssessments = () => {
      sessionStorage.removeItem('mastery.active_attempt')
      onNavigate('assessments')
    }

    return (
      <div className="animate-in">
        <PageIntro eyebrow="Secure exam session" title={attempt.assessment?.title || attempt.assessment_title || 'Exam'} description="This attempt has been submitted and can no longer be changed." />
        <Panel className="mx-auto max-w-lg p-8 text-center">
          <div className="mx-auto grid h-14 w-14 place-items-center rounded-full bg-emerald-100 text-emerald-600">
            <CheckCircle2 size={28} />
          </div>
          <h2 className="mt-4 text-xl font-bold text-ink-950">Exam submitted successfully</h2>
          <p className="mt-2 text-sm text-slate-500">Your answers have been recorded. You may now leave this page.</p>
          <div className="mt-6 flex flex-col items-center gap-3 sm:flex-row sm:justify-center">
            <button onClick={backToAssessments} className="w-full rounded-2xl bg-ink-900 px-6 py-3.5 text-sm font-extrabold text-white shadow-lg transition hover:bg-ink-800 sm:w-auto">
              Back to Assessments
            </button>
            {resultsReleased && (
              <button
                onClick={() => onNavigate('results', { assessmentId: attempt.assessment_id || attempt.assessment?.id })}
                className="w-full rounded-2xl border-2 border-rose-600 px-6 py-3.5 text-sm font-extrabold text-rose-700 transition hover:bg-rose-50 sm:w-auto"
              >
                View Results
              </button>
            )}
          </div>
        </Panel>
      </div>
    )
  }

  // Anti-cheat lock mode V1 (audit section 8, 21): shown before any
  // question for every newly loaded/resumed active lockable attempt —
  // including after a refresh, since gatePassed always starts false. Skips
  // entirely for non-lockable types (practice_quiz, anything not graded).
  if (showGate) {
    const isResuming = violationCount > 0 || Object.keys(answers).length > 0
    return (
      <div className="animate-in">
        <PageIntro eyebrow="Secure exam session" title={attempt.assessment?.title || attempt.assessment_title || 'Exam'} description="This attempt is protected by exam lock mode." />
        <Panel className="mx-auto max-w-lg p-8 text-center">
          <div className="mx-auto grid h-14 w-14 place-items-center rounded-full bg-amber-100 text-amber-600">
            <ShieldCheck size={28} />
          </div>
          <h2 className="mt-4 text-xl font-bold text-ink-950">{isResuming ? 'Welcome back — ready to continue?' : 'Ready to begin?'}</h2>
          <div className="mt-4 space-y-2 text-left text-xs leading-5 text-slate-600">
            <p>This exam will enter fullscreen where your browser supports it.</p>
            <p>Leaving the tab, the window, or fullscreen will be recorded as a violation.</p>
            <p>Repeated violations may automatically submit your exam.</p>
            <p>The timer keeps running the entire time, even outside the tab.</p>
          </div>
          {violationCount > 0 && (
            <p className="mt-4 rounded-xl bg-amber-50 px-4 py-3 text-xs font-semibold text-amber-800">
              {violationCount} violation{violationCount === 1 ? '' : 's'} already recorded on this attempt — {Math.max(0, MAX_VIOLATIONS - violationCount)} more will submit it automatically.
            </p>
          )}
          {!FULLSCREEN_SUPPORTED && (
            <p className="mt-4 text-xs font-semibold text-slate-500">Fullscreen isn't available on this browser. The exam will still be locked and monitored without it.</p>
          )}
          <button onClick={handleStartExam} className="mt-6 w-full rounded-2xl bg-ink-900 px-6 py-3.5 text-sm font-extrabold text-white shadow-lg transition hover:bg-ink-800">
            {isResuming ? 'Resume Exam' : 'Start Exam'}
          </button>
        </Panel>
      </div>
    )
  }

  if (!question) {
    return (
      <div className="animate-in">
        <PageIntro eyebrow="Secure exam session" title="Exam" description={error || 'This attempt contains no questions.'} />
      </div>
    )
  }

  const questionKeys = questions.map(itemAnswerKey)
  const summary = computeSubmitSummary(questionKeys, answers, flagged)
  const currentKey = itemAnswerKey(question)
  const currentStatus = saveStatus[currentKey]

  return (
    <div className="animate-in">
      <PageIntro eyebrow="Secure exam session" title={attempt.assessment?.title || attempt.assessment_title || 'Exam'} description={`Attempt ${attempt.attempt_number ?? 1} of ${attempt.attempt_limit ?? '—'} · Form ${attempt.form_version || 'standard'}`} action={<Pill tone={locked ? 'amber' : 'rose'}><ShieldCheck size={11} className="mr-1" />{(state || 'in_progress').replaceAll('_', ' ')}</Pill>} />
      {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}
      {violationError && <p className="mb-4 rounded-xl bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-800">{violationError}</p>}
      {lockActive && fullscreenNote && <p className="mb-4 rounded-xl bg-slate-50 px-4 py-3 text-xs font-semibold text-slate-500">{fullscreenNote}</p>}
      <div className="mb-5 flex flex-col gap-3 rounded-2xl bg-ink-900 px-5 py-4 text-white sm:flex-row sm:items-center sm:justify-between">
        <div className="flex flex-wrap items-center gap-3">
          <ExamTimer initialSeconds={seconds} locked={locked} onExpire={load} />
          {lockActive && violationCount > 0 && (
            <Pill tone="rose">{violationCount}/{MAX_VIOLATIONS} violations</Pill>
          )}
        </div>
        <SaveStatusIndicator status={currentStatus} onRetry={retry} />
        <button
          disabled={locked || autoSubmitting}
          onClick={() => setConfirm(true)}
          title={locked ? 'This attempt is no longer open for changes.' : autoSubmitting ? 'Your exam is being submitted automatically.' : undefined}
          // Disabled state stays on-brand (muted burgundy, from the SAME
          // custom rose-* palette the enabled button uses — see index.css's
          // @theme, where rose-50/100 are the palette's own light tints and
          // rose-600 is the solid brand burgundy) rather than a generic
          // gray, while remaining unmistakably different from the enabled
          // state: light pink fill + burgundy text/icon vs. solid burgundy
          // fill + white text.
          className="flex items-center justify-center gap-2 rounded-2xl border-2 px-6 py-3.5 text-sm font-extrabold shadow-lg transition disabled:cursor-not-allowed disabled:shadow-none enabled:border-transparent enabled:bg-rose-600 enabled:text-white enabled:shadow-rose-900/30 enabled:ring-2 enabled:ring-rose-400/40 enabled:hover:bg-rose-500 disabled:border-rose-600 disabled:bg-rose-100 disabled:text-rose-700"
        >
          <Send size={16} />Submit exam
        </button>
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
          <div className="mt-5 border-t border-slate-100 pt-4 text-[10px] text-slate-500"><p>{summary.answered} answered · {summary.flagged} flagged</p><ProgressBar value={(summary.answered / Math.max(1, summary.total)) * 100} height="h-1.5" /></div>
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
            {isTrueFalseQuestion(question) ? (
              <div className="mt-5 space-y-3">
                {TRUE_FALSE_OPTIONS.map(({ value, label }) => {
                  const chosen = selected.includes(value)
                  return (
                    <button disabled={locked} key={value} onClick={() => save([value])} className={`flex w-full items-center gap-3 rounded-xl border p-4 text-left text-sm ${chosen ? 'border-mint-400 bg-teal-50 text-teal-800' : 'border-slate-200 text-slate-600'}`}>
                      {chosen ? <CheckCircle2 size={18} /> : <Circle size={18} />}
                      {label}
                    </button>
                  )
                })}
              </div>
            ) : optionValues.length ? (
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
            ) : isNumericQuestion(question) ? (
              <input
                type="number" inputMode="decimal" step="any" disabled={locked} value={selected[0] || ''}
                onChange={(event) => setLocalDraft(itemAnswerKey(question), [event.target.value])}
                onBlur={(event) => save([event.target.value])}
                className="mt-5 w-full max-w-xs rounded-xl border border-slate-200 p-3 text-sm"
                placeholder="Enter a number"
              />
            ) : isCodeQuestion(question) ? (
              <div className="mt-5 space-y-3">
                <div className="flex flex-wrap items-center gap-2">
                  {question.language && <Pill tone="slate">{question.language}</Pill>}
                  <span className="text-[10px] font-semibold text-slate-400">Your code is auto-saved when you click away from the editor.</span>
                </div>
                <textarea
                  disabled={locked}
                  spellCheck={false}
                  value={selected[0] ?? question.starter_code ?? ''}
                  onChange={(event) => setLocalDraft(itemAnswerKey(question), [event.target.value])}
                  onKeyDown={handleCodeTab}
                  onBlur={(event) => save([event.target.value])}
                  rows={14}
                  className="w-full rounded-xl border border-slate-800 bg-slate-950 p-4 font-mono text-xs leading-5 text-slate-100"
                />
                {Array.isArray(question.visible_tests) && question.visible_tests.length > 0 && (
                  <div className="space-y-2">
                    <p className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Sample tests</p>
                    {question.visible_tests.map((test, index) => (
                      <div key={index} className="rounded-xl border border-slate-200 p-3 text-xs">
                        <p><span className="font-bold">Input:</span> <code>{test.input || '(none)'}</code></p>
                        <p><span className="font-bold">Expected output:</span> <code>{test.expected_output}</code></p>
                      </div>
                    ))}
                  </div>
                )}
              </div>
            ) : (
              <textarea disabled={locked} value={selected[0] || ''} onChange={(event) => setLocalDraft(itemAnswerKey(question), [event.target.value])} onBlur={(event) => save([event.target.value])} rows={5} className="mt-5 w-full rounded-xl border border-slate-200 p-3 text-sm" />
            )}
          </div>
          <div className="flex flex-col gap-3 border-t border-slate-100 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
            <button onClick={() => setCurrent((value) => Math.max(0, value - 1))} disabled={current === 0} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold disabled:opacity-30">Previous</button>
            <button onClick={() => setCurrent((value) => Math.min(questions.length - 1, value + 1))} className="rounded-xl bg-mint-500 px-4 py-2.5 text-xs font-bold text-white">Next</button>
          </div>
        </Panel>
      </div>
      {confirm && (
        <div className="fixed inset-0 z-50 grid place-items-center bg-slate-950/25 p-5 backdrop-blur-[2px]">
          <div className="w-full max-w-sm rounded-3xl bg-white p-6 shadow-2xl">
            <h2 className="text-xl font-bold text-ink-950">Submit exam?</h2>
            <p className="mt-1.5 text-sm text-slate-500">Saved answers remain immutable in attempt history. This cannot be undone.</p>

            <div className="mt-5 grid grid-cols-3 gap-2 rounded-2xl bg-slate-50 p-3 text-center">
              <div>
                <p className="text-lg font-extrabold text-teal-700">{summary.answered}</p>
                <p className="text-[10px] font-bold uppercase tracking-wide text-slate-400">Answered</p>
              </div>
              <div>
                <p className={`text-lg font-extrabold ${summary.unanswered > 0 ? 'text-amber-600' : 'text-slate-300'}`}>{summary.unanswered}</p>
                <p className="text-[10px] font-bold uppercase tracking-wide text-slate-400">Unanswered</p>
              </div>
              <div>
                <p className="text-lg font-extrabold text-slate-600">{summary.flagged}</p>
                <p className="text-[10px] font-bold uppercase tracking-wide text-slate-400">Flagged</p>
              </div>
            </div>

            {summary.unanswered > 0 && (
              <div className="mt-4 flex items-start gap-2 rounded-xl bg-amber-50 p-3 text-xs font-semibold text-amber-800">
                <AlertTriangle size={15} className="mt-0.5 shrink-0" />
                <span>{summary.unanswered} question{summary.unanswered === 1 ? '' : 's'} left unanswered will be scored as incorrect.</span>
              </div>
            )}

            <div className="mt-6 flex gap-3">
              <button onClick={() => setConfirm(false)} className="flex-1 rounded-xl border border-slate-200 px-4 py-3 text-xs font-bold text-slate-700 hover:bg-slate-50">Continue exam</button>
              <button onClick={submit} className="flex-1 rounded-xl bg-rose-600 px-4 py-3 text-xs font-bold text-white shadow-md shadow-rose-900/20 hover:bg-rose-500">Submit exam</button>
            </div>
          </div>
        </div>
      )}
      {violationModal && (
        <div className="fixed inset-0 z-50 grid place-items-center bg-slate-950/25 p-5 backdrop-blur-[2px]">
          <div className="w-full max-w-sm rounded-3xl bg-white p-6 text-center shadow-2xl">
            <div className="mx-auto grid h-12 w-12 place-items-center rounded-full bg-rose-100 text-rose-600">
              <AlertTriangle size={22} />
            </div>
            <h2 className="mt-4 text-xl font-bold text-ink-950">{violationModal.title}</h2>
            <p className="mt-2 text-sm text-slate-600">{violationModal.message}</p>
            {violationModal.shouldAutoSubmit ? (
              <p className="mt-6 flex items-center justify-center gap-2 text-xs font-bold text-rose-600">
                <Loader2 size={14} className="animate-spin" />Submitting…
              </p>
            ) : (
              <button onClick={() => setViolationModal(null)} className="mt-6 w-full rounded-xl bg-ink-900 px-4 py-3 text-xs font-bold text-white">
                I understand
              </button>
            )}
          </div>
        </div>
      )}
    </div>
  )
}
