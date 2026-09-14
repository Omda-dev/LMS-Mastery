// The rule vocabulary the backend accepts for automatic Smart Groups, mirroring
// SmartGroupConditionFieldEnum, SmartGroupConditionOperatorEnum and
// SmartGroupLogicalOperatorEnum. Anything outside these lists is rejected with
// 422, so the UI only ever offers what the server will take.

// `scoped: true` means SmartGroupRuleEvaluator filters mastery_scores by
// topic_id for this field. The other three compare aggregates over attempts and
// ignore topic_id entirely — asking for a topic there would imply a filter that
// never happens.
export const RULE_FIELDS = Object.freeze([
  { key: 'mastery', label: 'Topic mastery', kind: 'percent', scoped: true, unit: '%' },
  { key: 'topic_mastery', label: 'Topic mastery (alias)', kind: 'percent', scoped: true, unit: '%' },
  { key: 'mastery_band', label: 'Mastery band', kind: 'band', scoped: true },
  { key: 'attempt_count', label: 'Submitted attempts', kind: 'count', scoped: false },
  { key: 'last_score', label: 'Best attempt score', kind: 'percent', scoped: false, unit: '%' },
  { key: 'last_activity_at', label: 'Last activity', kind: 'date', scoped: false },
])

export const RULE_OPERATORS = Object.freeze([
  { key: '<', label: 'is less than' },
  { key: '<=', label: 'is at most' },
  { key: '>', label: 'is greater than' },
  { key: '>=', label: 'is at least' },
  { key: '=', label: 'is' },
  { key: '!=', label: 'is not' },
])

// A band is a label, not a magnitude: '<' on it would compare strings in SQL and
// quietly return something nobody meant, so only equality is offered.
export const BAND_OPERATORS = Object.freeze(
  RULE_OPERATORS.filter((entry) => entry.key === '=' || entry.key === '!='),
)

export const MASTERY_BANDS = Object.freeze([
  { key: 'not_started', label: 'Not started' },
  { key: 'insufficient_data', label: 'Insufficient data' },
  { key: 'weak', label: 'Weak' },
  { key: 'developing', label: 'Developing' },
  { key: 'strong', label: 'Strong' },
])

export const LOGICAL_OPERATORS = Object.freeze([
  { key: 'AND', label: 'Match every condition' },
  { key: 'OR', label: 'Match any condition' },
])

// A group is a cohort, never a single student. The backend refuses fewer than
// this with 422; the form refuses first so nobody waits for a round trip.
export const MIN_GROUP_STUDENTS = 2

export const fieldFor = (field) => RULE_FIELDS.find((entry) => entry.key === field) ?? null

export const fieldKind = (field) => fieldFor(field)?.kind ?? 'percent'

export const fieldIsScoped = (field) => fieldFor(field)?.scoped ?? false

export const operatorsFor = (field) => (fieldKind(field) === 'band' ? BAND_OPERATORS : RULE_OPERATORS)

const newKey = () =>
  globalThis.crypto?.randomUUID?.() ?? `c-${Date.now()}-${Math.random().toString(16).slice(2)}`

export const createCondition = () => ({
  key: newKey(),
  field: 'mastery',
  operator: '<',
  value: '60',
  topic_id: '',
})

/**
 * Keeps a condition coherent after its field changes: a value or operator that
 * made sense for a percentage is meaningless for a band or a date, so both are
 * reset to a valid default for the new field rather than left to fail at 422.
 */
export function changeField(condition, field) {
  const kind = fieldKind(field)
  const allowed = operatorsFor(field)
  const operator = allowed.some((entry) => entry.key === condition.operator)
    ? condition.operator
    : allowed[0].key

  let value = condition.value
  if (kind !== fieldKind(condition.field)) {
    if (kind === 'band') value = 'weak'
    else if (kind === 'date') value = ''
    else if (kind === 'count') value = '1'
    else value = '60'
  }

  return {
    ...condition,
    field,
    operator,
    value,
    topic_id: fieldIsScoped(field) ? condition.topic_id : '',
  }
}

