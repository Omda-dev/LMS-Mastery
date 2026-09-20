import { DIFFICULTY_LABELS, QUESTION_TYPE_LABELS } from './assessment'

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
// Input `readinessCells` are the rows from GET /api/bank/readiness `items`:
//   { topic_id, topic_name, difficulty, question_type, approved_count }
// filtered server-side to status = APPROVED (no source filter — approved AI and
// approved human questions are counted identically).
//
// Form Assembly readiness/helper-text feature: `pendingAiCells` are the same
// endpoint's new, additive `pending_ai` rows —
//   { topic_id, topic_name, difficulty, question_type, draft_count, in_review_count }
// (source IN [ai, ai_generated], status IN [draft, in_review]) — attached to
// each row below as `awaitingReview: {draft, inReview}` purely for
// explanatory copy (describeGapRow()/describeAwaitingReview() below). This
// NEVER changes `requested`/`available`/`missing`/`covered`/`gapCount`, which
// remain exactly the APPROVED-only computation above, unchanged.

export const COVERAGE_DIFFICULTY_KEYS = [
  ['easy_count', 'easy'],
  ['medium_count', 'medium'],
  ['hard_count', 'hard'],
]

const num = (value) => Number(value) || 0

// Sums pending-AI draft/in_review counts across every cell matching
// `predicate` — the same shape of aggregation `available` above already uses
// for approved_count, just against the separate pending_ai rows so it can
// never be mistaken for (or silently added into) the approved figure.
const sumAwaitingReview = (pendingCells, predicate) => pendingCells
  .filter(predicate)
  .reduce((acc, c) => ({
    draft: acc.draft + num(c.draft_count),
    inReview: acc.inReview + num(c.in_review_count),
  }), { draft: 0, inReview: 0 })

export function computePoolCoverage(blueprint, readinessCells, { resolveTopicName, pendingAiCells } = {}) {
  if (!blueprint || !Array.isArray(blueprint.rows) || blueprint.rows.length === 0) return null

  const topicIds = new Set(blueprint.rows.map((r) => String(r.topic_id)))
  const cells = (Array.isArray(readinessCells) ? readinessCells : [])
    .filter((c) => topicIds.has(String(c.topic_id)))
  // Same topic scoping as `cells` above — a pending-AI question for a topic
  // this blueprint doesn't even use must never be counted ("do not count
  // unrelated AI questions").
  const pendingCells = (Array.isArray(pendingAiCells) ? pendingAiCells : [])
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
        awaitingReview: sumAwaitingReview(pendingCells, (c) => String(c.topic_id) === String(row.topic_id) && c.difficulty === difficulty),
      })
    }
  }

  const slotCaps = new Map()
  for (const row of blueprint.rows) {
    for (const [countKey, difficulty] of COVERAGE_DIFFICULTY_KEYS) {
      const key = `${row.topic_id}|${difficulty}`
      slotCaps.set(key, (slotCaps.get(key) || 0) + num(row[countKey]))
    }
  }

  const byType = []
  for (const tc of (blueprint.type_counts || [])) {
    const requested = num(tc.item_count)
    if (requested <= 0) continue
    const available = cells
      .filter((c) => c.question_type === tc.question_type)
      .reduce((sum, c) => {
        const key = `${c.topic_id}|${c.difficulty}`
        const cap = slotCaps.has(key) ? slotCaps.get(key) : Infinity
        return sum + Math.min(num(c.approved_count), cap)
      }, 0)
    byType.push({
      questionType: tc.question_type,
      requested,
      available,
      missing: Math.max(0, requested - available),
      // Type-only gap: never scoped to a topic/difficulty (mirrors
      // `available` above, which is likewise summed across every topic this
      // blueprint uses) — "do not invent topic/difficulty details if the
      // blocker is type-only".
      awaitingReview: sumAwaitingReview(pendingCells, (c) => c.question_type === tc.question_type),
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
    // Only ever read by describeAssemblyFailure()'s combinatorial_exhaustion
    // copy (§9 of the audit) — never part of the coverage/gap math itself.
    totalMarks: num(blueprint.total_marks),
  }
}

export function blueprintItemsLabel(totalRequested) {
  return `Blueprint items: ${num(totalRequested)}`
}

export function coverageBreakdownLabel(coverage) {
  if (!coverage || coverage.covered) return 'Approved pool covers every blueprint requirement'
  const plural = coverage.gapCount === 1 ? '' : 's'
  return `${coverage.gapCount} shortage row${plural} across coverage dimensions`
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
export function combinedGapRows(coverage, { pendingAiCells } = {}) {
  if (!coverage) return []

  // Authoritative backend coverage response (AssessmentCoverageService)
  if (Array.isArray(coverage.gaps)) {
    const pendingCells = Array.isArray(pendingAiCells) ? pendingAiCells : []
    return coverage.gaps.map((gap, index) => {
      const topicId = gap.topic_id && gap.topic_id !== 'any' ? String(gap.topic_id) : null
      const topicName = gap.topic_name && gap.topic_name !== 'any' && gap.topic_name !== 'Any' ? gap.topic_name : null
      const difficulty = gap.difficulty && gap.difficulty !== 'any' ? gap.difficulty : null
      const questionType = gap.question_type && gap.question_type !== 'any' ? gap.question_type : null

      const awaitingReview = pendingCells.length > 0
        ? pendingCells
            .filter((c) => {
              const matchTopic = !topicId || String(c.topic_id) === topicId
              const matchDiff = !difficulty || c.difficulty === difficulty
              const matchType = !questionType || c.question_type === questionType
              return matchTopic && matchDiff && matchType
            })
            .reduce((acc, c) => ({
              draft: acc.draft + (Number(c.draft_count) || 0),
              inReview: acc.inReview + (Number(c.in_review_count) || 0),
            }), { draft: 0, inReview: 0 })
        : (gap.awaitingReview || { draft: 0, inReview: 0 })

      const isJoint = Boolean(topicName && difficulty && questionType)
      const kind = isJoint ? 'joint' : (topicName || difficulty ? 'topic_difficulty' : 'question_type')

      return {
        key: `gap-${topicId || 'any'}-${difficulty || 'any'}-${questionType || 'any'}-${index}`,
        kind,
        topicId,
        topicName,
        difficulty,
        questionType,
        requested: Number(gap.requested) || 0,
        available: Number(gap.available) || 0,
        missing: Number(gap.missing) || 0,
        reason: gap.reason,
        awaitingReview,
      }
    })
  }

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
    awaitingReview: r.awaitingReview,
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
    awaitingReview: r.awaitingReview,
  }))
  return [...topicRows, ...typeRows]
}

