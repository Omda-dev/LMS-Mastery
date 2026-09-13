// Approved-pool coverage for a saved graded blueprint.
//
// Reuses the two independent preflight checks DeterministicAssemblyService runs
// BEFORE its backtracking search:
//   1. per (topic × difficulty) slot  — count(approved, topic=T, difficulty=D)
//   2. per canonical type             — count(approved, type=X)
// scoped to the blueprint's own topics (stricter than the assembler's global
// type count, so a "covered" result never over-claims).
//
// It does NOT model the marks-exact combination or the cross-dimensional
// slot/quota interaction the backtracking search resolves, so "covered" means
// coverage, not a guarantee — the assembler stays authoritative.
//
// Input `readinessCells` are the rows from GET /api/bank/readiness:
//   { topic_id, topic_name, difficulty, question_type, approved_count }
// filtered server-side to status = APPROVED (no source filter — approved AI and
// approved human questions are counted identically).

export const COVERAGE_DIFFICULTY_KEYS = [
  ['easy_count', 'easy'],
  ['medium_count', 'medium'],
  ['hard_count', 'hard'],
]

const num = (value) => Number(value) || 0

export function computePoolCoverage(blueprint, readinessCells, { resolveTopicName } = {}) {
  if (!blueprint || !Array.isArray(blueprint.rows) || blueprint.rows.length === 0) return null

  const topicIds = new Set(blueprint.rows.map((r) => String(r.topic_id)))
  const cells = (Array.isArray(readinessCells) ? readinessCells : [])
    .filter((c) => topicIds.has(String(c.topic_id)))

  const nameFor = (topicId) => resolveTopicName?.(topicId)
    || cells.find((c) => String(c.topic_id) === String(topicId) && c.topic_name)?.topic_name
    || `Module #${topicId}`

  const byTopicDifficulty = []
  for (const row of blueprint.rows) {
    for (const [countKey, difficulty] of COVERAGE_DIFFICULTY_KEYS) {
      const requested = num(row[countKey])
      if (requested <= 0) continue
      const available = cells
        .filter((c) => String(c.topic_id) === String(row.topic_id) && c.difficulty === difficulty)
        .reduce((sum, c) => sum + num(c.approved_count), 0)
      byTopicDifficulty.push({
        topicId: row.topic_id,
        topicName: nameFor(row.topic_id),
        difficulty,
        requested,
        available,
        missing: Math.max(0, requested - available),
      })
    }
  }

  const byType = []
  for (const tc of (blueprint.type_counts || [])) {
    const requested = num(tc.item_count)
    if (requested <= 0) continue
    const available = cells
      .filter((c) => c.question_type === tc.question_type)
      .reduce((sum, c) => sum + num(c.approved_count), 0)
    byType.push({
      questionType: tc.question_type,
      requested,
      available,
      missing: Math.max(0, requested - available),
    })
  }

  const topicDifficultyGaps = byTopicDifficulty.filter((r) => r.missing > 0)
  const typeGaps = byType.filter((r) => r.missing > 0)
  const totalRequested = blueprint.rows.reduce(
    (sum, r) => sum + num(r.easy_count) + num(r.medium_count) + num(r.hard_count),
    0,
  )
  // How much of the requested (topic x difficulty) slots are actually backed
  // by an approved question today — a simple additive summary figure for the
  // Blueprint Coverage header, not itself a fitness check (see combinedGapRows
  // / describeAssemblyFailure below for the actual gap rows).
  const totalCovered = byTopicDifficulty.reduce((sum, r) => sum + Math.min(r.requested, r.available), 0)

  return {
    totalRequested,
    totalCovered,
    byTopicDifficulty,
    byType,
    topicDifficultyGaps,
    typeGaps,
    gapCount: topicDifficultyGaps.length + typeGaps.length,
    covered: topicDifficultyGaps.length === 0 && typeGaps.length === 0,
  }
}

/**
 * Form Assembly UX fix: a single, normalized list of gap rows merging
 * `topicDifficultyGaps` (any question type — checks approved count per
 * topic x difficulty) and `typeGaps` (any topic/difficulty — checks approved
 * count per question type) into one uniform shape so the page renders every
 * gap through exactly one table, with the not-applicable dimension shown as
 * `null` (the UI renders that as "Any"). This is deliberately NOT a fully
 * cross-dimensional (topic + difficulty + type) row, because neither backend
 * preflight check in DeterministicAssemblyService::selectQuestions() computes
 * that intersection — fabricating one here would reintroduce a guess.
 *
 * @param {ReturnType<typeof computePoolCoverage>} coverage
 * @returns {Array<{key: string, kind: 'topic_difficulty'|'question_type', topicId: ?string, topicName: ?string, difficulty: ?string, questionType: ?string, requested: number, available: number, missing: number}>}
 */
