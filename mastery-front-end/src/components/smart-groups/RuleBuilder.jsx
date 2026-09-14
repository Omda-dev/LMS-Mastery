import { Plus, Trash2 } from 'lucide-react'
import { inputClass } from '../../pages/InstructorShared'
import {
  LOGICAL_OPERATORS,
  MASTERY_BANDS,
  RULE_FIELDS,
  changeField,
  createCondition,
  fieldFor,
  operatorsFor,
} from './smartGroupRules'

const selectClass = `${inputClass} mt-0`

/**
 * Edits one automatic-membership rule: a logical operator plus the conditions it
 * joins. Purely controlled — the parent owns the rule so it can preview and
 * submit the same state.
 */
export function RuleBuilder({ operator, conditions, topics, problems = {}, disabled = false, onChange }) {
  const setOperator = (next) => onChange(next, conditions)

  const replace = (key, condition) =>
    onChange(operator, conditions.map((entry) => (entry.key === key ? condition : entry)))

  const patch = (condition, changes) => replace(condition.key, { ...condition, ...changes })

  const add = () => onChange(operator, [...conditions, createCondition()])

  const remove = (key) => onChange(operator, conditions.filter((entry) => entry.key !== key))

  return (
    <div className="space-y-3">
      <label className="block text-xs font-bold text-slate-700">
        How conditions combine
        <select
          value={operator}
          disabled={disabled}
          onChange={(event) => setOperator(event.target.value)}
          className={inputClass}
        >
          {LOGICAL_OPERATORS.map((entry) => (
            <option key={entry.key} value={entry.key}>{entry.label}</option>
          ))}
        </select>
      </label>

      <div className="space-y-2">
        {conditions.map((condition, index) => {
          const field = fieldFor(condition.field)
          const problem = problems[condition.key]
          return (
            <div
              key={condition.key}
              className={`rounded-xl border p-3 ${problem ? 'border-rose-200 bg-rose-50/50' : 'border-slate-200 bg-slate-50/60'}`}
            >
              <div className="mb-2 flex items-center justify-between">
                <span className="text-[10px] font-bold uppercase tracking-wide text-slate-400">
                  {index === 0 ? 'Where' : operator === 'OR' ? 'Or' : 'And'}
                </span>
                {conditions.length > 1 && (
                  <button
                    type="button"
                    disabled={disabled}
                    onClick={() => remove(condition.key)}
                    className="text-slate-400 transition hover:text-rose-600 disabled:opacity-40"
                    aria-label="Remove condition"
                  >
                    <Trash2 size={13} />
                  </button>
                )}
              </div>

              <div className="grid gap-2 sm:grid-cols-2">
                <select
                  value={condition.field}
                  disabled={disabled}
                  onChange={(event) => replace(condition.key, changeField(condition, event.target.value))}
                  className={selectClass}
                  aria-label="Measure"
                >
                  {RULE_FIELDS.map((entry) => (
                    <option key={entry.key} value={entry.key}>{entry.label}</option>
                  ))}
                </select>

                <select
                  value={condition.operator}
                  disabled={disabled}
                  onChange={(event) => patch(condition, { operator: event.target.value })}
                  className={selectClass}
                  aria-label="Comparison"
                >
                  {operatorsFor(condition.field).map((entry) => (
                    <option key={entry.key} value={entry.key}>{entry.label}</option>
                  ))}
                </select>

                {field?.kind === 'band' ? (
                  <select
                    value={condition.value}
                    disabled={disabled}
                    onChange={(event) => patch(condition, { value: event.target.value })}
                    className={selectClass}
                    aria-label="Value"
                  >
                    {MASTERY_BANDS.map((entry) => (
                      <option key={entry.key} value={entry.key}>{entry.label}</option>
                    ))}
                  </select>
                ) : (
                  <input
                    type={field?.kind === 'date' ? 'date' : 'number'}
                    value={condition.value}
                    disabled={disabled}
                    min={field?.kind === 'percent' || field?.kind === 'count' ? 0 : undefined}
                    max={field?.kind === 'percent' ? 100 : undefined}
                    step={field?.kind === 'count' ? 1 : 'any'}
                    onChange={(event) => patch(condition, { value: event.target.value })}
                    className={selectClass}
                    aria-label="Value"
                  />
                )}

                {/* Only the mastery fields are filtered by topic; the attempt
                    aggregates ignore it, so offering the picker there would
                    promise a narrowing that never happens. */}
                {field?.scoped && (
                  <select
                    value={condition.topic_id}
                    disabled={disabled}
                    onChange={(event) => patch(condition, { topic_id: event.target.value })}
                    className={selectClass}
                    aria-label="Topic"
                  >
                    <option value="">Use the group topic</option>
                    {topics.map((topic) => (
                      <option key={topic.id} value={topic.id}>{topic.name || topic.title || topic.id}</option>
                    ))}
                  </select>
                )}
              </div>

              {problem && <p className="mt-2 text-[11px] font-semibold text-rose-700">{problem}</p>}
            </div>
          )
        })}
      </div>

      <button
        type="button"
        disabled={disabled}
        onClick={add}
        className="inline-flex items-center gap-1.5 rounded-xl border border-dashed border-slate-300 px-3 py-2 text-[11px] font-bold text-slate-600 transition hover:border-mint-400 hover:text-mint-700 disabled:opacity-50"
      >
        <Plus size={13} />Add condition
      </button>
    </div>
  )
}

export default RuleBuilder
