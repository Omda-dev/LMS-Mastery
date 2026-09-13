// Pure, testable logic extracted from ExamPlayer.jsx (Phase 1: Student Exam
// Player reliability). Nothing here makes a network call or touches React
// state directly — that keeps the timer formatting, the stale-answer merge
// rule, and the submit-summary counts independently verifiable, matching
// this project's existing domain/*.js convention (see domain/assessment.js).

/**
 * Root cause of the reported `05:53.63236999999998` timer display: the
 * backend's `remaining_seconds` (AttemptResource) is computed via Carbon 3's
 * `diffInSeconds()`, which returns a float in this Carbon major version
 * (a documented Carbon 2->3 behaviour change) — unlike Carbon 2, which
 * always returned an integer. This formatter is defensive regardless of
 * where a fractional value originates (that backend float, a future
 * regression, or any other caller): it floors before ever splitting into
 * hours/minutes/seconds, so no code path can reintroduce a decimal.
 *
 * @param {number|null|undefined} totalSeconds
 * @returns {string} 'Untimed', 'MM:SS', or 'HH:MM:SS' (once >= 1 hour)
 */
export function formatDuration(totalSeconds) {
  if (totalSeconds == null || !Number.isFinite(totalSeconds)) return 'Untimed'

  const safeSeconds = Math.max(0, Math.floor(totalSeconds))
  const hours = Math.floor(safeSeconds / 3600)
  const minutes = Math.floor((safeSeconds % 3600) / 60)
  const seconds = safeSeconds % 60
  const pad = (value) => String(value).padStart(2, '0')

  return hours > 0 ? `${pad(hours)}:${pad(minutes)}:${pad(seconds)}` : `${pad(minutes)}:${pad(seconds)}`
}

/** Warning threshold: under 5 minutes remaining. */
export function isTimeCritical(totalSeconds) {
  return Number.isFinite(totalSeconds) && totalSeconds >= 0 && totalSeconds < 300
}

/**
 * The periodic 15s poll (and any other full-attempt refetch) must never let
 * server data clobber a local answer the student is still editing, whose
 * save is in flight, or whose last save attempt failed — `dirtyKeys` is the
 * set of question keys currently in exactly one of those three states. Any
 * key NOT in `dirtyKeys` is safe to resync from the server (the normal
 * case: nothing local is unconfirmed, so the server's value — usually
 * identical — is authoritative).
 *
 * @param {Record<string, string[]>} localAnswers
 * @param {Record<string, string[]>} serverAnswers
 * @param {Set<string>} dirtyKeys
 * @returns {Record<string, string[]>} a new merged map (never mutates inputs)
 */
export function mergeServerAnswers(localAnswers, serverAnswers, dirtyKeys) {
  const merged = { ...localAnswers }
  for (const key of Object.keys(serverAnswers || {})) {
    if (dirtyKeys?.has(key)) continue
    merged[key] = serverAnswers[key]
  }
  return merged
}

/**
 * @param {string[]} questionKeys every question's itemAnswerKey(), in order
 * @param {Record<string, string[]>} answers
 * @param {Iterable<string>} flaggedKeys
 */
export function computeSubmitSummary(questionKeys, answers, flaggedKeys) {
  const keys = Array.isArray(questionKeys) ? questionKeys : []
  const flaggedSet = flaggedKeys instanceof Set ? flaggedKeys : new Set(flaggedKeys || [])
  const total = keys.length
  const answered = keys.filter((key) => (answers?.[key] || []).length > 0).length
  const flagged = keys.filter((key) => flaggedSet.has(key)).length

  return { total, answered, unanswered: total - answered, flagged }
}

/**
 * Post-submission exit flow: a server-confirmed terminal state — reached
 * both right after a successful submitAttempt() call and when reopening an
 * attempt that was already submitted (e.g. a page reload, or auto-submit on
 * expiry). ExamPlayer renders its dedicated "submitted" screen — with the
 * always-present Back to Assessments button, the timer, and the Submit Exam
 * button all absent rather than merely disabled — exactly when this is true.
 *
 * @param {string} state normalized attempt state (attemptState(attempt))
 */
export function isSubmittedState(state) {
  return state === 'submitted' || state === 'auto_submitted'
}

/**
 * The View Results button must only ever appear once this specific
 * attempt's result has actually been released — never a button that looks
 * actionable but leads nowhere useful.
 *
 * @param {{ released_at?: string|null }} attempt
 */
export function shouldShowResultsButton(attempt) {
  return Boolean(attempt?.released_at)
}
