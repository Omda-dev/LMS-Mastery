// Pure, testable logic for Student Exam/Quiz Anti-Cheating Lock Mode V1 —
// extracted from ExamPlayer.jsx following this project's existing
// domain/*.js convention (see domain/examPlayer.js). Nothing here touches
// the DOM, the Fullscreen API, or fires a network request: event listener
// wiring, requestFullscreen(), and recordAttemptViolation() all stay in
// ExamPlayer.jsx, which calls into these pure functions for the decisions.

import { ASSESSMENT_TYPE, isGradedAssessmentType } from './assessment'

/** Hardcoded V1 threshold — see the completed audit: an assessment/system
 * setting is not justified without proven per-assessment demand yet. */
export const MAX_VIOLATIONS = 3

/** One event type per distinct physical action the audit approved recording. */
export const VIOLATION_TYPE = Object.freeze({
  TAB_HIDDEN: 'tab_hidden',
  FULLSCREEN_EXIT: 'fullscreen_exit',
  WINDOW_BLUR: 'window_blur',
  NAVIGATION_ATTEMPT: 'navigation_attempt',
})

// Alt+Tab (and similar) commonly fires window `blur` and
// `visibilitychange`(hidden) for the SAME physical action, in either order
// depending on the browser — these two types are the only pair ever merged
// into one violation. fullscreen_exit and navigation_attempt are always
// genuinely distinct actions and are never merged with anything else.
const MUTUALLY_EXCLUSIVE_LEAVE_TYPES = new Set([VIOLATION_TYPE.TAB_HIDDEN, VIOLATION_TYPE.WINDOW_BLUR])

/** Default dedup window: one Alt+Tab's blur + hidden pair normally lands
 * well under this. Not evidence for a different value, so kept at the
 * requested ~300ms. */
export const DEDUP_WINDOW_MS = 300

/**
 * Graded assessment types that should activate lock mode — deliberately the
 * SAME set domain/assessment.js's isGradedAssessmentType() already defines
 * (session_quiz, course_exam, diploma_final_exam), so this never drifts out
 * of sync by hand. practice_quiz is explicitly excluded — it is not part of
 * that graded set at all, but is called out here by name so the exclusion
 * is obvious at a glance rather than merely implicit.
 *
 * @param {string} assessmentType
 */
export function shouldUseLockMode(assessmentType) {
  if (assessmentType === ASSESSMENT_TYPE.PRACTICE_QUIZ) return false
  return isGradedAssessmentType(assessmentType)
}

const SIGNAL_TO_TYPE = {
  hidden: VIOLATION_TYPE.TAB_HIDDEN,
  blur: VIOLATION_TYPE.WINDOW_BLUR,
  fullscreen_exit: VIOLATION_TYPE.FULLSCREEN_EXIT,
  navigation_attempt: VIOLATION_TYPE.NAVIGATION_ATTEMPT,
}

/**
 * The dedup state machine. Call once per raw browser signal; it decides
 * whether that signal should become a recorded violation, and returns the
 * new `previous` state to keep for the next call. Never mutates its inputs.
 *
 * @param {'hidden'|'blur'|'fullscreen_exit'|'navigation_attempt'} signal
 * @param {{documentHidden?: boolean, previous?: {type: string, at: number}|null, now?: number, debounceMs?: number}} context
 * @returns {{record: boolean, type: string|null, next: {type: string, at: number}|null}}
 */
export function decideViolationSignal(signal, context = {}) {
  const { documentHidden = false, previous = null, now = Date.now(), debounceMs = DEDUP_WINDOW_MS } = context
  const type = SIGNAL_TO_TYPE[signal]
  if (!type) return { record: false, type: null, next: previous }

  // The page is already known hidden — a blur firing here is the SAME
  // leave action visibilitychange already will (or just did) represent.
  if (type === VIOLATION_TYPE.WINDOW_BLUR && documentHidden) {
    return { record: false, type: null, next: previous }
  }

  const withinWindow = Boolean(previous) && now - previous.at < debounceMs
  const sameType = withinWindow && previous.type === type
  // Handles the reverse ordering too: if `blur` happened to fire first
  // (before `document.hidden` flipped) and got recorded, the `hidden`
  // event that follows a moment later must defer to it — and vice versa.
  const sameLeaveAction = withinWindow
    && MUTUALLY_EXCLUSIVE_LEAVE_TYPES.has(type)
    && MUTUALLY_EXCLUSIVE_LEAVE_TYPES.has(previous.type)

  if (sameType || sameLeaveAction) {
    return { record: false, type: null, next: previous }
  }

  return { record: true, type, next: { type, at: now } }
}

/**
 * Section 9 of the audit: unsupported/denied/rejected fullscreen must never
 * itself be treated as a violation (penalizing iPhone Safari and similar).
 * Only a genuine entered -> exited transition counts.
 */
export function shouldTreatFullscreenExitAsViolation(everEnteredFullscreen, isFullscreenNowActive) {
  return Boolean(everEnteredFullscreen) && !isFullscreenNowActive
}

/**
 * Turns a SERVER-CONFIRMED violation count into the exact UX the audit
 * specified (severity, title, message, whether to auto-submit). The caller
 * must never call this with an unconfirmed local count — see
 * AttemptController::violations(), the sole source of truth.
 *
 * @param {number} violationCount
 * @param {number} maxViolations
 */
export function describeViolationState(violationCount, maxViolations = MAX_VIOLATIONS) {
  const count = Math.max(0, Number(violationCount) || 0)
  const shouldAutoSubmit = count >= maxViolations

  if (shouldAutoSubmit) {
    return {
      severity: 'auto_submit',
      title: 'Violation limit reached',
      message: 'Your exam is being submitted.',
      shouldAutoSubmit: true,
    }
  }

  if (count <= 0) {
    return { severity: 'none', title: '', message: '', shouldAutoSubmit: false }
  }

  const remaining = maxViolations - count

  if (count >= maxViolations - 1) {
    return {
      severity: 'final_warning',
      title: 'Final Warning',
      message: 'You left the exam environment again. One more violation will automatically submit your exam.',
      shouldAutoSubmit: false,
    }
  }

  return {
    severity: 'warning',
    title: 'Warning',
    message: `You left the exam window. This has been recorded. ${remaining} violation${remaining === 1 ? '' : 's'} remain before automatic submission.`,
    shouldAutoSubmit: false,
  }
}

/**
 * Modal-stacking bug fix: the decision PortalLayout's logout-trigger makes
 * BEFORE ever opening the generic "Log out of Mastery?" confirmation modal
 * — not after, which is what let that modal render on top of ExamPlayer's
 * own gate/warning/auto-submit modal in the first place. Pure and
 * DOM-free: PortalLayout calls this once per click and acts on exactly one
 * of the two resulting flags, so one click can never produce more than one
 * navigation_attempt report and never opens both modal systems at once.
 *
 * @param {boolean} isExamLocked current value from ExamLockContext's
 *   isExamLocked() — the SAME ref-backed source App.jsx's own
 *   handleNavigate/onPopState/handleLogout guards already read.
 * @returns {{openLogoutConfirmation: boolean, reportNavigationAttempt: boolean}}
 */
export function resolveLogoutIntent(isExamLocked) {
  if (isExamLocked) {
    return { openLogoutConfirmation: false, reportNavigationAttempt: true }
  }
  return { openLogoutConfirmation: true, reportNavigationAttempt: false }
}
