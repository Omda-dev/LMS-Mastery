import { describe, expect, it } from 'vitest'
import { isGenerationAccepted, mergeUpdatedQuestion, resolveAcceptanceState } from './generationAcceptance'

describe('isGenerationAccepted', () => {
  it('is true only once the canonical question itself is in_review', () => {
    expect(isGenerationAccepted({ status: 'in_review' })).toBe(true)
    expect(isGenerationAccepted({ status: 'draft' })).toBe(false)
    expect(isGenerationAccepted({ status: 'approved' })).toBe(false)
    expect(isGenerationAccepted(undefined)).toBe(false)
  })
})

describe('resolveAcceptanceState', () => {
  it('reports accepted once the server confirms in_review, regardless of stale local state', () => {
    const state = resolveAcceptanceState({ status: 'in_review' }, { status: 'accepting' })
    expect(state).toEqual({ accepted: true, busy: false, error: null, label: 'Accepted — In review' })
  })

  it('reports busy while a request is in flight for a still-draft question', () => {
    const state = resolveAcceptanceState({ status: 'draft' }, { status: 'accepting' })
    expect(state.accepted).toBe(false)
    expect(state.busy).toBe(true)
    expect(state.label).toBe('Approving…')
  })

  it('surfaces a per-item error without implying acceptance', () => {
    const state = resolveAcceptanceState({ status: 'draft' }, { status: 'error', error: 'Network error' })
    expect(state).toEqual({ accepted: false, busy: false, error: 'Network error', label: 'Approve' })
  })

  it('defaults to idle/Approve for a fresh draft with no local state yet', () => {
    expect(resolveAcceptanceState({ status: 'draft' })).toEqual({ accepted: false, busy: false, error: null, label: 'Approve' })
  })
})

describe('mergeUpdatedQuestion', () => {
  const batch = [
    { id: 'q1', text: 'One', status: 'draft' },
    { id: 'q2', text: 'Two', status: 'draft' },
    { id: 'q3', text: 'Three', status: 'draft' },
  ]

  it('updates only the matching entry, leaving every other card untouched (same reference)', () => {
    const updated = mergeUpdatedQuestion(batch, { id: 'q2', text: 'Two — edited', status: 'draft' })
    expect(updated[0]).toBe(batch[0])
    expect(updated[2]).toBe(batch[2])
    expect(updated[1]).not.toBe(batch[1])
    expect(updated[1].text).toBe('Two — edited')
  })

  it('reflects an acceptance status change for exactly one card', () => {
    const updated = mergeUpdatedQuestion(batch, { id: 'q1', status: 'in_review' })
    expect(updated[0].status).toBe('in_review')
    expect(updated[1].status).toBe('draft')
    expect(updated[2].status).toBe('draft')
  })

  it('preserves the original ai_question_id when the update response omits it (QuestionResource never includes it)', () => {
    const withAiId = [{ id: 'q1', ai_question_id: 'qb-abc', text: 'One', status: 'draft' }]
    const updated = mergeUpdatedQuestion(withAiId, { id: 'q1', text: 'One — edited', status: 'draft' })
    expect(updated[0].ai_question_id).toBe('qb-abc')
  })

  it('is a no-op when the update has no id', () => {
    expect(mergeUpdatedQuestion(batch, {})).toBe(batch)
  })
})