// Singular/plural word helper shared by every sentence below — kept tiny and
// local rather than pulling in a pluralization library for four call sites.
const noun = (count, singular, plural = `${singular}s`) => (count === 1 ? singular : plural)

/**
 * The awaiting-review clause ONLY (no restatement of the numeric shortfall —
 * the existing coverage table already shows requested/available/missing).
 * Returns '' when there is nothing pending, so callers can skip rendering a
 * row entirely rather than showing an empty sentence.
 *
 * DRAFT and IN_REVIEW are always worded differently and are never
 * conflated — DRAFT is "generated but not yet accepted by the generating
 * Instructor/Academic" (never "waiting for reviewer"); IN_REVIEW is
 * "accepted, now awaiting governance". Ownership-neutral by default (never
 * "needs your acceptance" — this function has no way to know the current
 * viewer is the generating user).
 *
 * @param {{kind: 'joint'|'topic_difficulty'|'question_type', topicName: ?string, difficulty: ?string, questionType: ?string, awaitingReview: ?{draft: number, inReview: number}}} row a combinedGapRows() row
 */
export function describeAwaitingReview(row) {
  const draft = num(row?.awaitingReview?.draft)
  const inReview = num(row?.awaitingReview?.inReview)
  if (!draft && !inReview) return ''

  let qualifier = ''
  if (row.kind === 'joint' || (row.difficulty && row.questionType)) {
    const dLabel = DIFFICULTY_LABELS[row.difficulty] || row.difficulty || ''
    const qLabel = QUESTION_TYPE_LABELS[row.questionType] || row.questionType || ''
    qualifier = [dLabel, qLabel].filter(Boolean).join(' ')
  } else if (row.kind === 'topic_difficulty') {
    qualifier = DIFFICULTY_LABELS[row.difficulty] || row.difficulty || ''
  } else {
    qualifier = QUESTION_TYPE_LABELS[row.questionType] || row.questionType || ''
  }

  const topicSuffix = (row.kind === 'topic_difficulty' || row.kind === 'joint' || row.topicName) && row.topicName ? ` for ${row.topicName}` : ''
  const subject = (count) => `${qualifier ? `${qualifier} ` : ''}${noun(count, 'question')}${topicSuffix}`

  if (draft && inReview) {
    return `${draft} generated ${subject(draft)} ${noun(draft, 'is', 'are')} still ${noun(draft, 'a draft', 'drafts')}, `
      + `and ${inReview} ${noun(inReview, 'is', 'are')} already in Question Review.`
  }
  if (draft) {
    return `${draft} AI-generated ${subject(draft)} ${noun(draft, 'is', 'are')} still ${noun(draft, 'a draft', 'drafts')} `
      + `and ${noun(draft, 'has', 'have')} not been sent to Question Review yet.`
  }
  return `${inReview} AI-generated ${subject(inReview)} already in Question Review. `
    + `Reviewer or Academic approval will make ${noun(inReview, 'it', 'them')} count toward this blueprint.`
}

