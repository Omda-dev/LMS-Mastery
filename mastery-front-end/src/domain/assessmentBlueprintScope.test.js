import { describe, expect, it } from 'vitest'
import {
  buildBlueprintPayload,
  deriveDiplomaScopeFromBlueprintRows,
  deriveDiplomaScopeFromGroups,
  deriveInferredDiplomaId,
  deriveInitialExplicitDiplomaId,
  filterModulesByDiploma,
  groupsForDiploma,
  groupsIncompatibleWithDiploma,
  resolveAssessmentDiplomaScope,
  rowsIncompatibleWithDiploma,
} from './assessmentBlueprintScope'

const topics = [
  { id: 't1', name: 'Topic A1', diploma_node_id: 'A' },
  { id: 't2', name: 'Topic A2', diploma_node_id: 'A' },
  { id: 't3', name: 'Topic B1', diploma_node_id: 'B' },
]

const row = (topic_id) => ({ topic_id, easy_count: 1, medium_count: 0, hard_count: 0, session_ids: [] })
const group = (id) => ({ id })

const structures = [
  { id: 'A', title: 'Full Stack', groups: [{ id: 'g1', name: 'Group A1' }, { id: 'g3', name: 'Group A2' }] },
  { id: 'B', title: 'Web Development', groups: [{ id: 'g2', name: 'Group B1' }] },
]

describe('deriveInferredDiplomaId', () => {
  it('Instructor with academic_scope → inferred diploma', () => {
    const user = { academic_scope: { diploma_node_id: 'A' } }
    expect(deriveInferredDiplomaId({ activeRole: 'instructor', user, selectedGroups: [], structures })).toBe('A')
  })

  it('Instructor falls back through academic_scopes[0] with no primary academic_scope object', () => {
    const user = { academic_scopes: [{ diploma_node_id: 'B' }] }
    expect(deriveInferredDiplomaId({ activeRole: 'instructor', user, selectedGroups: [], structures })).toBe('B')
  })

  it('Academic Administrator with the SAME academic_scope data must NOT be auto-locked by user scope', () => {
    const user = { academic_scope: { diploma_node_id: 'A' }, academic_scopes: [{ diploma_node_id: 'A' }] }
    expect(deriveInferredDiplomaId({ activeRole: 'academic_administrator', user, selectedGroups: [], structures })).toBeNull()
  })

  it('Academic Administrator + no groups + no rows → nothing inferred (explicit Diploma mode)', () => {
    const user = { academic_scope: { diploma_node_id: 'A' } }
    expect(deriveInferredDiplomaId({ activeRole: 'academic_administrator', user, selectedGroups: [], structures })).toBeNull()
  })

  it('Academic Administrator + assigned group → group diploma is still inferred, ignoring any user scope', () => {
    const user = { academic_scope: { diploma_node_id: 'Z' } } // must never be consulted for this role
    expect(deriveInferredDiplomaId({ activeRole: 'academic_administrator', user, selectedGroups: [group('g2')], structures })).toBe('B')
  })

  it('Instructor + assigned group also resolves via the same group-inference path', () => {
    expect(deriveInferredDiplomaId({ activeRole: 'instructor', user: {}, selectedGroups: [group('g1')], structures })).toBe('A')
  })

  it('multiple groups already agreeing on one diploma still resolve to it', () => {
    expect(deriveInferredDiplomaId({ activeRole: 'academic_administrator', user: {}, selectedGroups: [group('g1'), group('g3')], structures })).toBe('A')
  })

  it('groups spanning multiple diplomas are NOT resolved by arbitrarily picking the first one', () => {
    // g1 → A, g2 → B: the old code (selected.groups[0]) would have silently picked A.
    expect(deriveInferredDiplomaId({ activeRole: 'academic_administrator', user: {}, selectedGroups: [group('g1'), group('g2')], structures })).toBeNull()
  })

  it('returns null when nothing can be inferred for either role', () => {
    expect(deriveInferredDiplomaId({ activeRole: 'academic_administrator', user: {}, selectedGroups: [], structures })).toBeNull()
    expect(deriveInferredDiplomaId({ activeRole: 'instructor', user: {}, selectedGroups: [], structures })).toBeNull()
  })
})

