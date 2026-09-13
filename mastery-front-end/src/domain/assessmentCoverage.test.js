import { describe, expect, it } from 'vitest'
import { combinedGapRows, computePoolCoverage, describeAssemblyFailure, resolveReadinessState } from './assessmentCoverage'

const blueprint = {
  total_marks: 20,
  rows: [
    { topic_id: 1, topic_name: 'Module 1 Generative AI Overview', easy_count: 2, medium_count: 0, hard_count: 0 },
  ],
  type_counts: [
    { question_type: 'single_choice', item_count: 2 },
    { question_type: 'multiple_response', item_count: 1 },
  ],
}

describe('computePoolCoverage', () => {
  it('returns null when there is no saved blueprint (or it has no rows)', () => {
    expect(computePoolCoverage(null, [])).toBeNull()
    expect(computePoolCoverage({ rows: [] }, [])).toBeNull()
  })

  it('reports full coverage and totalCovered when the approved pool satisfies every requirement', () => {
    const readiness = [
      { topic_id: 1, topic_name: 'Module 1 Generative AI Overview', difficulty: 'easy', question_type: 'single_choice', approved_count: 2 },
      { topic_id: 1, topic_name: 'Module 1 Generative AI Overview', difficulty: 'easy', question_type: 'multiple_response', approved_count: 1 },
    ]
    const coverage = computePoolCoverage(blueprint, readiness)
    expect(coverage.covered).toBe(true)
    expect(coverage.gapCount).toBe(0)
    expect(coverage.totalRequested).toBe(2)
    expect(coverage.totalCovered).toBe(2)
  })

  it('flags a per-type shortage independently of topic/difficulty coverage', () => {
    // Enough approved questions overall for the topic/difficulty slot (2 easy
    // in this topic), but only single_choice ones — multiple_response is
    // short by 1 against the blueprint's type_counts requirement.
    const readiness = [
      { topic_id: 1, topic_name: 'Module 1 Generative AI Overview', difficulty: 'easy', question_type: 'single_choice', approved_count: 2 },
    ]
    const coverage = computePoolCoverage(blueprint, readiness)
    expect(coverage.covered).toBe(false)
    expect(coverage.typeGaps).toEqual([
      { questionType: 'multiple_response', requested: 1, available: 0, missing: 1 },
    ])
    expect(coverage.topicDifficultyGaps).toEqual([])
  })
})

describe('combinedGapRows', () => {
  it('is empty for null/fully-covered coverage', () => {
    expect(combinedGapRows(null)).toEqual([])
    expect(combinedGapRows({ topicDifficultyGaps: [], typeGaps: [] })).toEqual([])
  })

  it('normalizes topic/difficulty gaps and type gaps into one uniform row shape', () => {
    const coverage = {
      topicDifficultyGaps: [{ topicId: 1, topicName: 'Module 1', difficulty: 'easy', requested: 2, available: 1, missing: 1 }],
      typeGaps: [{ questionType: 'multiple_response', requested: 1, available: 0, missing: 1 }],
    }
    const rows = combinedGapRows(coverage)
    expect(rows).toHaveLength(2)
    expect(rows[0]).toMatchObject({ kind: 'topic_difficulty', topicName: 'Module 1', difficulty: 'easy', questionType: null, missing: 1 })
    expect(rows[1]).toMatchObject({ kind: 'question_type', questionType: 'multiple_response', topicName: null, difficulty: null, missing: 1 })
  })
})

describe('resolveReadinessState', () => {
  it('reports "No blueprint saved" when there is none', () => {
    expect(resolveReadinessState(null, { hasBlueprint: false })).toMatchObject({ ready: false, blocked: true, label: 'No blueprint saved' })
  })

  it('reports "Blueprint has no rows yet" when a blueprint exists but coverage is null', () => {
    expect(resolveReadinessState(null, { hasBlueprint: true })).toMatchObject({ ready: false, blocked: true, label: 'Blueprint has no rows yet' })
  })

  it('reports "Ready to assemble" when there are zero gaps', () => {
    expect(resolveReadinessState({ gapCount: 0 }, { hasBlueprint: true })).toEqual({ ready: true, blocked: false, issueCount: 0, label: 'Ready to assemble' })
  })

  it('reports the exact issue count otherwise, singular vs plural', () => {
    expect(resolveReadinessState({ gapCount: 1 }, { hasBlueprint: true }).label).toBe('1 issue to fix')
    expect(resolveReadinessState({ gapCount: 3 }, { hasBlueprint: true }).label).toBe('3 issues to fix')
  })
})

describe('describeAssemblyFailure', () => {
  it('passes through an incomplete_blueprint reason untouched', () => {
    const result = describeAssemblyFailure(null, { reason: 'incomplete_blueprint', requirements: ['blueprint total marks missing'] })
    expect(result).toEqual({ kind: 'incomplete_blueprint', requirements: ['blueprint total marks missing'] })
  })

  it('passes through a forms_in_use reason untouched', () => {
    const result = describeAssemblyFailure(null, { reason: 'forms_in_use', message: 'locked' })
    expect(result).toEqual({ kind: 'forms_in_use', message: 'locked' })
  })

  // This is the regression test for the reported bug: the backend's
  // combinatorial-exhaustion fallback can name an arbitrary, wrong type
  // (here: 'single_choice', simulating DeterministicAssemblyService's
  // `array_key_first($quotas)` guess) while the real, reproducible coverage
  // computation shows the actual shortage is 'multiple_response'. The two
  // must never disagree — describeAssemblyFailure must always prefer the
  // real coverage rows over the backend's unreliable guess.
  it('prefers the real coverage gap rows over a mismatched backend guess (Single Choice vs Multiple Response bug)', () => {
    const coverage = {
      topicDifficultyGaps: [],
      typeGaps: [{ questionType: 'multiple_response', requested: 1, available: 0, missing: 1 }],
    }
    const backendGuess = { topic: 'Module 1 Generative AI Overview', difficulty: 'easy', type: 'single_choice', missing: 1 }
    const result = describeAssemblyFailure(coverage, backendGuess)
    expect(result.kind).toBe('pool_gap')
    expect(result.rows).toHaveLength(1)
    expect(result.rows[0].questionType).toBe('multiple_response')
    expect(JSON.stringify(result)).not.toContain('single_choice')
  })

  it('falls back to an honest, non-specific combinatorial_exhaustion result when coverage shows no known gap', () => {
    const coverage = { topicDifficultyGaps: [], typeGaps: [] }
    const backendGuess = { topic: 'any', difficulty: 'any', type: 'single_choice', missing: 1 }
    const result = describeAssemblyFailure(coverage, backendGuess)
    expect(result).toEqual({ kind: 'combinatorial_exhaustion' })
  })

  it('treats a null coverage (no saved blueprint) the same as no known gap', () => {
    expect(describeAssemblyFailure(null, { topic: 'any', difficulty: 'any', type: 'single_choice', missing: 1 })).toEqual({ kind: 'combinatorial_exhaustion' })
  })
})