/**
 * The full, self-contained sentence for one coverage gap row: the numeric
 * shortfall (unchanged wording/numbers) plus, when relevant, the
 * awaiting-review clause above. Safe to call for any row combinedGapRows()
 * returns (missing is always > 0 there).
 *
 * @param {ReturnType<typeof combinedGapRows>[number]} row
 */
export function describeGapRow(row) {
  if (!row) return ''

  let summary = ''
  if (row.kind === 'joint' || (row.difficulty && row.questionType)) {
    const dLabel = DIFFICULTY_LABELS[row.difficulty] || row.difficulty || ''
    const qLabel = QUESTION_TYPE_LABELS[row.questionType] || row.questionType || ''
    const qualifier = [dLabel, qLabel].filter(Boolean).join(' ')
    summary = `${row.missing} more approved ${qualifier} ${noun(row.missing, 'question')} `
      + `${noun(row.missing, 'is', 'are')} required${row.topicName ? ` for ${row.topicName}` : ''}.`
  } else if (row.kind === 'topic_difficulty') {
    summary = `${row.missing} more approved ${DIFFICULTY_LABELS[row.difficulty] || row.difficulty} ${noun(row.missing, 'question')} `
      + `${noun(row.missing, 'is', 'are')} required for ${row.topicName || 'this topic'}.`
  } else {
    summary = `${row.missing} more approved ${QUESTION_TYPE_LABELS[row.questionType] || row.questionType} ${noun(row.missing, 'question')} `
      + `${noun(row.missing, 'is', 'are')} required.`
  }

  const note = describeAwaitingReview(row)
  return note ? `${summary} ${note}` : summary
}

// Client-side mapping for BlueprintInspector::reasons()'s internal
// requirement codes (Mastery-Back-end/app/Services/Assessment/BlueprintInspector.php)
// — the backend reason codes themselves are NOT changed by this feature;
// this only stops the raw code strings from ever reaching the screen.
export const BLUEPRINT_REQUIREMENT_MESSAGES = {
  missing_blueprint: 'Save a blueprint for this assessment first.',
  item_distribution: 'Add at least one question to the topic and difficulty distribution.',
  question_type_counts: 'Question-type counts must add up to the same total as the topic and difficulty distribution.',
  total_marks: 'Total marks must be greater than zero.',
}

export function describeBlueprintRequirement(code) {
  return BLUEPRINT_REQUIREMENT_MESSAGES[code] || 'Fix the blueprint in Assessment Builder.'
}

/**
 * combinatorial_exhaustion copy: deliberately never names a specific topic/
 * type/difficulty (see describeAssemblyFailure()'s own docblock below for
 * why those backend-guessed fields are unreliable in this exact failure
 * mode) — only ever the blueprint's own total marks, when known.
 *
 * @param {?number} totalMarks
 */
export function describeCombinatorialExhaustionMessage(totalMarks) {
  const target = totalMarks ? `exact total marks (${totalMarks})` : 'this blueprint\'s exact total marks'
  return `Approved questions exist in the bank, but no valid combination simultaneously satisfies the blueprint's difficulty distribution, question types, and ${target}. `
    + 'Review question types, difficulty levels, or generate additional questions with AI, then assemble again.'
}

/**
 * Assemble Forms readiness — the single place that decides "Ready to
 * assemble" vs "X issues to fix" vs "no blueprint yet". Purely a UI
 * convenience: the backend stays authoritative and can still reject an
 * assemble() call (e.g. the combinatorial-search case describeAssemblyFailure
 * below reports as `combinatorial_exhaustion`) even when this says ready.
 *
 * @param {object|null} coverage
 * @param {{hasBlueprint?: boolean, loading?: boolean, error?: boolean}} options
 */