describe('groupsForDiploma', () => {
  it('returns the groups nested under that diploma in structures', () => {
    expect(groupsForDiploma(structures, 'A')).toEqual([{ id: 'g1', name: 'Group A1' }, { id: 'g3', name: 'Group A2' }])
    expect(groupsForDiploma(structures, 'B')).toEqual([{ id: 'g2', name: 'Group B1' }])
  })

  it('no diploma id → no groups at all', () => {
    expect(groupsForDiploma(structures, '')).toEqual([])
  })

  it('a diploma not present in structures → empty, not an error', () => {
    expect(groupsForDiploma(structures, 'does-not-exist')).toEqual([])
  })

  it('switching diploma never leaks the previous diploma\'s groups into the new candidate list', () => {
    const forA = groupsForDiploma(structures, 'A')
    const forB = groupsForDiploma(structures, 'B')
    expect(forA.some((g) => forB.some((other) => other.id === g.id))).toBe(false)
    // A fresh call for A again is unaffected by having just computed B —
    // there is no cached/stale candidate list anywhere in this function.
    expect(groupsForDiploma(structures, 'A')).toEqual(forA)
  })
})

describe('deriveDiplomaScopeFromGroups', () => {
  it('empty groups → no derived diploma', () => {
    expect(deriveDiplomaScopeFromGroups([], structures)).toEqual({ type: 'none', diplomaId: '' })
  })

  it('groups all from Diploma A → single, A', () => {
    expect(deriveDiplomaScopeFromGroups([group('g1'), group('g3')], structures)).toEqual({ type: 'single', diplomaId: 'A' })
  })

  it('groups from A + B → mixed', () => {
    expect(deriveDiplomaScopeFromGroups([group('g1'), group('g2')], structures)).toEqual({ type: 'mixed', diplomaId: null })
  })

  it('an unresolvable legacy group id is handled safely (never throws, contributes nothing)', () => {
    expect(deriveDiplomaScopeFromGroups([group('does-not-exist')], structures)).toEqual({ type: 'none', diplomaId: '' })
    expect(deriveDiplomaScopeFromGroups([group('g1'), group('does-not-exist')], structures)).toEqual({ type: 'single', diplomaId: 'A' })
  })
})

describe('groupsIncompatibleWithDiploma', () => {
  it('reports nothing to remove when there is nothing to change against', () => {
    expect(groupsIncompatibleWithDiploma([], structures, 'A')).toEqual([])
    expect(groupsIncompatibleWithDiploma([group('g1')], structures, '')).toEqual([])
  })

  it('selecting a diploma with zero assigned groups needs no confirmation', () => {
    expect(groupsIncompatibleWithDiploma([], structures, 'B')).toEqual([])
  })

  it('reports exactly the groups that belong to a different diploma', () => {
    const groups = [group('g1'), group('g2')]
    expect(groupsIncompatibleWithDiploma(groups, structures, 'A')).toEqual([group('g2')])
  })

  it('leaves compatible groups out of the incompatible set (implicitly preserved)', () => {
    const groups = [group('g1'), group('g3'), group('g2')]
    const incompatible = groupsIncompatibleWithDiploma(groups, structures, 'A')
    expect(incompatible.map((g) => g.id)).toEqual(['g2'])
  })

  it('never flags an unresolvable legacy group as incompatible', () => {
    expect(groupsIncompatibleWithDiploma([group('does-not-exist')], structures, 'A')).toEqual([])
  })
})

describe('deriveDiplomaScopeFromBlueprintRows', () => {
  it('empty rows → no derived diploma', () => {
    expect(deriveDiplomaScopeFromBlueprintRows([], topics)).toEqual({ type: 'none', diplomaId: '' })
  })

  it('rows all from Diploma A → single, A', () => {
    expect(deriveDiplomaScopeFromBlueprintRows([row('t1'), row('t2')], topics)).toEqual({ type: 'single', diplomaId: 'A' })
  })

  it('rows from A + B → mixed', () => {
    expect(deriveDiplomaScopeFromBlueprintRows([row('t1'), row('t3')], topics)).toEqual({ type: 'mixed', diplomaId: null })
  })

  it('an unknown topic_id is handled safely (never throws, contributes nothing)', () => {
    expect(deriveDiplomaScopeFromBlueprintRows([row('does-not-exist')], topics)).toEqual({ type: 'none', diplomaId: '' })
    // Mixed with one resolvable + one unresolvable row: still resolves to single.
    expect(deriveDiplomaScopeFromBlueprintRows([row('t1'), row('does-not-exist')], topics)).toEqual({ type: 'single', diplomaId: 'A' })
  })
})

