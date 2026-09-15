import { describe, expect, it } from 'vitest'
import {
  DEDUP_WINDOW_MS,
  MAX_VIOLATIONS,
  VIOLATION_TYPE,
  decideViolationSignal,
  describeViolationState,
  resolveLogoutIntent,
  shouldTreatFullscreenExitAsViolation,
  shouldUseLockMode,
} from './examLock'

describe('shouldUseLockMode', () => {
  it('locks graded assessment types', () => {
    expect(shouldUseLockMode('session_quiz')).toBe(true)
    expect(shouldUseLockMode('course_exam')).toBe(true)
    expect(shouldUseLockMode('diploma_final_exam')).toBe(true)
  })

  it('never locks practice_quiz', () => {
    expect(shouldUseLockMode('practice_quiz')).toBe(false)
  })

  it('does not broaden scope to diagnostic_placement, which is not graded', () => {
    expect(shouldUseLockMode('diagnostic_placement')).toBe(false)
  })

  it('treats an unknown/missing type as not lockable', () => {
    expect(shouldUseLockMode(undefined)).toBe(false)
    expect(shouldUseLockMode('')).toBe(false)
  })
})

describe('decideViolationSignal — dedup state machine', () => {
  it('records a plain tab_hidden signal with no prior state', () => {
    const result = decideViolationSignal('hidden', { documentHidden: true, previous: null, now: 1000 })
    expect(result.record).toBe(true)
    expect(result.type).toBe(VIOLATION_TYPE.TAB_HIDDEN)
    expect(result.next).toEqual({ type: VIOLATION_TYPE.TAB_HIDDEN, at: 1000 })
  })

  it('suppresses blur when the document is already hidden (blur is not the canonical event)', () => {
    const result = decideViolationSignal('blur', { documentHidden: true, previous: null, now: 1000 })
    expect(result.record).toBe(false)
    expect(result.type).toBeNull()
  })

  it('records blur on its own when the document is still visible', () => {
    const result = decideViolationSignal('blur', { documentHidden: false, previous: null, now: 1000 })
    expect(result.record).toBe(true)
    expect(result.type).toBe(VIOLATION_TYPE.WINDOW_BLUR)
  })

  it('one Alt+Tab (blur then hidden within the debounce window) becomes exactly one violation', () => {
    const first = decideViolationSignal('blur', { documentHidden: false, previous: null, now: 1000 })
    expect(first.record).toBe(true)

    // hidden fires 50ms later — same physical action, must be suppressed
    // even though blur (not hidden) was the one actually recorded.
    const second = decideViolationSignal('hidden', { documentHidden: true, previous: first.next, now: 1050 })
    expect(second.record).toBe(false)
    expect(second.next).toEqual(first.next)
  })

  it('the reverse order (hidden then blur) also collapses to one violation', () => {
    const first = decideViolationSignal('hidden', { documentHidden: true, previous: null, now: 1000 })
    expect(first.record).toBe(true)

    const second = decideViolationSignal('blur', { documentHidden: true, previous: first.next, now: 1010 })
    expect(second.record).toBe(false)
  })

    it('suppresses a duplicate same-type signal within the debounce window', () => {
    const first = decideViolationSignal('hidden', { documentHidden: true, previous: null, now: 1000 })
    const second = decideViolationSignal('hidden', { documentHidden: true, previous: first.next, now: 1000 + DEDUP_WINDOW_MS - 1 })
    expect(second.record).toBe(false)
  })

  it('allows a later, genuinely distinct leave event once outside the debounce window', () => {
    const first = decideViolationSignal('hidden', { documentHidden: true, previous: null, now: 1000 })
    const second = decideViolationSignal('hidden', { documentHidden: true, previous: first.next, now: 1000 + DEDUP_WINDOW_MS + 1 })
    expect(second.record).toBe(true)
  })

  it('keeps fullscreen_exit distinct from tab_hidden even within the same debounce window', () => {
    const first = decideViolationSignal('hidden', { documentHidden: true, previous: null, now: 1000 })
    const second = decideViolationSignal('fullscreen_exit', { documentHidden: true, previous: first.next, now: 1010 })
    expect(second.record).toBe(true)
    expect(second.type).toBe(VIOLATION_TYPE.FULLSCREEN_EXIT)
  })

  it('keeps navigation_attempt distinct from a recent tab_hidden', () => {
    const first = decideViolationSignal('hidden', { documentHidden: true, previous: null, now: 1000 })
    const second = decideViolationSignal('navigation_attempt', { documentHidden: true, previous: first.next, now: 1010 })
    expect(second.record).toBe(true)
    expect(second.type).toBe(VIOLATION_TYPE.NAVIGATION_ATTEMPT)
  })

  it('ignores an unrecognised signal safely', () => {
    const result = decideViolationSignal('something_else', { previous: null, now: 1000 })
    expect(result.record).toBe(false)
    expect(result.next).toBeNull()
  })
})

