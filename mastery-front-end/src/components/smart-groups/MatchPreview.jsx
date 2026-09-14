import { Users } from 'lucide-react'
import { MIN_GROUP_STUDENTS } from './smartGroupRules'

/**
 * Shows who the current rule matches, so the instructor sees the roster before
 * the group exists rather than after Academic has been asked to approve it.
 *
 * `preview` is the payload from POST /smart-groups/preview:
 * { matched_count, matching_students: [{ id, full_name, external_id }] }.
 */
export function MatchPreview({ preview, stale }) {
  if (!preview) return null

  const matched = preview.matched_count ?? preview.count ?? 0
  const students = Array.isArray(preview.matching_students) ? preview.matching_students : []
  const short = matched < MIN_GROUP_STUDENTS

  return (
    <div className={`rounded-xl border p-3 ${short ? 'border-amber-200 bg-amber-50' : 'border-mint-200 bg-mint-50'}`}>
      <div className="flex items-center gap-2">
        <Users size={14} className={short ? 'text-amber-600' : 'text-mint-600'} />
        <p className={`text-xs font-bold ${short ? 'text-amber-800' : 'text-mint-800'}`}>
          {matched} student{matched === 1 ? '' : 's'} match this rule
        </p>
      </div>

      {short && (
        <p className="mt-1 text-[11px] font-semibold text-amber-700">
          A group needs at least {MIN_GROUP_STUDENTS}. Loosen a condition or switch to OR.
        </p>
      )}

      {stale && (
        <p className="mt-1 text-[11px] font-semibold text-slate-500">
          The rule changed since this preview — run it again to see the current match.
        </p>
      )}

      {!!students.length && (
        <div className="mt-2 flex max-h-40 flex-wrap gap-1.5 overflow-y-auto">
          {students.map((student) => (
            <span
              key={student.id}
              className="inline-flex items-center gap-1.5 rounded-lg border border-white bg-white/70 px-2 py-1 text-[11px] font-semibold text-slate-700"
            >
              {student.full_name}
              {student.external_id && (
                <span className="text-[9px] font-bold text-slate-400">{student.external_id}</span>
              )}
            </span>
          ))}
        </div>
      )}
    </div>
  )
}

export default MatchPreview