describe('deriveInitialExplicitDiplomaId', () => {
  it('seeds from single-diploma assigned groups first', () => {
    expect(deriveInitialExplicitDiplomaId({ groups: [group('g1'), group('g3')], structures, rows: [], topics })).toBe('A')
  })

  it('groups take priority over rows when both are single-diploma but disagree', () => {
    expect(deriveInitialExplicitDiplomaId({ groups: [group('g2')], structures, rows: [row('t1')], topics })).toBe('B')
  })

  it('falls back to single-diploma blueprint rows when no groups are assigned', () => {
    expect(deriveInitialExplicitDiplomaId({ groups: [], structures, rows: [row('t1'), row('t2')], topics })).toBe('A')
  })

  it('never auto-resolves a mixed assessment, even for seeding — groups mixed', () => {
    expect(deriveInitialExplicitDiplomaId({ groups: [group('g1'), group('g2')], structures, rows: [], topics })).toBe('')
  })

  it('never auto-resolves a mixed assessment, even for seeding — rows mixed', () => {
    expect(deriveInitialExplicitDiplomaId({ groups: [], structures, rows: [row('t1'), row('t3')], topics })).toBe('')
  })

  it('returns empty when there is nothing at all to seed from', () => {
    expect(deriveInitialExplicitDiplomaId({ groups: [], structures, rows: [], topics })).toBe('')
  })
})

describe('resolveAssessmentDiplomaScope', () => {
  it('Instructor: inferred scope is always authoritative and read-only, regardless of groups/rows/explicit', () => {
    expect(resolveAssessmentDiplomaScope({
      activeRole: 'instructor', inferredDiplomaId: 'A', explicitDiplomaId: 'B', rows: [row('t3')], topics, groups: [group('g2')], structures,
    })).toEqual({ source: 'inferred-scope', diplomaId: 'A', mixedFrom: [] })
  })

  it('Instructor: an empty inferred diploma still reports inferred-scope (never falls through to explicit)', () => {
    expect(resolveAssessmentDiplomaScope({
      activeRole: 'instructor', inferredDiplomaId: '', explicitDiplomaId: '', rows: [row('t1'), row('t2')], topics, groups: [], structures,
    })).toEqual({ source: 'inferred-scope', diplomaId: '', mixedFrom: [] })
  })

  it('Academic Administrator: THE CORE FIX — an explicit pick remains authoritative even though groups now resolve to the same single diploma (selecting a Group must never re-lock the Diploma)', () => {
    expect(resolveAssessmentDiplomaScope({
      activeRole: 'academic_administrator', inferredDiplomaId: 'A', explicitDiplomaId: 'A', rows: [], topics, groups: [group('g1')], structures,
    })).toEqual({ source: 'explicit', diplomaId: 'A', mixedFrom: [] })
  })

  it('Academic Administrator: an explicit pick is authoritative even when groups/rows would resolve to a DIFFERENT diploma', () => {
    expect(resolveAssessmentDiplomaScope({
      activeRole: 'academic_administrator', inferredDiplomaId: null, explicitDiplomaId: 'A', rows: [row('t3')], topics, groups: [group('g2')], structures,
    })).toEqual({ source: 'explicit', diplomaId: 'A', mixedFrom: [] })
  })

  it('Academic Administrator: with no explicit pick yet, groups/rows are consulted ONLY to detect mixed — never to auto-resolve a single diploma', () => {
    expect(resolveAssessmentDiplomaScope({
      activeRole: 'academic_administrator', inferredDiplomaId: null, explicitDiplomaId: '', rows: [], topics, groups: [group('g1'), group('g3')], structures,
    })).toEqual({ source: 'explicit', diplomaId: '', mixedFrom: [] })
  })

  it('Academic Administrator: reports mixed (from rows) when rows span diplomas and nothing has been explicitly picked yet', () => {
    expect(resolveAssessmentDiplomaScope({
      activeRole: 'academic_administrator', inferredDiplomaId: null, explicitDiplomaId: '', rows: [row('t1'), row('t3')], topics, groups: [], structures,
    })).toEqual({ source: 'mixed', diplomaId: null, mixedFrom: ['rows'] })
  })

  it('Academic Administrator: reports mixed (from groups) when groups span diplomas and nothing has been explicitly picked yet', () => {
    expect(resolveAssessmentDiplomaScope({
      activeRole: 'academic_administrator', inferredDiplomaId: null, explicitDiplomaId: '', rows: [], topics, groups: [group('g1'), group('g2')], structures,
    })).toEqual({ source: 'mixed', diplomaId: null, mixedFrom: ['groups'] })
  })

  it('Academic Administrator: reports mixed from BOTH when groups and rows each independently span diplomas', () => {
    expect(resolveAssessmentDiplomaScope({
      activeRole: 'academic_administrator', inferredDiplomaId: null, explicitDiplomaId: '', rows: [row('t1'), row('t3')], topics, groups: [group('g1'), group('g2')], structures,
    })).toEqual({ source: 'mixed', diplomaId: null, mixedFrom: ['groups', 'rows'] })
  })

  it('Academic Administrator: an explicit pick resolves a mixed scope regardless of whether groups, rows, or both caused it', () => {
    expect(resolveAssessmentDiplomaScope({
      activeRole: 'academic_administrator', inferredDiplomaId: null, explicitDiplomaId: 'B', rows: [row('t1'), row('t3')], topics, groups: [group('g1'), group('g2')], structures,
    })).toEqual({ source: 'explicit', diplomaId: 'B', mixedFrom: [] })
  })

  it('Academic Administrator: requires an explicit pick when nothing at all is assigned yet', () => {
    expect(resolveAssessmentDiplomaScope({
      activeRole: 'academic_administrator', inferredDiplomaId: null, explicitDiplomaId: '', rows: [], topics, groups: [], structures,
    })).toEqual({ source: 'explicit', diplomaId: '', mixedFrom: [] })
    expect(resolveAssessmentDiplomaScope({
      activeRole: 'academic_administrator', inferredDiplomaId: null, explicitDiplomaId: 'A', rows: [], topics, groups: [], structures,
    })).toEqual({ source: 'explicit', diplomaId: 'A', mixedFrom: [] })
  })
})

