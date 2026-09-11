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

  return {
    totalRequested,
    byTopicDifficulty,
    byType,
    topicDifficultyGaps,
    typeGaps,
    gapCount: topicDifficultyGaps.length + typeGaps.length,
    covered: topicDifficultyGaps.length === 0 && typeGaps.length === 0,
  }
}
