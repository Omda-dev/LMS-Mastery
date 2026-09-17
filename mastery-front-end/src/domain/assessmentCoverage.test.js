import { describe, expect, it } from 'vitest'
import {
  BLUEPRINT_REQUIREMENT_MESSAGES,
  blueprintItemsLabel,
  combinedGapRows,
  computePoolCoverage,
  coverageBreakdownLabel,
  describeAssemblyFailure,
  describeAwaitingReview,
  describeBlueprintRequirement,
  describeCombinatorialExhaustionMessage,
  describeGapRow,
  formatCoverageDiagnostic,
  resolveReadinessState,
} from './assessmentCoverage'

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
      { questionType: 'multiple_response', requested: 1, available: 0, missing: 1, awaitingReview: { draft: 0, inReview: 0 } },
    ])
    expect(coverage.topicDifficultyGaps).toEqual([])
  })

  it('caps available questions per type by topic difficulty slot capacity', () => {
    const singleSlotBlueprint = {
      total_marks: 10,
      rows: [
        { topic_id: 1, topic_name: 'Module 1', easy_count: 0, medium_count: 0, hard_count: 1 },
      ],
      type_counts: [
        { question_type: 'true_false', item_count: 2 },
      ],
    }
    const readiness = [
      { topic_id: 1, topic_name: 'Module 1', difficulty: 'hard', question_type: 'true_false', approved_count: 2 },
    ]
    const coverage = computePoolCoverage(singleSlotBlueprint, readiness)
    expect(coverage.covered).toBe(false)
    expect(coverage.typeGaps).toEqual([
      { questionType: 'true_false', requested: 2, available: 1, missing: 1, awaitingReview: { draft: 0, inReview: 0 } },
    ])
  })
})

