import { describe, expect, it } from 'vitest'
import { computeSubmitSummary, formatDuration, isSubmittedState, isTimeCritical, mergeServerAnswers, shouldShowResultsButton } from './examPlayer'

describe('formatDuration', () => {
  it('formats whole seconds as MM:SS', () => {
    expect(formatDuration(353)).toBe('05:53')
    expect(formatDuration(0)).toBe('00:00')
    expect(formatDuration(59)).toBe('00:59')
    expect(formatDuration(60)).toBe('01:00')
  })

  it('floors a fractional value instead of ever showing a decimal', () => {
    // The exact real-world value reported: Carbon 3's diffInSeconds()
    // returns a float, e.g. 353.63236999999998.
    expect(formatDuration(353.63236999999998)).toBe('05:53')
    expect(formatDuration(59.999)).toBe('00:59')
  })

  it('switches to HH:MM:SS once an hour or more remains', () => {
    expect(formatDuration(3600)).toBe('01:00:00')
    expect(formatDuration(3661.9)).toBe('01:01:01')
  })

  it('never goes negative', () => {
    expect(formatDuration(-5)).toBe('00:00')
  })

  it('returns "Untimed" for null/undefined/non-finite input', () => {
    expect(formatDuration(null)).toBe('Untimed')
    expect(formatDuration(undefined)).toBe('Untimed')
    expect(formatDuration(NaN)).toBe('Untimed')
    expect(formatDuration(Infinity)).toBe('Untimed')
  })
})

describe('isTimeCritical', () => {
  it('is true only under 5 minutes (300s) remaining', () => {
    expect(isTimeCritical(299)).toBe(true)
    expect(isTimeCritical(0)).toBe(true)
    expect(isTimeCritical(300)).toBe(false)
    expect(isTimeCritical(301)).toBe(false)
  })

  it('is false for null/negative/non-finite input', () => {
    expect(isTimeCritical(null)).toBe(false)
    expect(isTimeCritical(undefined)).toBe(false)
    expect(isTimeCritical(NaN)).toBe(false)
    expect(isTimeCritical(-1)).toBe(false)
  })
})

describe('mergeServerAnswers — stale/out-of-order protection', () => {
  it('takes the server value for a key with no pending local edit', () => {
    const merged = mergeServerAnswers({ q1: ['A'] }, { q1: ['B'] }, new Set())
    expect(merged.q1).toEqual(['B'])
  })

  it('keeps the local (newer) value for a dirty key even if the server disagrees', () => {
    // Simulates: student changed q1 after the last confirmed save (or a
    // save is in flight / failed) — the periodic poll must not overwrite it.
    const merged = mergeServerAnswers({ q1: ['newer-local-value'] }, { q1: ['stale-server-value'] }, new Set(['q1']))
    expect(merged.q1).toEqual(['newer-local-value'])
  })

  it('merges independently per key — one dirty key never affects another', () => {
    const local = { q1: ['local-1'], q2: ['local-2'] }
    const server = { q1: ['server-1'], q2: ['server-2'] }
    const merged = mergeServerAnswers(local, server, new Set(['q1']))
    expect(merged).toEqual({ q1: ['local-1'], q2: ['server-2'] })
  })

  it('preserves a local-only key the server does not know about yet', () => {
    const merged = mergeServerAnswers({ q1: ['A'] }, {}, new Set())
    expect(merged.q1).toEqual(['A'])
  })

  it('never mutates its inputs', () => {
    const local = { q1: ['A'] }
    const server = { q1: ['B'] }
    mergeServerAnswers(local, server, new Set())
    expect(local.q1).toEqual(['A'])
  })
})

describe('computeSubmitSummary', () => {
  it('counts answered, unanswered, and flagged independently', () => {
    const keys = ['q1', 'q2', 'q3', 'q4']
    const answers = { q1: ['A'], q2: [], q3: ['B'] }
    const flagged = new Set(['q2', 'q4'])

    expect(computeSubmitSummary(keys, answers, flagged)).toEqual({
      total: 4,
      answered: 2,
      unanswered: 2,
      flagged: 2,
    })
  })

  it('treats a missing answer entry the same as an empty one', () => {
    expect(computeSubmitSummary(['q1'], {}, [])).toEqual({ total: 1, answered: 0, unanswered: 1, flagged: 0 })
  })

  it('accepts a plain array for flaggedKeys, not only a Set', () => {
    expect(computeSubmitSummary(['q1'], { q1: ['A'] }, ['q1']).flagged).toBe(1)
  })
})

// Post-submission exit flow regression: successful submit -> submitted
// state -> the dedicated submitted screen (with its always-present Back to
// Assessments button) is the one ExamPlayer renders. No React
// Testing Library / component render harness exists in this project yet —
// this is the same "extract the pure decision, test that" approach the rest
// of this file already uses, covering the exact condition ExamPlayer's
// `if (isSubmittedState(state))` branch gates on.
describe('isSubmittedState — post-submission exit flow', () => {
  it('is true for both a manual and an auto (expiry) submission', () => {
    expect(isSubmittedState('submitted')).toBe(true)
    expect(isSubmittedState('auto_submitted')).toBe(true)
  })

  it('is false for every open/in-progress state, so the question UI still renders normally', () => {
    expect(isSubmittedState('in_progress')).toBe(false)
    expect(isSubmittedState('active')).toBe(false)
    expect(isSubmittedState('')).toBe(false)
    expect(isSubmittedState(undefined)).toBe(false)
  })

  // ExamPlayer's submitted branch renders "Back to Assessments" and the
  // "Exam submitted successfully" confirmation unconditionally, gated only
  // on this single boolean — so proving the state maps to `true` right
  // after a successful submit (the exact data shape submitAttempt()
  // resolves with) is the regression guard for "the CTA is visible".
  it('a freshly-submitted attempt (the shape submitAttempt() resolves with) is recognized immediately', () => {
    const submittedAttempt = { state: 'submitted', submitted_at: '2026-01-01T00:00:00Z', released_at: null }
    expect(isSubmittedState(submittedAttempt.state)).toBe(true)
  })
})

describe('shouldShowResultsButton', () => {
  it('is false immediately after submission, before results are released', () => {
    expect(shouldShowResultsButton({ state: 'submitted', released_at: null })).toBe(false)
  })

  it('is true once the attempt carries a released_at timestamp', () => {
    expect(shouldShowResultsButton({ state: 'submitted', released_at: '2026-01-02T00:00:00Z' })).toBe(true)
  })

  it('is false for a missing/undefined attempt rather than throwing', () => {
    expect(shouldShowResultsButton(undefined)).toBe(false)
    expect(shouldShowResultsButton({})).toBe(false)
  })
})