describe('shouldTreatFullscreenExitAsViolation', () => {
  it('never counts an exit if fullscreen was never successfully entered (unsupported/denied)', () => {
    expect(shouldTreatFullscreenExitAsViolation(false, false)).toBe(false)
  })

  it('counts an exit only after fullscreen was successfully entered and is now inactive', () => {
    expect(shouldTreatFullscreenExitAsViolation(true, false)).toBe(true)
  })

  it('does not count while still in fullscreen', () => {
    expect(shouldTreatFullscreenExitAsViolation(true, true)).toBe(false)
  })
})

describe('describeViolationState — always driven by the server-confirmed count', () => {
  it('returns no warning at zero violations', () => {
    expect(describeViolationState(0).severity).toBe('none')
  })

  it('first violation: a warning naming exactly how many remain', () => {
    const state = describeViolationState(1)
    expect(state.severity).toBe('warning')
    expect(state.title).toBe('Warning')
    expect(state.message).toContain('2 violations remain')
    expect(state.shouldAutoSubmit).toBe(false)
  })

  it('second violation: a final warning', () => {
    const state = describeViolationState(2)
    expect(state.severity).toBe('final_warning')
    expect(state.title).toBe('Final Warning')
    expect(state.shouldAutoSubmit).toBe(false)
  })

  it('third violation reaches the MAX_VIOLATIONS threshold and signals auto-submit', () => {
    const state = describeViolationState(MAX_VIOLATIONS)
    expect(state.severity).toBe('auto_submit')
    expect(state.shouldAutoSubmit).toBe(true)
  })

  it('a count beyond the threshold (e.g. a retried request) still signals auto-submit, never a crash', () => {
    const state = describeViolationState(MAX_VIOLATIONS + 5)
    expect(state.shouldAutoSubmit).toBe(true)
  })

  it('is driven purely by the count argument — the same count always produces the same state regardless of any local tracking', () => {
    expect(describeViolationState(2)).toEqual(describeViolationState(2))
  })
})

describe('resolveLogoutIntent — modal-stacking bug fix', () => {
  it('while locked: never opens the generic logout confirmation, only reports a navigation attempt', () => {
    const intent = resolveLogoutIntent(true)
    expect(intent.openLogoutConfirmation).toBe(false)
    expect(intent.reportNavigationAttempt).toBe(true)
  })

  it('while unlocked: opens the generic logout confirmation exactly as before, no violation reported', () => {
    const intent = resolveLogoutIntent(false)
    expect(intent.openLogoutConfirmation).toBe(true)
    expect(intent.reportNavigationAttempt).toBe(false)
  })

  it('never asks for both effects at once, for either lock state — one logout click can only ever take one path', () => {
    expect(resolveLogoutIntent(true).openLogoutConfirmation && resolveLogoutIntent(true).reportNavigationAttempt).toBe(false)
    expect(resolveLogoutIntent(false).openLogoutConfirmation && resolveLogoutIntent(false).reportNavigationAttempt).toBe(false)
  })

  it('reacts only to the current lock value — once lock clears, the very next call returns to normal logout behavior', () => {
    const whileLocked = resolveLogoutIntent(true)
    const afterUnlock = resolveLogoutIntent(false)
    expect(whileLocked.openLogoutConfirmation).toBe(false)
    expect(afterUnlock.openLogoutConfirmation).toBe(true)
  })
})