/**
 * Returns the first problem with a condition, or '' when it is usable.
 * Per-condition so the form can mark the offending row rather than reject the
 * whole rule with one vague message.
 *
 * `groupTopicId` is the topic chosen for the group: the store endpoint copies it
 * into any condition that left topic_id empty, so a scoped condition is complete
 * as long as one of the two is set.
 */
export function validateCondition(condition, groupTopicId = '') {
  const field = fieldFor(condition.field)
  if (!field) return 'Choose what to measure.'
  if (!operatorsFor(condition.field).some((entry) => entry.key === condition.operator)) {
    return 'Choose a comparison.'
  }
  if (field.scoped && !condition.topic_id && !groupTopicId) {
    return 'Pick a topic for this condition, or set one for the group.'
  }

  const raw = String(condition.value ?? '').trim()
  if (raw === '') return 'Enter a value to compare against.'

  if (field.kind === 'band') {
    return MASTERY_BANDS.some((entry) => entry.key === raw) ? '' : 'Choose a mastery band.'
  }

  if (field.kind === 'date') {
    return Number.isNaN(new Date(raw).getTime()) ? 'Enter a valid date.' : ''
  }

  const numeric = Number(raw)
  if (!Number.isFinite(numeric)) return 'The value must be a number.'
  if (field.kind === 'percent' && (numeric < 0 || numeric > 100)) {
    return 'Use a percentage between 0 and 100.'
  }
  if (field.kind === 'count' && (numeric < 0 || !Number.isInteger(numeric))) {
    return 'Attempts must be a whole number, 0 or more.'
  }
  return ''
}

export function conditionProblems(conditions, groupTopicId = '') {
  return conditions.reduce((problems, condition) => {
    const problem = validateCondition(condition, groupTopicId)
    if (problem) problems[condition.key] = problem
    return problems
  }, {})
}

export function validateRule(operator, conditions, groupTopicId = '') {
  if (!LOGICAL_OPERATORS.some((entry) => entry.key === operator)) {
    return 'Choose how the conditions combine.'
  }
  if (!conditions.length) return 'Add at least one condition.'
  return conditions.map((condition) => validateCondition(condition, groupTopicId)).find(Boolean) || ''
}

/**
 * Shapes the rule the way the API expects: the editor own `key` is dropped,
 * numeric fields are sent as numbers rather than the input string, and the group
 * topic is filled in locally. Preview does not backfill topic_id the way store
 * does, so doing it here keeps the two paths matching the same students.
 */
export function buildRulePayload(operator, conditions, groupTopicId = '') {
  return {
    operator,
    conditions: conditions.map((condition) => {
      const field = fieldFor(condition.field)
      const raw = String(condition.value ?? '').trim()
      const payload = {
        field: condition.field,
        operator: condition.operator,
        value: field?.kind === 'band' || field?.kind === 'date' ? raw : Number(raw),
      }
      if (field?.scoped) payload.topic_id = condition.topic_id || groupTopicId
      return payload
    }),
  }
}

/** Renders a stored rule_definition as a sentence, for the group card. */
export function describeRule(ruleDefinition, topicName = () => '') {
  const conditions = Array.isArray(ruleDefinition?.conditions) ? ruleDefinition.conditions : []
  if (!conditions.length) return ''

  const joiner = String(ruleDefinition?.operator || 'AND').toUpperCase() === 'OR' ? ' or ' : ' and '

  return conditions
    .map((condition) => {
      const field = fieldFor(condition.field)
      const label = field?.label ?? condition.field
      const operator = RULE_OPERATORS.find((entry) => entry.key === condition.operator)?.label
        ?? condition.operator
      const topic = field?.scoped ? topicName(condition.topic_id) : ''
      const value = field?.kind === 'band'
        ? MASTERY_BANDS.find((entry) => entry.key === condition.value)?.label ?? condition.value
        : `${condition.value}${field?.unit ?? ''}`
      return `${label}${topic ? ` in ${topic}` : ''} ${operator} ${value}`
    })
    .join(joiner)
}