export function resolveReadinessState(coverage, { hasBlueprint, loading, error } = {}) {
  if (loading) {
    return { ready: false, blocked: true, issueCount: null, label: 'Checking coverage…' }
  }
  if (error) {
    return { ready: false, blocked: true, issueCount: null, label: 'Coverage check failed' }
  }
  if (!hasBlueprint) {
    return { ready: false, blocked: true, issueCount: null, label: 'No blueprint saved' }
  }
  if (!coverage) {
    return { ready: false, blocked: true, issueCount: null, label: 'Blueprint has no rows yet' }
  }

  // Authoritative backend coverage response (AssessmentCoverageService)
  if ('is_covered' in coverage) {
    if (coverage.is_covered) {
      return { ready: true, blocked: false, issueCount: 0, label: 'Ready to assemble' }
    }

    if (coverage.total_requested === 0 && (!coverage.gaps || coverage.gaps.length === 0)) {
      return { ready: false, blocked: true, issueCount: null, label: 'Blueprint has no rows yet' }
    }

    const issueCount = (Number(coverage.summary?.total_missing) > 0)
      ? Number(coverage.summary.total_missing)
      : (Array.isArray(coverage.gaps) && coverage.gaps.length > 0)
        ? coverage.gaps.length
        : (Array.isArray(coverage.conflicts) && coverage.conflicts.length > 0)
          ? coverage.conflicts.length
          : 1

    return {
      ready: false,
      blocked: false,
      issueCount,
      label: `${issueCount} issue${issueCount === 1 ? '' : 's'} to fix`,
    }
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
    const requirements = details.requirements || []
    // Additive: `requirements` keeps its exact original shape (the raw
    // BlueprintInspector codes) for any existing caller; `messages` is the
    // new, human-sentence mapping (§8) — never rendered as the raw code
    // itself any more.
    return { kind: 'incomplete_blueprint', requirements, messages: requirements.map(describeBlueprintRequirement) }
  }
  if (details.reason === 'forms_in_use') {
    return { kind: 'forms_in_use', message: details.message || 'These forms already have student attempts and cannot be regenerated.' }
  }
  // Form Assembly search-hang fix: the backend aborted its search after a
  // bounded budget rather than exploring forever — this is deliberately
  // reported through the SAME `combinatorial_exhaustion` kind (reusing the
  // existing rendering path, unchanged for the genuine "search finished and
  // proved no combination exists" case below) rather than a new kind, with
  // an explicit `message` that never claims the bank is definitely missing
  // questions — only that this attempt could not confirm one within budget.
  if (details.reason === 'search_budget_exhausted') {
    return {
      kind: 'combinatorial_exhaustion',
      message: 'Unable to assemble a valid form within the current blueprint constraints. Review question type, difficulty, and available approved-question coverage.',
    }
  }
  const rows = combinedGapRows(coverage)
  if (rows.length > 0) {
    return { kind: 'pool_gap', rows }
  }
  // combinatorial_exhaustion: totalMarks is included only when genuinely
  // known (computePoolCoverage() always sets it once a blueprint is loaded)
  // — omitted, never `null`, when it isn't, so this stays exactly
  // `{ kind: 'combinatorial_exhaustion' }` for any caller that never had it
  // (unchanged from before this feature).
  const result = { kind: 'combinatorial_exhaustion' }
  if (coverage?.totalMarks) result.totalMarks = coverage.totalMarks
  return result
}

export function formatCoverageDiagnostic(coverage) {
  if (!coverage || typeof coverage !== 'object') return null

  const isCovered = Boolean(coverage.is_covered)
  const totalMissing = coverage.summary?.total_missing
    ?? Math.max(0, (Number(coverage.total_requested) || 0) - (Number(coverage.total_eligible) || 0))
  const gapCount = Array.isArray(coverage.gaps) ? coverage.gaps.length : 0
  const conflictCount = Array.isArray(coverage.conflicts) ? coverage.conflicts.length : 0
  const missingLabel = `${totalMissing} question${totalMissing === 1 ? '' : 's'} missing`

  return {
    isCovered,
    totalMissing,
    gapCount,
    conflictCount,
    indicator: isCovered ? 'Blueprint coverage: Covered' : `Blueprint coverage: ${missingLabel}`,
    summaryText: isCovered
      ? 'Approved questions in the Question Bank fully satisfy the blueprint requirements.'
      : `Total missing: ${totalMissing} • Definitive gaps: ${gapCount}${conflictCount > 0 ? ` • Conflicts: ${conflictCount}` : ''}`,
  }
}