describe('Assessment Builder coverage labels', () => {
  it('labels the configured blueprint total without implying an AI request', () => {
    expect(blueprintItemsLabel(7)).toBe('Blueprint items: 7')
  })

  it('describes diagnostic gaps as coverage breakdown rows, not missing questions', () => {
    expect(coverageBreakdownLabel({ covered: false, gapCount: 7 }))
      .toBe('7 shortage rows across coverage dimensions')
  })

  it('keeps the approved-pool message once every diagnostic row is covered', () => {
    expect(coverageBreakdownLabel({ covered: true, gapCount: 0 }))
      .toBe('Approved pool covers every blueprint requirement')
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
  it('passes through an incomplete_blueprint reason untouched, plus a human-sentence mapping', () => {
    // Form Assembly readiness/helper-text feature: `requirements` (the raw
    // BlueprintInspector codes) is kept byte-for-byte as before — this is an
    // unrecognized/placeholder code on purpose, proving the fallback message
    // is used rather than ever surfacing nothing or throwing.
    const result = describeAssemblyFailure(null, { reason: 'incomplete_blueprint', requirements: ['blueprint total marks missing'] })
    expect(result).toEqual({
      kind: 'incomplete_blueprint',
      requirements: ['blueprint total marks missing'],
      messages: ['Fix the blueprint in Assessment Builder.'],
    })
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

  // Form Assembly search-hang fix -------------------------------------------

  it('maps search_budget_exhausted to the existing combinatorial_exhaustion rendering path, with an honest, budget-specific message', () => {
    const result = describeAssemblyFailure(null, { reason: 'search_budget_exhausted', nodes_explored: 200001, budget: 200000 })
    expect(result.kind).toBe('combinatorial_exhaustion')
    expect(result.message).toBe('Unable to assemble a valid form within the current blueprint constraints. Review question type, difficulty, and available approved-question coverage.')
  })

  it('never claims the bank is definitely missing questions for a budget-exhausted attempt', () => {
    const result = describeAssemblyFailure(null, { reason: 'search_budget_exhausted' })
    expect(result.message.toLowerCase()).not.toContain('missing')
    expect(result.message.toLowerCase()).not.toContain('no valid combination of their assigned marks')
  })

  it('includes the blueprint\'s exact total marks when coverage carries it, without naming a topic/type', () => {
    const coverage = { topicDifficultyGaps: [], typeGaps: [], totalMarks: 20 }
    const result = describeAssemblyFailure(coverage, { topic: 'Module 1', difficulty: 'easy', type: 'single_choice', missing: 1 })
    expect(result).toEqual({ kind: 'combinatorial_exhaustion', totalMarks: 20 })
  })
})

// Form Assembly readiness/helper-text feature ------------------------------

describe('describeBlueprintRequirement', () => {
  it('maps every known BlueprintInspector code to an actionable sentence, never the raw code', () => {
    expect(describeBlueprintRequirement('missing_blueprint')).toBe('Save a blueprint for this assessment first.')
    expect(describeBlueprintRequirement('item_distribution')).toBe('Add at least one question to the topic and difficulty distribution.')
    expect(describeBlueprintRequirement('question_type_counts')).toBe('Question-type counts must add up to the same total as the topic and difficulty distribution.')
    expect(describeBlueprintRequirement('total_marks')).toBe('Total marks must be greater than zero.')
    for (const message of Object.values(BLUEPRINT_REQUIREMENT_MESSAGES)) {
      expect(message).not.toMatch(/^[a-z_]+$/) // never a bare snake_case code
    }
  })

  it('falls back to a generic actionable sentence for an unknown code, never the raw code itself', () => {
    expect(describeBlueprintRequirement('some_future_code')).toBe('Fix the blueprint in Assessment Builder.')
  })
})

describe('computePoolCoverage with pending AI (awaitingReview)', () => {
  const pendingReadyBlueprint = {
    total_marks: 20,
    rows: [{ topic_id: 1, topic_name: 'Electricity', easy_count: 0, medium_count: 0, hard_count: 1 }],
    type_counts: [{ question_type: 'multiple_response', item_count: 1 }],
  }

  it('leaves requested/available/missing/covered/gapCount unchanged whether or not pending AI data is supplied', () => {
    const readiness = [] // nothing approved -> a real gap either way
    const withoutPending = computePoolCoverage(pendingReadyBlueprint, readiness)
    const withPending = computePoolCoverage(pendingReadyBlueprint, readiness, {
      pendingAiCells: [
        { topic_id: 1, topic_name: 'Electricity', difficulty: 'hard', question_type: 'multiple_response', draft_count: 1, in_review_count: 2 },
      ],
    })

    for (const key of ['totalRequested', 'totalCovered', 'gapCount', 'covered']) {
      expect(withPending[key]).toEqual(withoutPending[key])
    }
    expect(withPending.topicDifficultyGaps.map(({ awaitingReview, ...rest }) => rest))
      .toEqual(withoutPending.topicDifficultyGaps.map(({ awaitingReview, ...rest }) => rest))
    expect(withPending.typeGaps.map(({ awaitingReview, ...rest }) => rest))
      .toEqual(withoutPending.typeGaps.map(({ awaitingReview, ...rest }) => rest))
  })

  it('attaches awaitingReview to the matching topic/difficulty and type gap rows, scoped to the blueprint\'s own topics', () => {
    const pendingAiCells = [
      { topic_id: 1, topic_name: 'Electricity', difficulty: 'hard', question_type: 'multiple_response', draft_count: 1, in_review_count: 2 },
      // A different topic entirely — this blueprint doesn't use it, so it must never be counted.
      { topic_id: 999, topic_name: 'Unrelated Topic', difficulty: 'hard', question_type: 'multiple_response', draft_count: 5, in_review_count: 5 },
    ]
    const coverage = computePoolCoverage(pendingReadyBlueprint, [], { pendingAiCells })

    expect(coverage.topicDifficultyGaps[0].awaitingReview).toEqual({ draft: 1, inReview: 2 })
    expect(coverage.typeGaps[0].awaitingReview).toEqual({ draft: 1, inReview: 2 })
  })

  it('defaults awaitingReview to {draft: 0, inReview: 0} when pendingAiCells is omitted (backward compatible)', () => {
    const coverage = computePoolCoverage(pendingReadyBlueprint, [])
    expect(coverage.topicDifficultyGaps[0].awaitingReview).toEqual({ draft: 0, inReview: 0 })
  })
})

describe('describeAwaitingReview', () => {
  const topicRow = { kind: 'topic_difficulty', topicName: 'Electricity', difficulty: 'hard', questionType: null }
  const typeRow = { kind: 'question_type', topicName: null, difficulty: null, questionType: 'multiple_response' }

  it('returns an empty string when nothing is pending', () => {
    expect(describeAwaitingReview({ ...topicRow, awaitingReview: { draft: 0, inReview: 0 } })).toBe('')
    expect(describeAwaitingReview({ ...topicRow })).toBe('')
  })

  it('words a DRAFT-only count as not yet sent to review — never "waiting for reviewer"', () => {
    const text = describeAwaitingReview({ ...topicRow, awaitingReview: { draft: 2, inReview: 0 } })
    expect(text).toContain('2 AI-generated Hard questions for Electricity')
    expect(text).toContain('still drafts')
    expect(text).toContain('not been sent to Question Review yet')
    expect(text.toLowerCase()).not.toContain('waiting for reviewer')
  })

  it('words an IN_REVIEW-only count as awaiting governance, distinctly from DRAFT', () => {
    const text = describeAwaitingReview({ ...topicRow, awaitingReview: { draft: 0, inReview: 2 } })
    expect(text).toContain('2 AI-generated Hard questions for Electricity')
    expect(text).toContain('already in Question Review')
    expect(text).not.toContain('draft')
  })

  it('keeps DRAFT and IN_REVIEW counts distinct when both are present (never conflated into one number)', () => {
    const text = describeAwaitingReview({ ...topicRow, awaitingReview: { draft: 1, inReview: 2 } })
    expect(text).toContain('1 generated')
    expect(text).toContain('still a draft')
    expect(text).toContain('2 are already in Question Review')
    expect(text).toBe('1 generated Hard question for Electricity is still a draft, and 2 are already in Question Review.')
  })

  it('never mentions ownership ("needs your acceptance") — ownership-neutral by default', () => {
    const text = describeAwaitingReview({ ...topicRow, awaitingReview: { draft: 3, inReview: 0 } })
    expect(text.toLowerCase()).not.toContain('your')
    expect(text.toLowerCase()).not.toContain('you need')
  })

  it('never invents a topic for a type-only gap row', () => {
    const text = describeAwaitingReview({ ...typeRow, awaitingReview: { draft: 0, inReview: 2 } })
    expect(text).toBe('2 AI-generated Multiple Response questions already in Question Review. Reviewer or Academic approval will make them count toward this blueprint.')
    expect(text).not.toContain('for ')
  })
})

describe('describeGapRow', () => {
  it('renders the topic/difficulty shortfall exactly as before, with no pending-AI note when there is none', () => {
    const row = { kind: 'topic_difficulty', topicName: 'Electricity', difficulty: 'hard', questionType: null, missing: 1, awaitingReview: { draft: 0, inReview: 0 } }
    expect(describeGapRow(row)).toBe('1 more approved Hard question is required for Electricity.')
  })

  it('appends the awaiting-review clause to the topic/difficulty shortfall when pending AI exists', () => {
    const row = { kind: 'topic_difficulty', topicName: 'Electricity', difficulty: 'hard', questionType: null, missing: 1, awaitingReview: { draft: 1, inReview: 2 } }
    expect(describeGapRow(row)).toBe(
      '1 more approved Hard question is required for Electricity. '
      + '1 generated Hard question for Electricity is still a draft, and 2 are already in Question Review.',
    )
  })

  it('renders a type-only shortfall without any topic/difficulty detail', () => {
    const row = { kind: 'question_type', topicName: null, difficulty: null, questionType: 'multiple_response', missing: 1, awaitingReview: { draft: 0, inReview: 0 } }
    expect(describeGapRow(row)).toBe('1 more approved Multiple Response question is required.')
  })

  it('pluralizes the shortfall correctly for more than one missing question', () => {
    const row = { kind: 'question_type', topicName: null, difficulty: null, questionType: 'multiple_response', missing: 2, awaitingReview: { draft: 0, inReview: 0 } }
    expect(describeGapRow(row)).toBe('2 more approved Multiple Response questions are required.')
  })
})

describe('describeCombinatorialExhaustionMessage', () => {
  it('includes the exact total marks when known', () => {
    expect(describeCombinatorialExhaustionMessage(20)).toBe(
      'Approved questions exist in the bank, but no valid combination simultaneously satisfies the blueprint\'s difficulty distribution, question types, and exact total marks (20). '
      + 'Review question types, difficulty levels, or generate additional questions with AI, then assemble again.',
    )
  })

  it('falls back to an honest, non-numeric phrase when total marks is unknown, and never names a topic/type', () => {
    const message = describeCombinatorialExhaustionMessage(null)
    expect(message).toContain('this blueprint\'s exact total marks')
    expect(message.toLowerCase()).not.toContain('single_choice')
    expect(message.toLowerCase()).not.toContain('topic')
  })
})

describe('Assessment Builder and Form Assembly share one interpretation', () => {
  it('produces byte-identical gap rows and helper text from the same coverage input, regardless of which page calls it', () => {
    const blueprint = {
      total_marks: 20,
      rows: [{ topic_id: 1, topic_name: 'Electricity', easy_count: 0, medium_count: 0, hard_count: 1 }],
      type_counts: [{ question_type: 'multiple_response', item_count: 1 }],
    }
    const readiness = []
    const pendingAiCells = [
      { topic_id: 1, topic_name: 'Electricity', difficulty: 'hard', question_type: 'multiple_response', draft_count: 1, in_review_count: 1 },
    ]

    // Simulates AssessmentBuilder.jsx's own call...
    const assessmentBuilderCoverage = computePoolCoverage(blueprint, readiness, { pendingAiCells })
    const assessmentBuilderRows = combinedGapRows(assessmentBuilderCoverage).map(describeGapRow)

    // ...and FormAssembly.jsx's own call, with the exact same inputs.
    const formAssemblyCoverage = computePoolCoverage(blueprint, readiness, { pendingAiCells })
    const formAssemblyRows = combinedGapRows(formAssemblyCoverage).map(describeGapRow)

    expect(formAssemblyRows).toEqual(assessmentBuilderRows)
    expect(formAssemblyCoverage).toEqual(assessmentBuilderCoverage)
  })
})

describe('formatCoverageDiagnostic', () => {
  it('returns null for null or invalid inputs', () => {
    expect(formatCoverageDiagnostic(null)).toBeNull()
    expect(formatCoverageDiagnostic(undefined)).toBeNull()
    expect(formatCoverageDiagnostic('')).toBeNull()
  })

  it('formats covered diagnostic with full coverage copy', () => {
    const diagnostic = formatCoverageDiagnostic({
      is_covered: true,
      total_requested: 10,
      total_eligible: 10,
      gaps: [],
      conflicts: [],
      summary: { total_missing: 0, has_conflicts: false, gap_types: [] },
    })

    expect(diagnostic.isCovered).toBe(true)
    expect(diagnostic.indicator).toBe('Blueprint coverage: Covered')
    expect(diagnostic.summaryText).toContain('Approved questions in the Question Bank fully satisfy the blueprint requirements.')
    expect(diagnostic.totalMissing).toBe(0)
    expect(diagnostic.gapCount).toBe(0)
    expect(diagnostic.conflictCount).toBe(0)
  })

  it('formats uncovered diagnostic with missing questions, gap count, and conflicts', () => {
    const diagnostic = formatCoverageDiagnostic({
      is_covered: false,
      total_requested: 10,
      total_eligible: 7,
      gaps: [
        { topic_id: 1, difficulty: 'easy', question_type: 'single_choice', missing: 2 },
        { topic_id: 2, difficulty: 'hard', question_type: 'short_answer', missing: 1 },
      ],
      conflicts: [
        { topic_id: 1, difficulty: 'medium', competing_types: ['single_choice', 'multiple_choice'] },
      ],
      summary: { total_missing: 3, has_conflicts: true, gap_types: ['single_choice', 'short_answer'] },
    })

    expect(diagnostic.isCovered).toBe(false)
    expect(diagnostic.indicator).toBe('Blueprint coverage: 3 questions missing')
    expect(diagnostic.totalMissing).toBe(3)
    expect(diagnostic.gapCount).toBe(2)
    expect(diagnostic.conflictCount).toBe(1)
    expect(diagnostic.summaryText).toBe('Total missing: 3 • Definitive gaps: 2 • Conflicts: 1')
  })

  it('formats singular missing question count correctly without conflict text when conflicts are empty', () => {
    const diagnostic = formatCoverageDiagnostic({
      is_covered: false,
      total_requested: 5,
      total_eligible: 4,
      gaps: [{ topic_id: 1, difficulty: 'easy', question_type: 'single_choice', missing: 1 }],
      conflicts: [],
      summary: { total_missing: 1, has_conflicts: false, gap_types: ['single_choice'] },
    })

    expect(diagnostic.isCovered).toBe(false)
    expect(diagnostic.indicator).toBe('Blueprint coverage: 1 question missing')
    expect(diagnostic.totalMissing).toBe(1)
    expect(diagnostic.gapCount).toBe(1)
    expect(diagnostic.conflictCount).toBe(0)
    expect(diagnostic.summaryText).toBe('Total missing: 1 • Definitive gaps: 1')
  })
})

describe('Backend AssessmentCoverageService integration (Phase 2d Step 2)', () => {
  it('resolves ready to assemble when backend coverage reports is_covered: true', () => {
    const coverage = {
      is_covered: true,
      gaps: [],
      summary: { total_missing: 0 },
    }
    const state = resolveReadinessState(coverage, { hasBlueprint: true })
    expect(state).toEqual({
      ready: true,
      blocked: false,
      issueCount: 0,
      label: 'Ready to assemble',
    })
  })

  it('resolves not ready with exact issue count when backend coverage reports joint gaps', () => {
    const coverage = {
      is_covered: false,
      gaps: [
        {
          topic_id: '1',
          topic_name: 'Module 1',
          difficulty: 'easy',
          question_type: 'short_answer',
          requested: 2,
          available: 1,
          missing: 1,
          reason: 'missing_combination',
        },
      ],
      summary: { total_missing: 1 },
    }
    const state = resolveReadinessState(coverage, { hasBlueprint: true })
    expect(state).toEqual({
      ready: false,
      blocked: false,
      issueCount: 1,
      label: '1 issue to fix',
    })

    const rows = combinedGapRows(coverage)
    expect(rows).toHaveLength(1)
    expect(rows[0]).toMatchObject({
      kind: 'joint',
      topicName: 'Module 1',
      difficulty: 'easy',
      questionType: 'short_answer',
      requested: 2,
      available: 1,
      missing: 1,
    })
    expect(describeGapRow(rows[0])).toBe('1 more approved Easy Short Answer question is required for Module 1.')
  })

  it('maps multi-group/multi-form multiplied requirements directly from backend coverage', () => {
    const multiFormCoverage = {
      is_covered: false,
      total_requested: 6,
      total_eligible: 3,
      gaps: [
        {
          topic_id: '1',
          topic_name: 'Module 1',
          difficulty: 'easy',
          question_type: 'single_choice',
          requested: 6,
          available: 3,
          missing: 3,
        },
      ],
      summary: {
        total_missing: 3,
        assigned_groups_count: 3,
        form_count: 3,
      },
    }
    const state = resolveReadinessState(multiFormCoverage, { hasBlueprint: true })
    expect(state).toEqual({
      ready: false,
      blocked: false,
      issueCount: 3,
      label: '3 issues to fix',
    })
    const rows = combinedGapRows(multiFormCoverage)
    expect(rows[0].requested).toBe(6)
    expect(rows[0].available).toBe(3)
    expect(rows[0].missing).toBe(3)
  })

  it('blocks readiness and provides clear labels during loading and error states', () => {
    expect(resolveReadinessState(null, { hasBlueprint: true, loading: true })).toEqual({
      ready: false,
      blocked: true,
      issueCount: null,
      label: 'Checking coverage…',
    })

    expect(resolveReadinessState(null, { hasBlueprint: true, error: true })).toEqual({
      ready: false,
      blocked: true,
      issueCount: null,
      label: 'Coverage check failed',
    })
  })

  it('attaches pending AI cells to joint gaps and formats awaiting review note', () => {
    const coverage = {
      is_covered: false,
      gaps: [
        {
          topic_id: '1',
          topic_name: 'Module 1',
          difficulty: 'easy',
          question_type: 'short_answer',
          requested: 2,
          available: 1,
          missing: 1,
        },
      ],
      summary: { total_missing: 1 },
    }
    const pendingAiCells = [
      {
        topic_id: 1,
        topic_name: 'Module 1',
        difficulty: 'easy',
        question_type: 'short_answer',
        draft_count: 1,
        in_review_count: 1,
      },
    ]
    const rows = combinedGapRows(coverage, { pendingAiCells })
    expect(rows[0].awaitingReview).toEqual({ draft: 1, inReview: 1 })
    expect(describeAwaitingReview(rows[0])).toBe(
      '1 generated Easy Short Answer question for Module 1 is still a draft, and 1 is already in Question Review.',
    )
  })

  it('does NOT allow pending AI readiness to override coverage.is_covered === false', () => {
    const coverage = {
      is_covered: false,
      gaps: [
        {
          topic_id: '1',
          topic_name: 'Module 1',
          difficulty: 'hard',
          question_type: 'code',
          requested: 1,
          available: 0,
          missing: 1,
        },
      ],
      summary: { total_missing: 1 },
    }
    // Even if there are 10 pending AI questions, readiness remains NOT ready because is_covered is false
    const state = resolveReadinessState(coverage, { hasBlueprint: true })
    expect(state.ready).toBe(false)
    expect(state.label).toBe('1 issue to fix')
  })
})

