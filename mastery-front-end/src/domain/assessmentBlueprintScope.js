// Diploma → Topic/Group cascading scope for Assessment Builder's blueprint
// editor (see the completed audits). Unlike Question Bank, Assessment
// Builder loads modules/topics/structures ONCE up front and filters them
// client-side rather than re-fetching per diploma — these helpers preserve
// that architecture, they don't replace it. Diploma is never persisted on
// the blueprint (buildBlueprintPayload proves that shape); Groups persist
// through the existing Assessment settings endpoint, not through here —
// this file stays pure, no API calls.

/**
 * Every group across every diploma, mapped to its owning diploma id — built
 * from the already-loaded /api/academic/structure response (each diploma's
 * nested `groups`), the single source of truth for group→diploma
 * membership. No separate /api/academic/groups call, no name/slug matching.
 */
function buildGroupDiplomaMap(structures) {
  const map = new Map()
  for (const diploma of Array.isArray(structures) ? structures : []) {
    for (const group of diploma?.groups || []) {
      map.set(String(group.id), String(diploma.id))
    }
  }
  return map
}

/** Groups belonging to `diplomaId`, straight from the already-loaded structures tree. */
export function groupsForDiploma(structures, diplomaId) {
  if (!diplomaId) return []
  const diploma = (Array.isArray(structures) ? structures : []).find((d) => String(d.id) === String(diplomaId))
  return diploma?.groups || []
}

/**
 * What diploma(s) a set of already-assigned groups actually belong to —
 * mirrors deriveDiplomaScopeFromBlueprintRows exactly, for groups. A group
 * that can't be resolved against the currently-loaded structures (a legacy/
 * unusual assignment, or structures not loaded yet) contributes nothing
 * rather than forcing 'mixed' — safer to under-detect than to misreport a
 * genuinely single-diploma assignment as mixed.
 *
 * @returns {{type: 'none'|'single'|'mixed', diplomaId: string|null}}
 */
export function deriveDiplomaScopeFromGroups(groups, structures) {
  const groupDiplomaMap = buildGroupDiplomaMap(structures)
  const diplomaIds = new Set()

  for (const group of Array.isArray(groups) ? groups : []) {
    const diplomaId = groupDiplomaMap.get(String(group?.id))
    if (diplomaId) diplomaIds.add(diplomaId)
  }

  if (diplomaIds.size === 0) return { type: 'none', diplomaId: '' }
  if (diplomaIds.size === 1) return { type: 'single', diplomaId: [...diplomaIds][0] }
  return { type: 'mixed', diplomaId: null }
}

/**
 * Assigned groups that do NOT belong to `diplomaId` — the exact set a
 * diploma-change confirmation would remove. A group that can't be resolved
 * at all is never reported as incompatible: safer to leave an unverifiable
 * legacy assignment alone than to force-remove it on a guess.
 */
export function groupsIncompatibleWithDiploma(groups, structures, diplomaId) {
  const list = Array.isArray(groups) ? groups : []
  if (!diplomaId) return []

  const groupDiplomaMap = buildGroupDiplomaMap(structures)

  return list.filter((group) => {
    const groupDiplomaId = groupDiplomaMap.get(String(group?.id))
    if (!groupDiplomaId) return false
    return groupDiplomaId !== String(diplomaId)
  })
}

/**
 * The "inferred" half of Assessment Builder's Diploma scope — academic_scope
 * and assigned-group signals, in that priority. Instructor academic_scope
 * may auto-lock the Diploma; Academic Administrator must NOT be auto-locked
 * by a user academic_scope value (a stray/unrelated scope-assignment row on
 * an admin account must never silently hide the explicit Diploma picker
 * from them — see the debug report). Group-derived inference only fires
 * when the assigned groups already agree on exactly one diploma — a legacy
 * assessment whose groups span more than one diploma is never resolved by
 * arbitrarily picking the first one; it falls through to resolveAssessment
 * DiplomaScope's own mixed-scope handling instead.
 */
