import { describe, expect, it } from 'vitest'
import { attemptsExhaustedHelperText, resolveAssessmentRowState } from './assessment'

// Student-assessment UX fix: the generic page-level banner "The configured
// attempt limit has been reached." only ever appeared after a failed start
// request. These tests prove the per-row decision the page now makes
// BEFORE the student ever clicks Start, from the exact server-derived
// fields Student\AssessmentController/AssessmentResource expose.
describe('resolveAssessmentRowState', () => {
  it('A: an active attempt always resumes, regardless of any other field', () => {
    const state = resolveAssessmentRowState({
      active_attempt_id: 'attempt-1',
      attempt_limit_reached: true, // even if also exhausted — resuming still wins
      availability_status: 'closed',
    })
    expect(state).toEqual({ status: 'active', ctaLabel: 'Resume exam', ctaActionable: true, showViewResult: false })
  })

  it('B: an exhausted attempt limit is never actionable and shows the exact badge label', () => {
    const state = resolveAssessmentRowState({
      active_attempt_id: null,
      attempt_limit_reached: true,
      has_released_result: false,
    })
    expect(state.status).toBe('limit_reached')
    expect(state.ctaLabel).toBe('Attempt limit reached')
    expect(state.ctaActionable).toBe(false)
    expect(state.showViewResult).toBe(false)
  })

  it('B: offers View result once the exhausted attempt\'s result is released', () => {
    const state = resolveAssessmentRowState({
      attempt_limit_reached: true,
      has_released_result: true,
    })
    expect(state.showViewResult).toBe(true)
  })

  it('C: an upcoming assessment is never actionable', () => {
    const state = resolveAssessmentRowState({ availability_status: 'upcoming' })
    expect(state.status).toBe('upcoming')
    expect(state.ctaActionable).toBe(false)
  })

  it('C: a closed assessment (window passed, limit not exhausted) is never actionable', () => {
    const state = resolveAssessmentRowState({ availability_status: 'closed', attempt_limit_reached: false })
    expect(state.status).toBe('closed')
    expect(state.ctaActionable).toBe(false)
  })

  it('D: available with attempts remaining shows the normal Start exam CTA', () => {
    const state = resolveAssessmentRowState({
      active_attempt_id: null,
      attempt_limit_reached: false,
      availability_status: 'available',
    })
    expect(state).toEqual({ status: 'available', ctaLabel: 'Start exam', ctaActionable: true, showViewResult: false })
  })

  it('defaults to available for a bare/legacy item with none of the new fields', () => {
    expect(resolveAssessmentRowState({}).status).toBe('available')
    expect(resolveAssessmentRowState(undefined).status).toBe('available')
  })
})

describe('attemptsExhaustedHelperText', () => {
  it('formats the exact requested wording', () => {
    expect(attemptsExhaustedHelperText({ attempts_used: 2, attempt_limit: 2 })).toBe('You have used all 2 of 2 attempts.')
  })

  it('returns null when the backend never computed these fields, rather than a misleading "0 of null"', () => {
    expect(attemptsExhaustedHelperText({})).toBeNull()
    expect(attemptsExhaustedHelperText({ attempts_used: 1 })).toBeNull()
  })
})
