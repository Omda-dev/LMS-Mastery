import { BookOpen, Boxes, ChevronDown, ChevronRight, ClipboardList, Database, Play, RefreshCw, TriangleAlert, Users } from 'lucide-react'
import { memo, useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { assembleForms, getAssessmentCoverage, getBankReadiness, getBlueprint, getGroupForms, listForms, listManagedAssessments, updateFormMarks, updateGroupForms, updateManagedAssessment } from '../api/assessmentCore'
import { QuestionAnswerKey } from '../components/question-bank'
import { DetailSkeleton, EmptyState, PageIntro, Panel, Pill, SectionHeader } from '../components/ui'
import { CAPABILITY } from '../context/permissions'
import { isPageAllowed } from '../context/roleNavigation'
import { useUser } from '../context/UserContext'
import { applyOptionOrder, DIFFICULTY_LABELS, QUESTION_TYPE_LABELS } from '../domain/assessment'
import {
  combinedGapRows,
  describeAssemblyFailure,
  describeAwaitingReview,
  describeCombinatorialExhaustionMessage,
  resolveReadinessState,
} from '../domain/assessmentCoverage'
import { describeFormMarksTotal, formatMarks, hasValidPrecision } from '../domain/formMarks'

const ASSESSMENT_TYPE_LABELS = {
  diagnostic_placement: 'Diagnostic Placement', practice_quiz: 'Practice Quiz', session_quiz: 'Session Quiz',
  course_exam: 'Course Exam', diploma_final_exam: 'Diploma Final Exam',
}
const DIFF_ORDER = ['easy', 'medium', 'hard']
const typeLabel = (type) => QUESTION_TYPE_LABELS[type] || type || '—'
const diffLabel = (difficulty) => DIFFICULTY_LABELS[difficulty] || difficulty || '—'
const formName = (form) => `Form ${form.version || form.form_index || '?'}`

// Render-performance fix (Form Assembly render performance): this block is
// always visible in the FormCard header, whether the form is expanded or
// not, so its filter/map work can't be skipped while collapsed without
// changing what's on screen — but `distribution` itself only ever changes
// when `forms` is replaced (assemble/save-marks/reload), never during
// marks-editing keystrokes elsewhere on the page. Wrapping it in memo()
// means those unrelated re-renders skip this component (and its filtering
// work) entirely instead of just skipping the *visible* work.
const DistributionBlock = memo(function DistributionBlock({ distribution }) {
  if (!distribution) return null
  const topics = (distribution.topics || []).filter((t) => t.count > 0)
  const difficulties = DIFF_ORDER.filter((d) => (distribution.difficulties?.[d] || 0) > 0)
  const types = Object.entries(distribution.types || {}).filter(([, count]) => count > 0)

  return (
    <div className="grid gap-3 sm:grid-cols-3">
      <div className="rounded-xl border border-slate-100 bg-slate-50/60 p-3">
        <p className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Topics</p>
        <ul className="mt-2 space-y-1.5 text-[11px] text-slate-600">
          {topics.length ? topics.map((t) => (
            <li key={t.topic_id || t.topic_name} className="flex items-center justify-between gap-3">
              <span className="truncate font-medium">{t.topic_name || (t.topic_id ? `Module #${t.topic_id}` : 'Unknown')}</span>
              <span className="inline-flex min-w-[20px] items-center justify-center rounded-md bg-white px-1.5 py-0.5 text-[11px] font-bold text-ink-950 shadow-xs ring-1 ring-slate-200/60">{t.count}</span>
            </li>
          )) : <li className="text-slate-400">—</li>}
        </ul>
      </div>
      <div className="rounded-xl border border-slate-100 bg-slate-50/60 p-3">
        <p className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Difficulty</p>
        <ul className="mt-2 space-y-1.5 text-[11px] text-slate-600">
          {difficulties.length ? difficulties.map((d) => (
            <li key={d} className="flex items-center justify-between gap-3">
              <span className="font-medium">{diffLabel(d)}</span>
              <span className="inline-flex min-w-[20px] items-center justify-center rounded-md bg-white px-1.5 py-0.5 text-[11px] font-bold text-ink-950 shadow-xs ring-1 ring-slate-200/60">{distribution.difficulties[d]}</span>
            </li>
          )) : <li className="text-slate-400">—</li>}
        </ul>
      </div>
      <div className="rounded-xl border border-slate-100 bg-slate-50/60 p-3">
        <p className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Question types</p>
        <ul className="mt-2 space-y-1.5 text-[11px] text-slate-600">
          {types.length ? types.map(([type, count]) => (
            <li key={type} className="flex items-center justify-between gap-3">
              <span className="font-medium">{typeLabel(type)}</span>
              <span className="inline-flex min-w-[20px] items-center justify-center rounded-md bg-white px-1.5 py-0.5 text-[11px] font-bold text-ink-950 shadow-xs ring-1 ring-slate-200/60">{count}</span>
            </li>
          )) : <li className="text-slate-400">—</li>}
        </ul>
      </div>
    </div>
  )
})

// Manual Override of AI-Allocated Question Marks: `editing` swaps the
// read-only "N marks" span for a numeric input — the exact question text
// above it never moves, so the reviewer keeps seeing what they're pricing.
//
// Render-performance fix: memoized so a keystroke in ONE question's marks
// input (which only changes that item's own `value` prop) doesn't also
// re-render every other question on the form. `onChangeValue` is the
// stable `changeMarkValue` reference from FormAssembly (see its
// useCallback below); `item`/`editing`/`value` are the only props that
// ever genuinely change for a given question.
const FormQuestion = memo(function FormQuestion({ item, editing, value, onChangeValue }) {
  const options = applyOptionOrder(item.options, item.option_order)
  const showDeliveredOrder = Array.isArray(item.option_order) && item.option_order.length > 0 && options.length > 0
  const nonApproved = item.snapshot_status && item.snapshot_status !== 'approved'
  const invalid = editing && (value === '' || Number(value) < 0 || !hasValidPrecision(value))

  return (
    <div className="rounded-xl border border-slate-200 bg-white p-3">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <p className="text-sm font-semibold leading-5 text-ink-950">
          <span className="mr-2 text-xs font-bold text-slate-400">{item.position}.</span>
          {item.content || '(no content frozen)'}
        </p>
        {editing ? (
          <input
            type="number"
            min="0"
            step="0.01"
            value={value}
            onChange={(event) => onChangeValue(item.id, event.target.value)}
            aria-label={`Marks for question ${item.position}`}
            className={`w-24 shrink-0 rounded-lg border px-2 py-1.5 text-right text-xs font-bold outline-none focus:border-mint-400 ${invalid ? 'border-rose-300 bg-rose-50 text-rose-700' : 'border-slate-200'}`}
          />
        ) : (
          <span className="shrink-0 text-[11px] font-bold text-slate-500">{item.points} {item.points === 1 ? 'mark' : 'marks'}</span>
        )}
      </div>
      <div className="mt-2 flex flex-wrap gap-1.5 text-[10px]">
        <Pill tone="slate">{typeLabel(item.type)}</Pill>
        <Pill tone="slate">{diffLabel(item.difficulty)}</Pill>
        {item.topic_name && <Pill tone="slate">{item.topic_name}</Pill>}
        {item.source && <Pill tone={item.source === 'ai' ? 'violet' : 'slate'}>{item.source}</Pill>}
        {nonApproved && <Pill tone="rose">snapshot: {item.snapshot_status}</Pill>}
      </div>

      {showDeliveredOrder && (
        <div className="mt-2">
          <p className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Options as delivered</p>
          <ol className="mt-1 list-decimal space-y-0.5 pl-5 text-xs text-slate-600">
            {options.map((option, index) => <li key={`${index}-${String(option)}`}>{String(option)}</li>)}
          </ol>
        </div>
      )}

      {'answer' in item && (
        <div className="mt-3 border-t border-slate-100 pt-3">
          <QuestionAnswerKey type={item.type} answer={item.answer} explanation={item.explanation} />
          {item.type === 'code' && (
            <p className="mt-1 text-[10px] text-slate-400">Code reference/rubric is not captured in the form snapshot.</p>
          )}
        </div>
      )}
    </div>
  )
})

// Manual Override of AI-Allocated Question Marks: the edit-mode controls
// (Edit marks / running total / Save / Cancel) live inside the expanded
// section, right above the question list they act on. `canEditMarks` is a
// role-level frontend gate (mirrors canAssemble's own pattern below) — the
// backend's Gate::authorize('update', $assessment) remains the authoritative
// check regardless of what this button shows (same accepted pattern as
// locked_by_attempts itself: a frontend hint, never the real guard).
//
// Render-performance fix: memoized so editing marks on ONE form doesn't
// re-render every OTHER FormCard in the list. This only helps because
// FormAssembly now passes stable callback references (toggleForm,
// startEditingMarks, changeMarkValue, saveMarks, cancelEditingMarks are all
// useCallback'd below) — a non-editing form's props are therefore
// unchanged from one keystroke-triggered FormAssembly render to the next,
// so memo() correctly skips re-rendering it. `onToggle`/`onStartEdit`/
// `onSave` are now the stable top-level handlers themselves (not
// per-form closures), so this component calls them with its own `form`
// explicitly instead of relying on a pre-bound closure.
const FormCard = memo(function FormCard({
  form, expanded, onToggle, canEditMarks, isEditing, editValues, totalMarks,
  onStartEdit, onChangeValue, onSave, onCancel, saving, marksError,
}) {
  const nonApprovedCount = (form.items || []).filter((i) => i.snapshot_status && i.snapshot_status !== 'approved').length
  const items = form.items || []
  const totalState = useMemo(
    () => describeFormMarksTotal(items.map((item) => ({ points: editValues?.[item.id] })), totalMarks),
    [items, editValues, totalMarks],
  )
  const allValuesValid = items.every((item) => {
    const value = editValues?.[item.id]
    return value !== '' && value != null && Number(value) >= 0 && hasValidPrecision(value)
  })
  const canSave = isEditing && allValuesValid && totalState.valid && !saving

  return (
    <div className="rounded-2xl border border-slate-200 bg-white shadow-sm">
      <button type="button" onClick={() => onToggle(form.id)} className="flex w-full items-start justify-between gap-3 p-4 text-left">
        <div className="min-w-0">
          <div className="flex flex-wrap items-center gap-2">
            <h3 className="text-sm font-bold text-ink-950">{formName(form)}</h3>
            <Pill tone="mint">{form.status || 'ready'}</Pill>
            {nonApprovedCount > 0 && <Pill tone="rose">{nonApprovedCount} not approved</Pill>}
            {form.locked_by_attempts && <Pill tone="amber">Locked · has attempts</Pill>}
            {form.assigned_group && <Pill tone="slate">{form.assigned_group.name}</Pill>}
          </div>
          <p className="mt-1 text-[11px] text-slate-500">
            {/* UX-2C correction: Seed is backend-owned (Phase S-1) and must not
                be surfaced anywhere in normal Academic UX, including here. */}
            {form.item_count ?? form.items?.length ?? 0} questions · {form.total_marks ?? '—'} marks
          </p>
        </div>
        {expanded ? <ChevronDown size={18} className="mt-0.5 shrink-0 text-slate-400" /> : <ChevronRight size={18} className="mt-0.5 shrink-0 text-slate-400" />}
      </button>

      <div className="border-t border-slate-100 p-4">
        <DistributionBlock distribution={form.distribution} />
      </div>

      {expanded && (
        <div className="space-y-3 border-t border-slate-100 bg-slate-50/40 p-4">
          {canEditMarks && (
            <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 bg-white p-3">
              {form.locked_by_attempts ? (
                <p className="text-[11px] font-semibold text-amber-700">Marks are locked because this form has already been assigned to a student attempt.</p>
              ) : isEditing ? (
                <>
                  <span className={`rounded-lg border px-2.5 py-1 text-[11px] font-bold ${totalState.valid ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-amber-200 bg-amber-50 text-amber-700'}`}>
                    Allocated: {formatMarks(totalState.proposed)} / {formatMarks(totalState.required)}{totalState.valid ? ' ✓' : ''}
                  </span>
                  <div className="flex gap-2">
                    <button type="button" onClick={onCancel} disabled={saving} className="rounded-lg border border-slate-200 px-3 py-1.5 text-[11px] font-bold text-slate-600 hover:border-slate-300 disabled:opacity-50">Cancel</button>
                    <button type="button" onClick={() => onSave(form)} disabled={!canSave} title={!totalState.valid ? 'Marks must sum to the assessment total before saving.' : undefined} className="rounded-lg bg-ink-900 px-3 py-1.5 text-[11px] font-bold text-white disabled:cursor-not-allowed disabled:bg-slate-300">
                      {saving ? 'Saving…' : 'Save marks'}
                    </button>
                  </div>
                </>
              ) : (
                <button type="button" onClick={() => onStartEdit(form)} className="rounded-lg border border-slate-200 px-3 py-1.5 text-[11px] font-bold text-slate-600 hover:border-mint-400">Edit marks</button>
              )}
            </div>
          )}
          {isEditing && (
            <p className="text-[10px] font-semibold text-slate-400">Changes apply to this form only — review another form separately if you want to change its marks too.</p>
          )}
          {isEditing && marksError && (
            <p className="rounded-lg bg-rose-50 px-2.5 py-1.5 text-[11px] font-semibold text-rose-700">{marksError}</p>
          )}

          {items.length
            ? items.map((item) => (
                <FormQuestion
                  key={item.id || item.position}
                  item={item}
                  editing={isEditing}
                  value={editValues?.[item.id] ?? ''}
                  onChangeValue={onChangeValue}
                />
              ))
            : <p className="text-xs text-slate-400">No question items on this form.</p>}
        </div>
      )}
    </div>
  )
})

function ComparisonTable({ forms }) {
  const rows = useMemo(() => {
    const topicIds = new Map()
    const types = new Set()
    for (const form of forms) {
      for (const t of form.distribution?.topics || []) {
        if (t.count > 0) topicIds.set(String(t.topic_id ?? t.topic_name), t.topic_name || `Module #${t.topic_id}`)
      }
      for (const [type, count] of Object.entries(form.distribution?.types || {})) {
        if (count > 0) types.add(type)
      }
    }
    return {
      topics: [...topicIds.entries()],
      types: [...types],
      difficulties: DIFF_ORDER.filter((d) => forms.some((f) => (f.distribution?.difficulties?.[d] || 0) > 0)),
    }
  }, [forms])

  const cell = (form, getter) => <td key={form.id} className="px-3 py-1.5 text-right tabular-nums">{getter(form)}</td>

  return (
    <div className="overflow-x-auto">
      <table className="w-full min-w-[420px] text-left text-[11px]">
        <thead className="text-slate-400">
          <tr>
            <th className="px-3 py-1.5">Metric</th>
            {forms.map((f) => <th key={f.id} className="px-3 py-1.5 text-right">{formName(f)}</th>)}
          </tr>
        </thead>
        <tbody className="text-slate-600">
          <tr className="border-t border-slate-100"><td className="px-3 py-1.5 font-semibold text-ink-950">Total questions</td>{forms.map((f) => cell(f, (x) => x.item_count ?? x.items?.length ?? 0))}</tr>
          <tr className="border-t border-slate-100"><td className="px-3 py-1.5 font-semibold text-ink-950">Total marks</td>{forms.map((f) => cell(f, (x) => x.total_marks ?? '—'))}</tr>
          {rows.topics.map(([id, name]) => (
            <tr key={`t-${id}`} className="border-t border-slate-100">
              <td className="px-3 py-1.5">{name}</td>
              {forms.map((f) => cell(f, (x) => (x.distribution?.topics || []).find((t) => String(t.topic_id ?? t.topic_name) === id)?.count ?? 0))}
            </tr>
          ))}
          {rows.difficulties.map((d) => (
            <tr key={`d-${d}`} className="border-t border-slate-100">
              <td className="px-3 py-1.5">{diffLabel(d)}</td>
              {forms.map((f) => cell(f, (x) => x.distribution?.difficulties?.[d] ?? 0))}
            </tr>
          ))}
          {rows.types.map((type) => (
            <tr key={`q-${type}`} className="border-t border-slate-100">
              <td className="px-3 py-1.5">{typeLabel(type)}</td>
              {forms.map((f) => cell(f, (x) => x.distribution?.types?.[type] ?? 0))}
            </tr>
          ))}
        </tbody>
      </table>
      <p className="mt-2 text-[10px] text-slate-400">Forms may legitimately share questions when the approved pool is small — that is not an error.</p>
    </div>
  )
}

// Section C: the single rendering of a gap row, shared by the proactive
// Blueprint Coverage table and (via describeAssemblyFailure) a failed
// Assemble Forms attempt — see domain/assessmentCoverage.js's
// combinedGapRows()/describeAssemblyFailure() docblocks for why this must
// never be two independently-computed displays again.
function GapRow({ row }) {
  // Form Assembly readiness/helper-text feature: the numeric columns below
  // are untouched (APPROVED-only, exactly as before) — this only appends an
  // explanatory line directly under the row it belongs to when matching
  // AI-generated questions exist as DRAFT/IN_REVIEW, via the one shared
  // domain function AssessmentBuilder.jsx also uses.
  const note = describeAwaitingReview(row)

  return (
    <>
      <tr className="border-t border-slate-100">
        <td className="py-1.5 pr-3 font-semibold text-ink-950">{row.questionType ? typeLabel(row.questionType) : 'Any type'}</td>
        <td className="py-1.5 pr-3 text-slate-600">{row.topicName || 'Any topic'}</td>
        <td className="py-1.5 pr-3 text-slate-600">{row.difficulty ? diffLabel(row.difficulty) : 'Any difficulty'}</td>
        <td className="py-1.5 pr-3 text-right tabular-nums text-slate-600">{row.requested}</td>
        <td className="py-1.5 pr-3 text-right tabular-nums text-slate-600">{row.available}</td>
        <td className="py-1.5 text-right tabular-nums font-bold text-rose-600">{row.missing}</td>
      </tr>
      {note && (
        <tr>
          <td colSpan={6} className="pb-1.5 pt-0.5 text-[10px] font-medium leading-4 text-amber-700">{note}</td>
        </tr>
      )}
    </>
  )
}

function GapTable({ rows }) {
  if (!rows.length) return null
  return (
    <div className="overflow-x-auto">
      <table className="w-full min-w-[480px] text-left text-[11px]">
        <thead className="text-slate-400">
          <tr><th className="pb-1 pr-3">Question type</th><th className="pb-1 pr-3">Topic</th><th className="pb-1 pr-3">Difficulty</th><th className="pb-1 pr-3 text-right">Requested</th><th className="pb-1 pr-3 text-right">Approved</th><th className="pb-1 text-right">Missing</th></tr>
        </thead>
        <tbody>{rows.map((row) => <GapRow key={row.key} row={row} />)}</tbody>
      </table>
    </div>
  )
}

// Assessment Overview / Assembly Controls readiness badge — reads
// resolveReadinessState()'s single source of truth, never recomputed here.
function ReadinessBadge({ state }) {
  if (!state) return null
  const tone = state.ready ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : state.blocked ? 'border-slate-200 bg-slate-50 text-slate-500' : 'border-amber-200 bg-amber-50 text-amber-700'
  return <span className={`inline-flex items-center rounded-lg border px-2.5 py-1 text-[11px] font-bold ${tone}`}>{state.label}</span>
}

export default function FormAssembly({ onNavigate, pageParams }) {
  const { can, activeRole } = useUser()
  const canAssemble = can(CAPABILITY.ASSESSMENT_ASSEMBLE)
  // Manual Override of AI-Allocated Question Marks: the same ability
  // AssessmentBlueprintController::update() already gates blueprint saves
  // with (Academic Administrator, or the owning Instructor) — deliberately
  // NOT canAssemble/ASSESSMENT_ASSEMBLE, which is Academic-Administrator-only
  // and would wrongly exclude an owning Instructor from editing marks (see
  // the completed audit). This is a role-level frontend gate only; the
  // backend's Gate::authorize('update', $assessment) is the real,
  // per-assessment-ownership-aware authority — a non-owning Instructor may
  // still see this button and get a clear server-side rejection on Save.
  const canEditMarks = can(CAPABILITY.ASSESSMENT_UPDATE)
  // Section D: contextual "Open Question Review" is only ever shown to a
  // role that can actually reach that page — same pattern QuestionBank.jsx
  // already uses for its own AI-generation modal, computed here rather than
  // touching that page (out of scope for this phase).
  const canReachReview = isPageAllowed(activeRole, 'question-review')
  const [assessments, setAssessments] = useState([])
  const [selectedId, setSelectedId] = useState(pageParams?.assessmentId || pageParams?.assessment_id || '')
  useEffect(() => {
    const nextId = pageParams?.assessmentId || pageParams?.assessment_id
    if (nextId) setSelectedId(nextId)
  }, [pageParams?.assessmentId, pageParams?.assessment_id])
  const [forms, setForms] = useState([])
  const [blueprint, setBlueprint] = useState(null)
  const [readiness, setReadiness] = useState([])
  // Form Assembly readiness/helper-text feature: the same endpoint's
  // additive `pending_ai` rows — read-only visibility only, never folded
  // into `readiness` above or into the APPROVED-only coverage math.
  const [pendingAi, setPendingAi] = useState([])
  const [expanded, setExpanded] = useState(() => new Set())
  // Phase S-1: seed is backend-owned — the Academic never enters or sees it
  // as a control. The backend resolves/persists it internally; the assembled
  // forms still surface it read-only (FormCard) as technical/audit metadata.
  //
  // Layout-polish decision: `audience_key` ("Local delivery scope") is no
  // longer an editable field — the read-only trace confirmed no production
  // workflow needs an Academic Admin to type it (AttemptLifecycleService::
  // selectForm() doesn't route students by it at all; it only partitions
  // assembly identity/seed-reuse/exposure history). It stays fixed at this
  // one stable internal default, exactly as every assemble() call already
  // behaved before this change — no backend/delivery-scope behavior differs.
  //
  // Group-specific exam versions redesign: `form_count` is no longer part of
  // this state — the backend now derives it entirely from assigned group
  // count (AssessmentAssemblyController::assemble()), so there is nothing
  // left for this page to send or show as an editable number.
  const [options, setOptions] = useState({ audience_key: 'mastery-local-default', randomize_item_order: true, randomize_option_order: true })
  const [checks, setChecks] = useState(null)
  // Group -> Form assignment (assessment_group_forms). `groupForms.groups`
  // is every assigned group with its current mapping (or null);
  // `pendingMappings` is the in-progress edit state (groupId -> formId),
  // seeded from the loaded mapping and only persisted on an explicit Save.
  const [groupForms, setGroupForms] = useState({ groups: [], mappings: [] })
  const [pendingMappings, setPendingMappings] = useState({})
  const [savingGroupForms, setSavingGroupForms] = useState(false)
  const [groupFormsError, setGroupFormsError] = useState('')
  // Raw `details` from a failed assemble() bank_gap response — interpreted
  // in exactly one place, `assemblyFailure` below (Section C).
  const [gap, setGap] = useState(null)
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')
  const [busy, setBusy] = useState(false)
  const [loading, setLoading] = useState(true)
  // Manual Override of AI-Allocated Question Marks — edit-mode state, one
  // form editable at a time. `editValues` maps assessment_form_question_id
  // -> the current (string) input value, seeded from the form's own current
  // points on entering edit mode and discarded (not persisted anywhere) on
  // Cancel.
  const [editingFormId, setEditingFormId] = useState(null)
  const [editValues, setEditValues] = useState({})
  const [savingMarks, setSavingMarks] = useState(false)
  const [marksError, setMarksError] = useState('')
  const [coverage, setCoverage] = useState(null)
  const [coverageLoading, setCoverageLoading] = useState(false)
  const [coverageError, setCoverageError] = useState('')

  // Performance fix #6: this used to await assessments AND readiness
  // together (Promise.all) before setSelectedId ever ran, so the whole
  // Stage 2 fetch (forms/group-forms/blueprint/coverage — all keyed only
  // off selectedId, none of them read `assessments` or `readiness` state)
  // waited on readiness too, even though readiness has nothing to do with
  // which assessment gets selected. Readiness now loads independently
  // (see refreshReadiness()'s own mount effect below) — selectedId (and
  // therefore Stage 2) becomes available as soon as the assessments list
  // itself resolves. Readiness's own failure handling is unchanged in
  // effect: it never affected `error`/`loading` before (the old inline
  // `.catch(() => ({items:[],pending_ai:[]}))` swallowed it) and still
  // doesn't now (refreshReadiness's own catch does the same).
  const loadBase = useCallback(async () => {
    setLoading(true)
    try {
      const assessmentData = await listManagedAssessments()
      const items = assessmentData.items || []
      const graded = items.filter((item) => item.is_graded)
      const available = graded.length ? graded : items
      setAssessments(available)
      setSelectedId((current) => (current && available.some((a) => String(a.id) === String(current))) ? current : available[0]?.id || '')
    } catch (failure) { setError(failure.message) }
    finally { setLoading(false) }
  }, [])
  useEffect(() => { loadBase() }, [loadBase])

  const loadForms = useCallback(async (id) => {
    if (!id) { setForms([]); return }
    try {
      const data = await listForms(id)
      setForms(data.items || [])
    } catch (failure) { setError(failure.message) }
  }, [])

  const loadGroupForms = useCallback(async (id) => {
    if (!id) { setGroupForms({ groups: [], mappings: [] }); setPendingMappings({}); return }
    try {
      const data = await getGroupForms(id)
      const groups = data.groups || []
      setGroupForms({ groups, mappings: data.mappings || [] })
      setPendingMappings(Object.fromEntries(groups.map((g) => [g.group_id, g.assessment_form_id || ''])))
      setGroupFormsError('')
    } catch (failure) { setGroupFormsError(failure.message) }
  }, [])

  const loadCoverage = useCallback(async (id) => {
    if (!id) {
      setCoverage(null)
      setCoverageError('')
      setCoverageLoading(false)
      return
    }
    setCoverageLoading(true)
    setCoverageError('')
    try {
      const data = await getAssessmentCoverage(id)
      setCoverage(data)
      setCoverageError('')
    } catch (failure) {
      setCoverage(null)
      setCoverageError(failure.message || 'Failed to load assessment coverage')
    } finally {
      setCoverageLoading(false)
    }
  }, [])

  const refreshReadiness = useCallback(async () => {
    try {
      const data = await getBankReadiness()
      setReadiness(Array.isArray(data?.items) ? data.items : [])
      setPendingAi(Array.isArray(data?.pending_ai) ? data.pending_ai : [])
    } catch { /* keep stale */ }
  }, [])
  // Performance fix #6: readiness's own initial fetch, decoupled from
  // loadBase() above so it no longer blocks selectedId/Stage 2 from
  // starting. Same single fetch-on-mount as before, just no longer
  // funneled through loadBase()'s Promise.all.
  useEffect(() => { refreshReadiness() }, [refreshReadiness])

  useEffect(() => {
    if (!selectedId) {
      setForms([])
      setBlueprint(null)
      setGroupForms({ groups: [], mappings: [] })
      setPendingMappings({})
      setCoverage(null)
      setCoverageError('')
      setCoverageLoading(false)
      return
    }
    setGap(null)
    setChecks(null)
    setMessage('')
    setCoverage(null)
    setCoverageError('')

    loadForms(selectedId)
    loadGroupForms(selectedId)
    getBlueprint(selectedId).then((data) => setBlueprint(data && Array.isArray(data.rows) && data.rows.length ? data : null)).catch(() => setBlueprint(null))

    let active = true
    setCoverageLoading(true)
    getAssessmentCoverage(selectedId)
      .then((data) => {
        if (!active) return
        setCoverage(data)
        setCoverageError('')
      })
      .catch((failure) => {
        if (!active) return
        setCoverage(null)
        setCoverageError(failure.message || 'Failed to load assessment coverage')
      })
      .finally(() => {
        if (active) {
          setCoverageLoading(false)
        }
      })

    return () => {
      active = false
    }
  }, [selectedId, loadForms, loadGroupForms])

  useEffect(() => {
    const onFocus = () => {
      refreshReadiness()
      if (selectedId) loadCoverage(selectedId)
    }
    window.addEventListener('focus', onFocus)
    return () => window.removeEventListener('focus', onFocus)
  }, [refreshReadiness, selectedId, loadCoverage])

  const selected = useMemo(() => assessments.find((item) => String(item.id) === String(selectedId)), [assessments, selectedId])

  useEffect(() => {
    if (selected) setOptions((current) => ({ ...current, randomize_item_order: selected.randomize_item_order, randomize_option_order: selected.randomize_option_order }))
  }, [selected])

  // Group-specific exam versions: derived purely for display ("N assigned
  // groups -> N forms" / "no assigned groups -> 1 form") — the backend is
  // the actual authority (AssessmentAssemblyController::assemble()); this
  // never overrides or validates anything, only explains what will happen
  // the next time Assemble forms runs.
  const assignedGroupCount = selected?.groups?.length || 0
  const requiredFormCount = assignedGroupCount > 0 ? assignedGroupCount : (selected?.form_count || 1)

  const coverageWithTotalMarks = useMemo(() => {
    if (!coverage) return null
    return { ...coverage, totalMarks: blueprint?.total_marks }
  }, [coverage, blueprint])

  const gapRows = useMemo(() => combinedGapRows(coverage, { pendingAiCells: pendingAi }), [coverage, pendingAi])
  const readinessState = useMemo(
    () => resolveReadinessState(coverage, {
      hasBlueprint: Boolean(blueprint),
      loading: coverageLoading,
      error: Boolean(coverageError),
    }),
    [coverage, blueprint, coverageLoading, coverageError],
  )
  // Section C: the ONE place a failed assemble() call is interpreted — see
  // describeAssemblyFailure()'s docblock for why this can never again
  // disagree with the Blueprint Coverage table below.
  const assemblyFailure = useMemo(() => (gap ? describeAssemblyFailure(coverageWithTotalMarks, gap) : null), [gap, coverageWithTotalMarks])

  const set = (key) => (event) => setOptions((current) => ({ ...current, [key]: event.target.type === 'checkbox' ? event.target.checked : event.target.value }))

  // Per-student randomization redesign: randomize_item_order/randomize_option_order
  // now only ever matter as the ASSESSMENT's own persisted setting
  // (AttemptLifecycleService::snapshotItems() reads them directly off the
  // Assessment record, never from an assemble() request) — so toggling
  // either checkbox here must persist to the assessment itself, not just to
  // this page's local `options`/the next assemble() call. Sends the
  // assessment's own already-loaded full shape back with just this one
  // field changed, the same full-payload PUT AssessmentBuilder.jsx's own
  // edit form uses.
  const toggleRandomize = async (key, checked) => {
    setOptions((current) => ({ ...current, [key]: checked }))
    if (!selected) return
    try {
      await updateManagedAssessment(selectedId, { ...selected, [key]: checked })
      setAssessments((current) => current.map((a) => (String(a.id) === String(selectedId) ? { ...a, [key]: checked } : a)))
    } catch (failure) {
      setOptions((current) => ({ ...current, [key]: !checked }))
      setError(failure.message)
    }
  }

  // Render-performance fix: stable identity (empty deps — uses only the
  // functional setState form) so FormCard's memo() isn't defeated by a
  // freshly-created onToggle on every FormAssembly render.
  const toggleForm = useCallback((id) => setExpanded((current) => {
    const next = new Set(current)
    if (next.has(id)) next.delete(id); else next.add(id)
    return next
  }), [])

  const assemble = async () => {
    if (!selectedId) return
    setBusy(true); setError(''); setGap(null); setChecks(null); setMessage('')
    try {
      const result = await assembleForms(selectedId, options)
      setForms(result.forms || result.items || [])
      setChecks(result.checks || null)
      if (result.created === 0 && result.repeatable) {
        setMessage('Same inputs — the existing deterministic form set was reused. No new forms were generated.')
      } else if (result.created > 0) {
        setMessage(`${result.created} equivalent form${result.created === 1 ? '' : 's'} assembled from the approved Question Bank.`)
        // A genuine reassembly cascade-clears stale Group -> Form mappings
        // server-side (assessment_group_forms.assessment_form_id FK) — reload
        // so the assignment section reflects "unmapped" immediately rather
        // than showing forms that no longer exist.
        loadGroupForms(selectedId)
      }
      refreshReadiness()
      if (selectedId) loadCoverage(selectedId)
    } catch (failure) {
      // Section C: store the raw details untouched — `assemblyFailure`
      // (derived above via describeAssemblyFailure) is the only place this
      // gets interpreted, so it can never disagree with the coverage table.
      if (failure.code === 'bank_gap') {
        setGap(failure.details || {})
      } else {
        setError(failure.message)
      }
    } finally { setBusy(false) }
  }

  // Manual Override of AI-Allocated Question Marks. Only one form is ever
  // in edit mode at a time; starting to edit another form (or leaving the
  // page) simply discards any unsaved local edits — nothing is persisted
  // until Save succeeds.
  //
  // Render-performance fix: all four handlers below are useCallback'd with
  // stable identities so FormCard's memo() isn't defeated by freshly
  // created closures on every FormAssembly render (a non-editing form's
  // onStartEdit/onChangeValue/onSave/onCancel props must stay ===-equal
  // across renders for memo() to actually skip re-rendering it). Each now
  // takes the same `form`/`itemId` argument FormCard/FormQuestion already
  // have as their own props, instead of the previous per-form closures
  // created inline in JSX (`onStartEdit={() => startEditingMarks(form)}`).
  //
  // saveMarks specifically must read the LATEST marks being typed without
  // itself changing identity on every keystroke (editValues changes on
  // every keystroke; saveMarks is only invoked later, on click) — so it
  // reads editValuesRef (kept in sync with editValues below) instead of
  // closing over editValues directly.
  const editValuesRef = useRef(editValues)
  useEffect(() => {
    editValuesRef.current = editValues
  }, [editValues])

  const startEditingMarks = useCallback((form) => {
    const initial = {}
    for (const item of form.items || []) initial[item.id] = String(item.points)
    setEditValues(initial)
    setEditingFormId(form.id)
    setMarksError('')
  }, [])

  const cancelEditingMarks = useCallback(() => {
    setEditingFormId(null)
    setEditValues({})
    setMarksError('')
  }, [])

  const changeMarkValue = useCallback((itemId, value) => {
    setEditValues((current) => ({ ...current, [itemId]: value }))
  }, [])

  const saveMarks = useCallback(async (form) => {
    setSavingMarks(true)
    setMarksError('')
    try {
      const items = (form.items || []).map((item) => ({ id: item.id, points: Number(editValuesRef.current[item.id]) }))
      const updated = await updateFormMarks(selectedId, form.id, items)
      setForms((current) => current.map((existing) => (existing.id === form.id ? updated : existing)))
      setMessage('Marks updated for this form.')
      cancelEditingMarks()
    } catch (failure) {
      setMarksError(failure.message)
    } finally {
      setSavingMarks(false)
    }
  }, [selectedId, cancelEditingMarks])

  // Group -> Form assignment: local edit state only, persisted on explicit
  // Save (never per-select auto-save — the one-form-per-group invariant is
  // easier to reason about, and cheaper to correct, as one batch write).
  const changeGroupMapping = (groupId, formId) => {
    setPendingMappings((current) => ({ ...current, [groupId]: formId }))
  }

  const pendingMappingsDirty = useMemo(
    () => groupForms.groups.some((g) => (pendingMappings[g.group_id] || '') !== (g.assessment_form_id || '')),
    [groupForms, pendingMappings],
  )

  const saveGroupForms = async () => {
    setSavingGroupForms(true)
    setGroupFormsError('')
    try {
      const mappings = Object.entries(pendingMappings)
        .filter(([, formId]) => formId)
        .map(([groupId, formId]) => ({ group_id: groupId, assessment_form_id: formId }))
      const result = await updateGroupForms(selectedId, mappings)
      const groups = result.groups || []
      setGroupForms({ groups, mappings: result.mappings || [] })
      setPendingMappings(Object.fromEntries(groups.map((g) => [g.group_id, g.assessment_form_id || ''])))
      setMessage('Group assignments saved.')
    } catch (failure) {
      setGroupFormsError(failure.message)
    } finally {
      setSavingGroupForms(false)
    }
  }

  const deliverableForms = forms.filter((f) => (f.item_count ?? f.items?.length ?? 0) > 0).length

  return (
    <div className="animate-in">
      <PageIntro
        title="Form Assembly"
        description="Assemble and preview the equivalent graded forms a student will actually receive — built deterministically from the Approved Question Bank."
      />

      {/* Section 6: global banners stay reserved for true page-wide/network
          failures and success confirmations. A pool/type gap is never shown
          here anymore — it renders inside Blueprint Coverage below, tied to
          the exact rows it's about (Section C). */}
      {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}
      {message && <p className="mb-4 rounded-xl bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-700">{message}</p>}

      {loading ? <DetailSkeleton /> : !assessments.length ? (
        <Panel><EmptyState icon={Boxes} title="No graded assessments" description="Create a Session Quiz, Course Exam or Diploma Final Exam and save its blueprint in Assessment Builder first." /></Panel>
      ) : (
        <div className="space-y-6">
          {/* 1. Assessment Overview — compact, full-width bar. Sized to its
              own content, never a tall sidebar card. */}
          <Panel className="p-4 sm:p-5">
            <div className="flex flex-wrap items-center gap-x-6 gap-y-3">
              <label className="text-xs font-bold text-slate-700">
                <span className="mr-2">Assessment</span>
                <select value={selectedId} onChange={(event) => setSelectedId(event.target.value)} className="w-64 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm outline-none focus:border-mint-400 max-w-full">
                  {assessments.map((assessment) => (
                    <option key={assessment.id} value={assessment.id}>{assessment.title} · {ASSESSMENT_TYPE_LABELS[assessment.type] || assessment.type}</option>
                  ))}
                </select>
              </label>

              {selected && (
                <div className="flex flex-wrap items-center gap-x-5 gap-y-1 text-[11px] text-slate-600">
                  <span><span className="font-bold text-ink-950">Type</span> {ASSESSMENT_TYPE_LABELS[selected.type] || selected.type}</span>
                  <span><span className="font-bold text-ink-950">Forms</span> {requiredFormCount} <span className="text-slate-400">(ready {deliverableForms}) · {assignedGroupCount > 0 ? `${assignedGroupCount} assigned group${assignedGroupCount === 1 ? '' : 's'}` : 'no assigned groups'}</span></span>
                  <span><span className="font-bold text-ink-950">Blueprint marks</span> {blueprint?.total_marks ?? '—'}</span>
                </div>
              )}

              <div className="ml-auto flex items-center gap-3">
                <ReadinessBadge state={readinessState} />
                {onNavigate && (
                  <button type="button" onClick={() => onNavigate('assessment-builder', { assessmentId: selectedId })} className="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 px-3 py-2 text-[11px] font-bold text-slate-600 hover:border-slate-300"><RefreshCw size={13} /> Open in Assessment Builder</button>
                )}
              </div>
            </div>
          </Panel>

          {/* 2nd row: Blueprint Coverage (left) / Assembly Controls (right).
              items-start so neither card stretches to match the other's
              height — each sizes to its own content. */}
          <div className="grid items-start gap-6 lg:grid-cols-2">
            {/* 2. Blueprint Coverage */}
            <Panel>
              <SectionHeader title="Blueprint coverage" subtitle="Checked for this assessment's saved blueprint only." />
              <div className="space-y-3 p-5 sm:p-6">
                {!blueprint ? (
                  <EmptyState icon={Database} title="No saved blueprint" description="Save a complete blueprint for this assessment in Assessment Builder to check approved pool coverage." />
                ) : coverageLoading ? (
                  <p className="text-[11px] font-semibold text-slate-400">Checking blueprint coverage…</p>
                ) : coverageError ? (
                  <div className="rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 text-[11px] text-rose-800">
                    <div className="flex items-center gap-1.5 font-bold"><TriangleAlert size={13} /> Coverage check failed</div>
                    <p className="mt-1">{coverageError}</p>
                  </div>
                ) : !coverage || (coverage.total_requested === 0 && (!coverage.gaps || coverage.gaps.length === 0)) ? (
                  <p className="text-[11px] font-semibold text-slate-400">Blueprint has no rows yet.</p>
                ) : (
                  <>
                    <div className="flex flex-wrap items-center gap-2 text-[11px]">
                      <span className="rounded-lg border border-slate-200 px-2 py-1 font-bold text-slate-600">Requested: {coverage.total_requested ?? coverage.totalRequested ?? 0}</span>
                      <span className="rounded-lg border border-slate-200 px-2 py-1 font-bold text-slate-600">Approved coverage: {coverage.total_eligible ?? coverage.totalCovered ?? 0}</span>
                      <span className={`rounded-lg border px-2 py-1 font-bold ${(coverage.is_covered ?? coverage.covered) ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-amber-200 bg-amber-50 text-amber-700'}`}>
                        {(coverage.is_covered ?? coverage.covered) ? 'Approved pool covers every blueprint requirement' : `${gapRows.length} coverage gap${gapRows.length === 1 ? '' : 's'}`}
                      </span>
                    </div>

                    {/* Section C: the single, authoritative gap table — shared
                        with a failed Assemble Forms attempt via
                        assemblyFailure below (never a second, independently
                        computed display again). */}
                    {gapRows.length > 0 && (
                      <>
                        <p className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Coverage gaps</p>
                        <GapTable rows={gapRows} />
                        {assemblyFailure?.kind === 'pool_gap' && (
                          <p className="rounded-lg bg-rose-50 px-3 py-2 text-[11px] font-semibold text-rose-700">Your last Assemble Forms attempt failed because of the gap{gapRows.length === 1 ? '' : 's'} above.</p>
                        )}
                        {/* Section D helper actions — plain navigation only.
                            QuestionBank/QuestionReview filter/prefill wiring
                            is out of scope for this phase; see final report. */}
                        <div className="flex flex-wrap gap-2 pt-1">
                          {onNavigate && (
                            <button type="button" onClick={() => onNavigate('question-bank')} className="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 px-3 py-2 text-[11px] font-bold text-slate-600 hover:border-slate-300"><BookOpen size={13} /> Open Question Bank</button>
                          )}
                          {onNavigate && canReachReview && (
                            <button type="button" onClick={() => onNavigate('question-review')} className="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 px-3 py-2 text-[11px] font-bold text-slate-600 hover:border-slate-300"><ClipboardList size={13} /> Open Question Review</button>
                          )}
                        </div>
                      </>
                    )}

                    {assemblyFailure?.kind === 'combinatorial_exhaustion' && (
                      <div className="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-[11px] text-amber-800">
                        <div className="flex items-center gap-1.5 font-bold"><TriangleAlert size={13} /> Assembly could not find a valid combination</div>
                        {/* Search-hang fix: a budget-exhausted attempt carries
                            its own honest message (never "no combination
                            exists" — only "not confirmed within budget");
                            the marks-based message stays exactly as before
                            for the genuine, fully-explored no-combination case. */}
                        <p className="mt-1">{assemblyFailure.message || describeCombinatorialExhaustionMessage(assemblyFailure.totalMarks)}</p>
                      </div>
                    )}

                    <p className="text-[10px] leading-4 text-slate-400">
                      Coverage evaluates approved questions against your blueprint's modules, difficulties, and question types. Question marks are allocated according to the Assessment Builder blueprint and can be customized per form after assembly.
                    </p>
                  </>
                )}
              </div>
            </Panel>

            {/* 3. Assembly Controls */}
            <Panel>
              <SectionHeader title="Assembly controls" subtitle="Options used the next time this assessment is assembled." />
              <div className="space-y-4 p-5 sm:p-6">
                {/* Layout-polish decision: "Local delivery scope" (audience_key)
                    is intentionally not exposed here — see the state comment
                    above `options`. Forms count is no longer an editable
                    control at all (group-specific exam versions redesign) —
                    the backend derives it from assigned group count; the
                    Assessment Overview bar above already shows what that
                    number currently is. */}
                <p className="text-[11px] font-semibold text-slate-500">
                  {assignedGroupCount > 0
                    ? `${requiredFormCount} form${requiredFormCount === 1 ? '' : 's'} will be assembled — one per assigned group.`
                    : requiredFormCount > 1
                      ? `${requiredFormCount} equivalent forms will be assembled as configured in Assessment Settings.`
                      : 'No groups are assigned — a single default form will be assembled.'}
                </p>
                <div className="space-y-2 rounded-xl bg-slate-50 p-3 text-xs font-semibold text-slate-700">
                  <label className="flex items-start gap-2">
                    <input type="checkbox" className="mt-0.5" checked={options.randomize_item_order} onChange={(event) => toggleRandomize('randomize_item_order', event.target.checked)} />
                    <span>Randomize item order<span className="block text-[10px] font-medium text-slate-400">Shuffle the assigned form's question order independently for each student.</span></span>
                  </label>
                  <label className="flex items-start gap-2">
                    <input type="checkbox" className="mt-0.5" checked={options.randomize_option_order} onChange={(event) => toggleRandomize('randomize_option_order', event.target.checked)} />
                    <span>Randomize option order<span className="block text-[10px] font-medium text-slate-400">Shuffle answer choices independently for each student where applicable.</span></span>
                  </label>
                </div>

                {canAssemble ? (
                  <>
                    <button
                      onClick={assemble}
                      disabled={busy || !selectedId || !readinessState.ready || coverageLoading || Boolean(coverageError)}
                      title={!readinessState.ready ? readinessState.label : undefined}
                      // Section E: branded disabled state (muted burgundy),
                      // never a generic gray — same pattern as the Submit
                      // Exam / Start exam buttons elsewhere in the app.
                      className="flex w-full items-center justify-center gap-2 rounded-xl border-2 px-4 py-3 text-xs font-bold shadow-sm transition disabled:cursor-not-allowed disabled:shadow-none enabled:border-transparent enabled:bg-ink-900 enabled:text-white enabled:hover:bg-ink-800 disabled:border-rose-600 disabled:bg-rose-100 disabled:text-rose-700"
                    >
                      <Play size={15} />{busy ? 'Assembling…' : 'Assemble forms'}
                    </button>
                    {!readinessState.ready && <p className="text-[11px] font-semibold text-slate-500">{readinessState.label} — resolve it in Blueprint Coverage above, then assemble.</p>}
                  </>
                ) : (
                  <p className="rounded-xl bg-amber-50 px-3 py-2 text-[11px] font-semibold text-amber-700">Only an Academic Administrator can assemble forms.</p>
                )}

                {assemblyFailure?.kind === 'incomplete_blueprint' && (
                  <div className="rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 text-[11px] text-rose-800">
                    <div className="flex items-center gap-1.5 font-bold"><TriangleAlert size={13} /> Blueprint incomplete</div>
                    <ul className="mt-1 list-disc space-y-0.5 pl-4">
                      {(assemblyFailure.messages?.length ? assemblyFailure.messages : ['Fix the blueprint in Assessment Builder.']).map((requirement, index) => (
                        <li key={index}>{requirement}</li>
                      ))}
                    </ul>
                  </div>
                )}
                {assemblyFailure?.kind === 'forms_in_use' && (
                  <div className="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-[11px] text-amber-800">
                    <div className="flex items-center gap-1.5 font-bold"><TriangleAlert size={13} /> Forms are locked</div>
                    <p className="mt-1">{assemblyFailure.message}</p>
                  </div>
                )}
              </div>
            </Panel>
          </div>

          {/* Group -> Form Assignment — only meaningful once the assessment
              has assigned groups at all; a zero-group assessment uses the
              single default form automatically (AttemptLifecycleService),
              so this section stays hidden rather than showing an empty,
              confusing table. */}
          {assignedGroupCount > 0 && (
            <Panel>
              <SectionHeader
                title="Group → Form Assignment"
                subtitle="Each assigned group must have exactly one form; a form can belong to only one group."
              />
              <div className="space-y-3 p-5 sm:p-6">
                {groupFormsError && <p className="rounded-xl bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">{groupFormsError}</p>}
                {forms.length === 0 ? (
                  <p className="text-[11px] font-semibold text-slate-400">Assemble forms first, then assign one to each group below.</p>
                ) : (
                  <>
                    <div className="space-y-2">
                      {groupForms.groups.map((group) => {
                        const currentFormId = pendingMappings[group.group_id] || ''
                        const usedByOther = new Set(
                          Object.entries(pendingMappings)
                            .filter(([gid, fid]) => gid !== group.group_id && fid)
                            .map(([, fid]) => fid),
                        )
                        const isUnmapped = !currentFormId
                        return (
                          <div key={group.group_id} className={`flex flex-wrap items-center justify-between gap-3 rounded-xl border p-3 ${isUnmapped ? 'border-amber-200 bg-amber-50' : 'border-slate-200 bg-white'}`}>
                            <div className="flex items-center gap-2 text-xs font-bold text-ink-950">
                              <Users size={14} className="text-slate-400" />
                              {group.group_name}
                              {isUnmapped && <Pill tone="amber">Unmapped</Pill>}
                            </div>
                            <select
                              value={currentFormId}
                              onChange={(event) => changeGroupMapping(group.group_id, event.target.value)}
                              className="w-48 rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-semibold outline-none focus:border-mint-400"
                            >
                              <option value="">Select a form…</option>
                              {forms.map((form) => (
                                <option key={form.id} value={form.id} disabled={usedByOther.has(form.id)}>
                                  {formName(form)}{usedByOther.has(form.id) ? ' (assigned to another group)' : ''}
                                </option>
                              ))}
                            </select>
                          </div>
                        )
                      })}
                    </div>
                    {canAssemble && (
                      <div className="flex items-center justify-end gap-2 pt-1">
                        <button
                          type="button"
                          onClick={saveGroupForms}
                          disabled={savingGroupForms || !pendingMappingsDirty}
                          className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:cursor-not-allowed disabled:opacity-50"
                        >
                          {savingGroupForms ? 'Saving…' : 'Save assignments'}
                        </button>
                      </div>
                    )}
                  </>
                )}
              </div>
            </Panel>
          )}

          {/* 3rd row, full-width: Generated Forms */}
          <Panel>
            <SectionHeader title="Generated forms" subtitle="Expand a form to preview the exact frozen questions, options and answer keys a student will receive." />
            <div className="space-y-4 p-5 sm:p-6">
              {checks && (
                <div className="rounded-xl bg-slate-50 p-3">
                  <p className="mb-2 text-[10px] font-bold uppercase tracking-wider text-slate-400">Integrity checks</p>
                  <div className="flex flex-wrap gap-2">
                    {Object.entries(checks).map(([name, passed]) => (
                      <Pill key={name} tone={passed ? 'mint' : 'rose'}>{name.replaceAll('_', ' ')}: {passed ? 'passed' : 'failed'}</Pill>
                    ))}
                  </div>
                  <p className="mt-2 text-[10px] text-slate-400">approved_only guarantees no draft / in-review / rejected question is on any assembled form.</p>
                </div>
              )}

              {forms.length > 1 && (
                <div>
                  <p className="mb-2 text-[10px] font-bold uppercase tracking-wider text-slate-400">Form comparison</p>
                  <ComparisonTable forms={forms} />
                </div>
              )}

              {!forms.length
                ? <EmptyState icon={Boxes} title="No forms assembled yet" description="Run assembly once the approved pool can satisfy the blueprint." />
                : <div className="space-y-3">
                    {forms.map((form) => (
                      <FormCard
                        key={form.id}
                        form={form}
                        expanded={expanded.has(form.id)}
                        onToggle={toggleForm}
                        canEditMarks={canEditMarks}
                        isEditing={editingFormId === form.id}
                        editValues={editingFormId === form.id ? editValues : undefined}
                        totalMarks={blueprint?.total_marks}
                        onStartEdit={startEditingMarks}
                        onChangeValue={changeMarkValue}
                        onSave={saveMarks}
                        onCancel={cancelEditingMarks}
                        saving={savingMarks && editingFormId === form.id}
                        marksError={editingFormId === form.id ? marksError : ''}
                      />
                    ))}
                  </div>}
            </div>
          </Panel>
        </div>
      )}
    </div>
  )
}