export function deriveInferredDiplomaId({ activeRole, user, selectedGroups, structures }) {
  if (activeRole === 'instructor') {
    if (user?.academic_scope?.diploma_node_id) return user.academic_scope.diploma_node_id
    if (user?.academic_scopes?.[0]?.diploma_node_id) return user.academic_scopes[0].diploma_node_id
  }

  const groupScope = deriveDiplomaScopeFromGroups(selectedGroups, structures)
  if (groupScope.type === 'single') return groupScope.diplomaId

  return null
}

/**
 * What diploma(s) a blueprint's own already-saved rows actually belong to —
 * the fallback signal used when there's no academic_scope/assigned-group
 * diploma to anchor to (see resolveAssessmentDiplomaScope). A row whose
 * topic can't be resolved (deleted topic, not yet loaded) contributes
 * nothing rather than forcing 'mixed' — safer to under-detect than to
 * misreport a genuinely single-diploma blueprint as mixed.
 *
 * @returns {{type: 'none'|'single'|'mixed', diplomaId: string|null}}
 */
export function deriveDiplomaScopeFromBlueprintRows(rows, topics) {
  const topicMap = new Map((Array.isArray(topics) ? topics : []).map((topic) => [String(topic.id), topic]))
  const diplomaIds = new Set()

  for (const row of Array.isArray(rows) ? rows : []) {
    const topic = topicMap.get(String(row?.topic_id))
    if (topic?.diploma_node_id) diplomaIds.add(String(topic.diploma_node_id))
  }

  if (diplomaIds.size === 0) return { type: 'none', diplomaId: '' }
  if (diplomaIds.size === 1) return { type: 'single', diplomaId: [...diplomaIds][0] }
  return { type: 'mixed', diplomaId: null }
}

/**
 * What Academic Administrator's explicit Diploma pick should be SEEDED to
 * when a different assessment is first opened — a ONE-TIME initialization
 * hint only, never an ongoing authority (see resolveAssessmentDiplomaScope,
 * and the fix for the "selecting a Group re-locks the Diploma" bug: once
 * explicitDiplomaId is set — whether by this seed or by the user's own
 * pick — it is never recomputed from groups/rows again). Priority: existing
 * assigned groups if they already agree on one diploma, then existing
 * blueprint rows if they agree on one diploma. Returns '' when there is
 * nothing to seed from, OR when either dimension is already mixed — a mixed
 * assessment is never auto-resolved to one diploma, even for initialization
 * (resolveAssessmentDiplomaScope surfaces that as 'mixed' instead).
 */
export function deriveInitialExplicitDiplomaId({ groups, structures, rows, topics }) {
  const groupScope = deriveDiplomaScopeFromGroups(groups, structures)
  if (groupScope.type === 'single') return groupScope.diplomaId

  const rowScope = deriveDiplomaScopeFromBlueprintRows(rows, topics)
  if (rowScope.type === 'single') return rowScope.diplomaId

  return ''
}

/**
 * The single source of truth for Assessment Builder's active Diploma scope
 * — shared by BOTH Groups and Topics (see the audit: "no separate Group
 * Diploma, no separate Topic Diploma"). Role-aware, matching the fix for
 * the Academic Administrator diploma-locking bug:
 *   - Instructor: `inferredDiplomaId` (their academic_scope — computed by
 *     the caller, see deriveInferredDiplomaId) is always authoritative and
 *     read-only. Instructor never has an explicit pick at all.
 *   - Academic Administrator (or any non-instructor): `explicitDiplomaId`
 *     is authoritative the moment it is set — by the caller's one-time
 *     initialization (see deriveInitialExplicitDiplomaId) or by the user's
 *     own selection — and is NEVER overridden by groups or rows changing
 *     afterward. This is the actual fix: previously, group-derived
 *     inference was recomputed on every render regardless of role, so
 *     assigning a Group under an explicitly-chosen Diploma silently
 *     converted the screen into read-only "auto-detected" mode.
 *   - With no explicit pick yet (before initialization runs, or a
 *     genuinely blank assessment), groups/rows are only consulted to
 *     detect 'mixed' — never to silently resolve to one diploma; that
 *     resolution is the seeding helper's job, run once, by the caller.
 */