describe('rowsIncompatibleWithDiploma', () => {
  it('reports no rows to remove when there is nothing to change against', () => {
    expect(rowsIncompatibleWithDiploma([], topics, 'A')).toEqual([])
    expect(rowsIncompatibleWithDiploma([row('t1')], topics, '')).toEqual([])
  })

  it('selecting a diploma with empty rows needs no confirmation (nothing incompatible)', () => {
    expect(rowsIncompatibleWithDiploma([], topics, 'B')).toEqual([])
  })

  it('reports exactly the rows that belong to a different diploma', () => {
    const rows = [row('t1'), row('t3')]
    const incompatible = rowsIncompatibleWithDiploma(rows, topics, 'A')
    expect(incompatible).toEqual([row('t3')])
  })

  it('leaves compatible rows out of the incompatible set', () => {
    const rows = [row('t1'), row('t2'), row('t3')]
    const incompatible = rowsIncompatibleWithDiploma(rows, topics, 'A')
    expect(incompatible.map((r) => r.topic_id)).toEqual(['t3'])
    // t1/t2 (compatible) are never included, i.e. implicitly "preserved".
    expect(incompatible.some((r) => r.topic_id === 't1' || r.topic_id === 't2')).toBe(false)
  })

  it('never flags a row with an unresolvable topic as incompatible', () => {
    expect(rowsIncompatibleWithDiploma([row('does-not-exist')], topics, 'A')).toEqual([])
  })
})

describe('filterModulesByDiploma', () => {
  it('no diploma id → no options at all (the fix — no more "show everything")', () => {
    expect(filterModulesByDiploma([{ id: 'm1', diploma_node_id: 'A' }], topics, '')).toEqual([])
    expect(filterModulesByDiploma([], topics, '')).toEqual([])
  })

  it('filters modules to the exact diploma when modules exist', () => {
    const modules = [
      { id: 'm1', name: 'Module A', diploma_node_id: 'A' },
      { id: 'm2', name: 'Module B', diploma_node_id: 'B' },
    ]
    expect(filterModulesByDiploma(modules, topics, 'A')).toEqual([modules[0]])
  })

  it('a diploma with zero matching modules returns empty, not every module', () => {
    const modules = [{ id: 'm1', name: 'Module B', diploma_node_id: 'B' }]
    expect(filterModulesByDiploma(modules, topics, 'A')).toEqual([])
  })

  it('falls back to the topic taxonomy, scoped to the diploma, when no modules exist at all', () => {
    expect(filterModulesByDiploma([], topics, 'A')).toEqual([topics[0], topics[1]])
    expect(filterModulesByDiploma([], topics, 'B')).toEqual([topics[2]])
  })
})

describe('buildBlueprintPayload', () => {
  it('never includes a diploma_id or group_ids key anywhere in the payload', () => {
    const blueprint = {
      total_marks: '10',
      rows: [{ topic_id: 't1', easy_count: '1', medium_count: '0', hard_count: '0', session_ids: ['1_1'] }],
      type_counts: [{ question_type: 'single_choice', item_count: '1' }],
    }
    const payload = buildBlueprintPayload(blueprint)

    expect(payload).not.toHaveProperty('diploma_id')
    expect(payload).not.toHaveProperty('group_ids')
    expect(Object.keys(payload.rows[0])).not.toContain('diploma_id')
    expect(payload.rows[0]).toEqual({ topic_id: 't1', easy_count: 1, medium_count: 0, hard_count: 0, session_ids: ['1_1'] })
    expect(payload.total_marks).toBe(10)
    expect(payload.type_counts).toEqual([{ question_type: 'single_choice', item_count: 1 }])
  })
})