export function combinedGapRows(coverage) {
  if (!coverage) return []
  const topicRows = (coverage.topicDifficultyGaps || []).map((r) => ({
    key: `td-${r.topicId}-${r.difficulty}`,
    kind: 'topic_difficulty',
    topicId: r.topicId,
    topicName: r.topicName,
    difficulty: r.difficulty,
    questionType: null,
    requested: r.requested,
    available: r.available,
    missing: r.missing,
  }))
  const typeRows = (coverage.typeGaps || []).map((r) => ({
    key: `type-${r.questionType}`,
    kind: 'question_type',
    topicId: null,
    topicName: null,
    difficulty: null,
    questionType: r.questionType,
    requested: r.requested,
    available: r.available,
    missing: r.missing,
  }))
  return [...topicRows, ...typeRows]
}

/**
 * Assemble Forms readiness — the single place that decides "Ready to
 * assemble" vs "X issues to fix" vs "no blueprint yet". Purely a UI
 * convenience: the backend stays authoritative and can still reject an
 * assemble() call (e.g. the combinatorial-search case describeAssemblyFailure
 * below reports as `combinatorial_exhaustion`) even when this says ready.
 *
 * @param {ReturnType<typeof computePoolCoverage>|null} coverage
 * @param {{hasBlueprint: boolean}} options
 */
export function resolveReadinessState(coverage, { hasBlueprint } = {}) {
  if (!hasBlueprint) {
    return { ready: false, blocked: true, issueCount: null, label: 'No blueprint saved' }
  }
  if (!coverage) {
    return { ready: false, blocked: true, issueCount: null, label: 'Blueprint has no rows yet' }
  }
  const issueCount = coverage.gapCount
  if (issueCount === 0) {
    return { ready: true, blocked: false, issueCount: 0, label: 'Ready to assemble' }
  }
  return { ready: false, blocked: false, issueCount, label: `${issueCount} issue${issueCount === 1 ? '' : 's'} to fix` }
}

/**
 * Form Assembly UX fix — root cause of the historical "banner says Single
 * Choice, coverage table says Multiple Response" bug:
 *
 * A failed POST .../assemble returns `details` from ONE of three different
 * throw sites in DeterministicAssemblyService::selectQuestions():
 *   1. the topic x difficulty preflight check (exact same formula as
 *      `topicDifficultyGaps` above)
 *   2. the per-type preflight check (exact same formula as `typeGaps` above)
 *   3. a combinatorial-search-exhaustion fallback, which — because the
 *      search only fails deep in backtracking, not at a single identifiable
 *      slot — reports `slots->first()` and `array_key_first($quotas)`: the
 *      FIRST blueprint slot and FIRST quota key, not necessarily anything to
 *      do with the actual shortage. That arbitrary guess is what could show
 *      "Single Choice" while the real (and correctly-computed) coverage
 *      table showed "Multiple Response" was actually short.
 *
 * Rather than ever render that arbitrary guess, this always prefers the real,
 * reproducible `coverage` rows (cases 1 & 2 always agree with them exactly,
 * by construction) and only falls back to an honest, non-specific message
 * for case 3 — never a possibly-wrong type/topic. This function is the ONE
 * place both the proactive Blueprint Coverage panel and a failed-assemble
 * banner read from, so the two can no longer disagree.
 *
 * @param {ReturnType<typeof computePoolCoverage>|null} coverage
 * @param {object} details the failed assemble() response's `details` field
 */
export function describeAssemblyFailure(coverage, details = {}) {
  if (details.reason === 'incomplete_blueprint') {
    return { kind: 'incomplete_blueprint', requirements: details.requirements || [] }
  }
  if (details.reason === 'forms_in_use') {
    return { kind: 'forms_in_use', message: details.message || 'These forms already have student attempts and cannot be regenerated.' }
  }
  const rows = combinedGapRows(coverage)
  if (rows.length > 0) {
    return { kind: 'pool_gap', rows }
  }
  return { kind: 'combinatorial_exhaustion' }
}