export function resolveAssessmentDiplomaScope({
  activeRole,
  inferredDiplomaId,
  explicitDiplomaId,
  rows,
  topics,
  groups,
  structures,
}) {
  if (activeRole === 'instructor') {
    return { source: 'inferred-scope', diplomaId: inferredDiplomaId || '', mixedFrom: [] }
  }

  if (explicitDiplomaId) {
    return { source: 'explicit', diplomaId: explicitDiplomaId, mixedFrom: [] }
  }

  const groupScope = deriveDiplomaScopeFromGroups(groups, structures)
  const rowScope = deriveDiplomaScopeFromBlueprintRows(rows, topics)

  const mixedFrom = []
  if (groupScope.type === 'mixed') mixedFrom.push('groups')
  if (rowScope.type === 'mixed') mixedFrom.push('rows')

  if (mixedFrom.length > 0) {
    return { source: 'mixed', diplomaId: null, mixedFrom }
  }

  return { source: 'explicit', diplomaId: '', mixedFrom: [] }
}

/**
 * Blueprint rows that do NOT belong to `diplomaId` — the exact set a
 * diploma-change confirmation would remove. A row whose topic can't be
 * resolved at all is never reported as incompatible: safer to leave an
 * unverifiable row alone than to force-remove it on a guess.
 */
export function rowsIncompatibleWithDiploma(rows, topics, diplomaId) {
  const list = Array.isArray(rows) ? rows : []
  if (!diplomaId) return []

  const topicMap = new Map((Array.isArray(topics) ? topics : []).map((topic) => [String(topic.id), topic]))

  return list.filter((row) => {
    const topic = topicMap.get(String(row?.topic_id))
    if (!topic?.diploma_node_id) return false
    return String(topic.diploma_node_id) !== String(diplomaId)
  })
}

/**
 * Modules/topics available for a given diploma — replaces the previous
 * "no diploma / nothing matched → silently show everything" fallback (the
 * exact bug the audit identified) with "no diploma / nothing matched →
 * empty". Preserves the existing modules-with-topics-fallback architecture:
 * when no AI-ready modules exist at all, the raw topic taxonomy is offered
 * instead, scoped to the same diploma. Matching is on `diploma_node_id`
 * alone — the AcademicModuleController normalization fix already lands this
 * reliably (see the Question Bank audit/implementation), so the slug/title
 * guessing this frontend previously duplicated is no longer needed here.
 */
export function filterModulesByDiploma(modules, topics, diplomaId) {
  if (!diplomaId) return []

  const moduleList = Array.isArray(modules) ? modules : []
  const topicList = Array.isArray(topics) ? topics : []

  if (moduleList.length === 0) {
    return topicList.filter((topic) => String(topic.diploma_node_id) === String(diplomaId))
  }

  return moduleList.filter((module) => String(module.diploma_node_id || '') === String(diplomaId))
}

/**
 * The exact request body SaveBlueprintRequest validates — moved out of
 * AssessmentBuilder.jsx unchanged (same fields, same computation) so it's
 * directly testable. Never touch this to add diploma_id or group_ids:
 * diploma is UI/inferred scope only, and groups persist through the
 * Assessment settings endpoint, never through the blueprint (see the audit).
 */
export function buildBlueprintPayload(blueprint) {
  return {
    total_marks: Number(blueprint.total_marks),
    rows: blueprint.rows.map((row) => ({
      ...row,
      easy_count: Number(row.easy_count),
      medium_count: Number(row.medium_count),
      hard_count: Number(row.hard_count),
      session_ids: Array.isArray(row.session_ids) ? row.session_ids : [],
    })),
    type_counts: blueprint.type_counts.map((row) => ({ ...row, item_count: Number(row.item_count) })),
  }
}
