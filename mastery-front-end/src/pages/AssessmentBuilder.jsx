import { AlertTriangle, BookOpen, Boxes, Calendar, CircleAlert, ClipboardCheck, Database, Edit3, Info, Plus, Save, Send, Sparkles, Trash2, Users, X } from 'lucide-react'
import { Fragment, useCallback, useEffect, useMemo, useRef, useState } from 'react'
import {
  allocateMarks, attachWorkItem, cancelAssessmentAiGeneration, createManagedAssessment, fetchAssessmentAiGeneration, getBankReadiness, getBlueprint,
  listManagedAssessments, listTopics, listAcademicModules,
  publishManagedAssessment, saveBlueprint, updateManagedAssessment, submitAssessmentForReview, decideAssessmentReview,
} from '../api/assessmentCore'
import { releaseAssessmentResults } from '../api/instructor'
import { fetchCollection, portalPaths } from '../api/portal'
import { AssessmentGenerateModal } from '../components/assessment/AssessmentGenerateModal'
import { formatCountdown } from '../components/question-bank/aiGenerationQuota'
import { DetailSkeleton, EmptyState, FieldError, Modal, PageIntro, Panel, Pill, SectionHeader, StatCard, StatGridSkeleton } from '../components/ui'
import { CAPABILITY } from '../context/permissions'
import { isPageAllowed } from '../context/roleNavigation'
import { useUser } from '../context/UserContext'
import { ASSESSMENT_TYPE, QUESTION_TYPE } from '../domain/assessment'
import {
  buildBlueprintPayload,
  deriveInferredDiplomaId,
  deriveInitialExplicitDiplomaId,
  filterModulesByDiploma,
  groupsForDiploma,
  groupsIncompatibleWithDiploma,
  resolveAssessmentDiplomaScope,
  rowsIncompatibleWithDiploma,
} from '../domain/assessmentBlueprintScope'
import {
  canCancel,
  generatedSummaryLabel,
  isTaskActive,
  outerGenerateButtonLabel,
  remainingSummaryLabel,
  taskStatusLabel,
} from '../domain/assessmentAiGenerationProgress'
import { blueprintItemsLabel, computePoolCoverage, coverageBreakdownLabel, describeAwaitingReview } from '../domain/assessmentCoverage'
import { errorRingClass, fieldErrorsFromFailure, focusFirstError, isValidationFailure, rowFieldError, typeCountFieldError } from '../domain/formErrors'
import { isTopicSelectDisabled, topicSelectionState, TOPIC_SELECT_STATE } from '../components/question-bank/topicSelection'
import { OpenTopicTaxonomyButton } from '../components/topics'
import { sessionOptions } from '../utils/academicOptions'

const inputClass = 'mt-1.5 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm outline-none focus:border-mint-400 focus:ring-4 focus:ring-teal-500/5'
const labelClass = 'text-xs font-bold text-slate-700'
const sectionLabelClass = 'text-[11px] font-bold uppercase tracking-wider text-slate-400'
const TYPE_LABELS = {
  diagnostic_placement: 'Diagnostic Placement', practice_quiz: 'Practice Quiz', session_quiz: 'Session Quiz',
  course_exam: 'Course Exam', diploma_final_exam: 'Diploma Final Exam',
}
const QUESTION_LABELS = {
  single_choice: 'Single Choice', multiple_response: 'Multiple Response', true_false: 'True / False',
  short_answer: 'Short Answer', open_response: 'Open Response', numeric: 'Numeric', code: 'Code',
}
// Incremental-load fix: how many assessments the Assessments panel fetches
// per page — matches AssessmentManagementController::index()'s own default.
const ASSESSMENTS_PAGE_SIZE = 20

// Blueprint session ids must be the AI-ready sessions_chatbot ids ("1_0", "1_1")
// carried on module.sessions from /api/academic/modules — never academic_nodes
// UUIDs from the academic-structure tree.
const sessionKey = (session) => String(session?.session_id ?? session?.id ?? '')

// Integration-audit Step 4: QuestionBankGenerationRequestBuilder now forwards
// every canonical QuestionType to the AI service unchanged (its own
// question_type_counts contract accepts all 7 — see AI/QB
// tests/test_canonical_types_contract.py), so a blueprint's type_counts no
// longer needs filtering before AI generation is offered.
const AI_SUPPORTED_TYPES = new Set(['single_choice', 'multiple_response', 'true_false', 'short_answer', 'numeric', 'open_response', 'code'])
const DIFFICULTY_LABELS = { easy: 'Easy', medium: 'Normal', hard: 'Hard' }

// Stable serialization of a blueprint's assembly-relevant shape, so "does the
// screen still match what was last saved?" is a string compare.
const blueprintFingerprint = (bp) => {
  if (!bp) return ''
  const rows = [...(bp.rows || [])]
    .map((r) => ({
      t: String(r.topic_id ?? ''),
      e: Number(r.easy_count) || 0,
      m: Number(r.medium_count) || 0,
      h: Number(r.hard_count) || 0,
      s: [...(r.session_ids || [])].map(String).sort(),
    }))
    .sort((a, b) => a.t.localeCompare(b.t))
  const types = [...(bp.type_counts || [])]
    .map((c) => ({ q: String(c.question_type ?? ''), n: Number(c.item_count) || 0 }))
    .sort((a, b) => a.q.localeCompare(b.q))
  return JSON.stringify({ marks: Number(bp.total_marks) || 0, rows, types })
}

// The blueprint shape from GET /api/assessments/{id}/blueprint (or a blank one).
const blueprintFromServer = (data) => {
  if (data && Array.isArray(data.rows) && data.rows.length > 0) {
    return {
      total_marks: data.total_marks || '',
      rows: data.rows.map((r) => ({ ...r, session_ids: Array.isArray(r.session_ids) ? r.session_ids : [] })),
      type_counts: Array.isArray(data.type_counts) && data.type_counts.length > 0
        ? data.type_counts
        : blankBlueprint().type_counts,
    }
  }
  return blankBlueprint()
}
// TZ-1: `<input type="datetime-local">` always holds the browser's LOCAL
// wall-clock time as a bare string with no timezone marker — the backend
// stores and compares UTC instants (Assessment::isBeforeAvailabilityWindow()/
// isPastLastAllowedStart() compare against server now()). These two helpers
// are the ONLY place that conversion happens: what the user types and sees
// is always their own local clock time; what actually leaves the browser is
// a fully timezone-qualified UTC instant. Previously the bare local string
// was sent as-is and reinterpreted as UTC on arrival, silently shifting the
// time by the viewer's UTC offset — that bug is fixed here, on the frontend
// only; backend storage/comparison (already UTC, already authoritative) is
// unchanged.
const isoToLocalInput = (iso) => {
  if (!iso) return ''
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return ''
  const pad = (n) => String(n).padStart(2, '0')
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`
}
const localInputToIso = (value) => {
  if (!value) return null
  const date = new Date(value) // datetime-local strings parse as local time
  return Number.isNaN(date.getTime()) ? null : date.toISOString()
}

// One-attempt-per-student redesign: attempt_limit/result_selection_rule are
// deliberately absent here and never sent by submit() below — the backend
// now defaults them itself for a new assessment (attempt_limit=1,
// result_selection_rule='highest') and leaves an existing assessment's
// values untouched on update (StoreAssessmentRequest validates both as
// 'sometimes' — see AssessmentManagementController::store()/update()).
const emptyAssessment = () => ({
  title: '', type: ASSESSMENT_TYPE.SESSION_QUIZ, form_count: 1,
  randomize_item_order: true, randomize_option_order: true, duration_minutes: 45,
  result_release_mode: 'manual', scheduled_release_at: '',
  available_from: '', last_allowed_start: '',
})

// UX-2F: the "immediately knowable" rules mirrored from the backend, checked
// before ever hitting the network. Never invents a stricter rule than
// Laravel's own (StoreAssessmentRequest) — only front-loads the same ones.
const validateAssessmentClientSide = (form) => {
  const errors = {}
  if (!String(form.title || '').trim()) {
    errors.title = 'Assessment title is required.'
  }
  if (form.available_from && form.last_allowed_start) {
    const from = new Date(form.available_from)
    const until = new Date(form.last_allowed_start)
    if (!Number.isNaN(from.getTime()) && !Number.isNaN(until.getTime()) && until < from) {
      errors.last_allowed_start = 'Last allowed start must be after Available From.'
    }
  }
  if (form.result_release_mode === 'scheduled' && !form.scheduled_release_at) {
    errors.scheduled_release_at = 'Scheduled release time is required for scheduled release.'
  }
  return errors
}

function AssessmentEditor({ assessment, onClose, onSaved }) {
  // Verified from actual application state (the assessment prop this modal
  // was opened with), never inferred from any button label.
  const isEditing = Boolean(assessment)
  // TZ-1: convert the three server-supplied UTC ISO datetimes into the
  // browser's local datetime-local shape exactly once, on load.
  const [form, setForm] = useState(() => {
    const base = assessment || emptyAssessment()
    return {
      ...base,
      scheduled_release_at: isoToLocalInput(base.scheduled_release_at),
      available_from: isoToLocalInput(base.available_from),
      last_allowed_start: isoToLocalInput(base.last_allowed_start),
    }
  })
  const [error, setError] = useState('')
  // UX-2F: inline field errors — client-side "immediately knowable" checks
  // merged with Laravel's mapped 422 response. Kept separate from `error`,
  // which stays reserved for network/500/unexpected-failure banners.
  const [fieldErrors, setFieldErrors] = useState({})
  const [busy, setBusy] = useState(false)

  const set = (key) => (event) => {
    const value = event.target.type === 'checkbox' ? event.target.checked : event.target.value
    setForm((current) => ({ ...current, [key]: value }))
    // Clear a field's inline error as soon as the user changes it — a stale
    // error must not linger once they've acted on it.
    setFieldErrors((current) => {
      if (!current[key]) return current
      const next = { ...current }
      delete next[key]
      return next
    })
  }

  const submit = async (event) => {
    event.preventDefault()
    setError('')

    const clientErrors = validateAssessmentClientSide(form)
    if (Object.keys(clientErrors).length > 0) {
      setFieldErrors(clientErrors)
      focusFirstError(clientErrors)
      return
    }

    setBusy(true)
    setFieldErrors({})
    const payload = {
      ...form,
      form_count: Number(form.form_count),
      duration_minutes: form.duration_minutes ? Number(form.duration_minutes) : null,
      // TZ-1: convert the local datetime-local values back to UTC instants.
      scheduled_release_at: localInputToIso(form.scheduled_release_at),
      available_from: localInputToIso(form.available_from),
      last_allowed_start: localInputToIso(form.last_allowed_start),
    }
    // Assigned Groups now lives in Assessment Builder's Academic Scope
    // section, persisted independently there. `form` (built from the
    // `assessment` prop when editing) still carries the group fields the
    // assessment happened to have when this modal opened — explicitly drop
    // them rather than resend possibly-stale data. AssessmentManagement
    // Controller::update() only syncs groups when `group_ids` is present in
    // the request at all, so omitting the key here leaves whatever is
    // currently assigned untouched.
    delete payload.group_ids
    delete payload.groups
    try {
      await (assessment ? updateManagedAssessment(assessment.id, payload) : createManagedAssessment(payload))
      onSaved()
    } catch (failure) {
      if (isValidationFailure(failure)) {
        const mapped = fieldErrorsFromFailure(failure)
        setFieldErrors(mapped)
        focusFirstError(mapped)
      } else {
        setError(failure.message)
      }
    } finally {
      setBusy(false)
    }
  }

  const cls = (name) => `${inputClass}${errorRingClass(Boolean(fieldErrors[name]))}`
  const describedBy = (name) => (fieldErrors[name] ? `field-${name}-error` : undefined)

  return <Modal title={isEditing ? 'Assessment settings' : 'Create assessment'} onClose={onClose} size="xl">
    <form onSubmit={submit} className="space-y-6" noValidate>
      {error && <p className="rounded-xl bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">{error}</p>}
      {Object.keys(fieldErrors).length > 0 && (
        <p className="rounded-xl bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">Please correct the highlighted fields.</p>
      )}

      <section className="space-y-3">
        <p className={sectionLabelClass}>Assessment</p>
        <div className="mb-3">
          <label htmlFor="field-title" className={labelClass}>Title</label>
          <input
            id="field-title" required value={form.title} onChange={set('title')} className={cls('title')}
            aria-invalid={Boolean(fieldErrors.title) || undefined} aria-describedby={describedBy('title')}
          />
          <FieldError id="field-title-error" message={fieldErrors.title} />
        </div>
        <div className="grid gap-3 sm:grid-cols-2">
          <label className={labelClass}>Assessment type
            <select id="field-type" value={form.type} onChange={set('type')} className={cls('type')} aria-invalid={Boolean(fieldErrors.type) || undefined} aria-describedby={describedBy('type')}>{Object.values(ASSESSMENT_TYPE).map((type) => <option key={type} value={type}>{TYPE_LABELS[type]}</option>)}</select>
            <FieldError id="field-type-error" message={fieldErrors.type} />
          </label>
          <label className={labelClass}>Equivalent forms
            <input id="field-form_count" min="1" max="10" type="number" value={form.form_count} onChange={set('form_count')} className={cls('form_count')} aria-invalid={Boolean(fieldErrors.form_count) || undefined} aria-describedby={describedBy('form_count')} />
            <FieldError id="field-form_count-error" message={fieldErrors.form_count} />
          </label>
        </div>
      </section>

      <section className="space-y-3 border-t border-slate-100 pt-5">
        <p className={sectionLabelClass}>Attempt &amp; Results</p>
        {/* One-attempt-per-student redesign: Attempt limit / Result rule are
            no longer shown — every student gets exactly one attempt, so
            neither setting has anything to control any more. The backend
            still accepts and stores both (attempt_limit defaults to 1,
            result_selection_rule to 'highest') for API/data backward
            compatibility with assessments created before this change. */}
        <p className="text-[11px] font-semibold text-slate-400">Every student receives exactly one attempt.</p>
        <div className="grid gap-3 sm:grid-cols-2">
          <label className={labelClass}>Duration (minutes)
            <input id="field-duration_minutes" min="1" type="number" placeholder="Untimed" value={form.duration_minutes || ''} onChange={set('duration_minutes')} className={cls('duration_minutes')} aria-invalid={Boolean(fieldErrors.duration_minutes) || undefined} aria-describedby={describedBy('duration_minutes')} />
            <span className="mt-1 block text-[10px] font-medium text-slate-400">Time starts when the student begins.</span>
            <FieldError id="field-duration_minutes-error" message={fieldErrors.duration_minutes} />
          </label>
          <label className={labelClass}>Release mode
            <select id="field-result_release_mode" value={form.result_release_mode} onChange={set('result_release_mode')} className={cls('result_release_mode')} aria-invalid={Boolean(fieldErrors.result_release_mode) || undefined} aria-describedby={describedBy('result_release_mode')}><option value="manual">Manual</option><option value="immediate">Immediate</option><option value="scheduled">Scheduled</option></select>
            <FieldError id="field-result_release_mode-error" message={fieldErrors.result_release_mode} />
          </label>
          {form.result_release_mode === 'scheduled' && (
            <label className={labelClass}>Scheduled release
              <input id="field-scheduled_release_at" required type="datetime-local" value={form.scheduled_release_at} onChange={set('scheduled_release_at')} className={cls('scheduled_release_at')} aria-invalid={Boolean(fieldErrors.scheduled_release_at) || undefined} aria-describedby={describedBy('scheduled_release_at')} />
              <FieldError id="field-scheduled_release_at-error" message={fieldErrors.scheduled_release_at} />
            </label>
          )}
        </div>
      </section>

      <section className="space-y-3 border-t border-slate-100 pt-5">
        <p className={sectionLabelClass}>Availability</p>
        <div className="grid gap-3 sm:grid-cols-2">
          <label className={labelClass}>Available From
            <input id="field-available_from" type="datetime-local" value={form.available_from} onChange={set('available_from')} className={cls('available_from')} aria-invalid={Boolean(fieldErrors.available_from) || undefined} aria-describedby={describedBy('available_from')} />
            <span className="mt-1 block text-[10px] font-medium text-slate-400">Earliest time students can start.</span>
            <FieldError id="field-available_from-error" message={fieldErrors.available_from} />
          </label>
          <label className={labelClass}>
            <span className="inline-flex items-center gap-1">
              Last Allowed Start
              <span tabIndex={0} title="Existing attempts continue until their timer expires." className="inline-flex cursor-help text-slate-400 outline-none hover:text-slate-600 focus:text-slate-600">
                <Info size={12} />
              </span>
            </span>
            <input id="field-last_allowed_start" type="datetime-local" value={form.last_allowed_start} onChange={set('last_allowed_start')} className={cls('last_allowed_start')} aria-invalid={Boolean(fieldErrors.last_allowed_start) || undefined} aria-describedby={describedBy('last_allowed_start')} />
            <span className="mt-1 block text-[10px] font-medium text-slate-400">Latest time a new attempt can start.</span>
            <FieldError id="field-last_allowed_start-error" message={fieldErrors.last_allowed_start} />
          </label>
        </div>
      </section>

      <section className="space-y-2 border-t border-slate-100 pt-5">
        <p className={sectionLabelClass}>Randomization</p>
        <div className="grid gap-2 rounded-xl bg-slate-50 p-3 text-xs font-semibold text-slate-700 sm:grid-cols-2">
          <label className="flex gap-2">
            <input type="checkbox" checked={form.randomize_item_order} onChange={set('randomize_item_order')} />
            <span>Randomize item order<span className="mt-0.5 block text-[10px] font-medium text-slate-400">Shuffle the order of questions in each form.</span></span>
          </label>
          <label className="flex gap-2">
            <input type="checkbox" checked={form.randomize_option_order} onChange={set('randomize_option_order')} />
            <span>Randomize option order<span className="mt-0.5 block text-[10px] font-medium text-slate-400">Shuffle answer choices for applicable questions.</span></span>
          </label>
        </div>
      </section>

      <div className="flex justify-end gap-2 border-t border-slate-100 pt-5">
        <button type="button" onClick={onClose} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold">Cancel</button>
        <button disabled={busy} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white">
          {isEditing ? (busy ? 'Saving…' : 'Save Changes') : (busy ? 'Creating…' : 'Create Assessment')}
        </button>
      </div>
    </form>
  </Modal>
}

// Diploma → Topic cascading scope: the same Modal-shell + summary-card +
// Cancel/Confirm pattern already used throughout this codebase
// (ConfirmRetireModal in QuestionBank.jsx, the delete-confirmation in
// MaterialLibrary.jsx) — never a native window.confirm(). Only rendered
// when switching the explicit fallback Diploma would remove existing rows;
// Cancel leaves the current diploma and every row untouched.
function DiplomaChangeConfirmModal({ diplomaName, incompatibleGroupCount = 0, incompatibleTopicCount = 0, onCancel, onConfirm }) {
  return (
    <Modal title="Change diploma?" onClose={onCancel} size="lg">
      <div className="space-y-4">
        <p className="text-sm text-slate-600">
          Changing diploma to <span className="font-bold text-ink-950">{diplomaName || 'this diploma'}</span> will remove items outside the new academic scope.
        </p>
        <div className="space-y-1.5 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-800">
          {incompatibleGroupCount > 0 && <p>{incompatibleGroupCount} assigned group{incompatibleGroupCount === 1 ? '' : 's'} will be removed.</p>}
          {incompatibleTopicCount > 0 && <p>{incompatibleTopicCount} blueprint topic row{incompatibleTopicCount === 1 ? '' : 's'} will be removed.</p>}
        </div>
        <p className="text-[10px] leading-4 text-slate-400">
          Group changes are saved immediately. Blueprint changes are saved when you save the blueprint.
        </p>
        <div className="flex justify-end gap-2 pt-1">
          <button type="button" onClick={onCancel} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700">Cancel</button>
          <button type="button" onClick={onConfirm} className="rounded-xl bg-rose-700 px-4 py-2.5 text-xs font-bold text-white hover:bg-rose-800">Change diploma</button>
        </div>
      </div>
    </Modal>
  )
}

// Background AI generation cancel confirmation — same shared Modal +
// summary-card + Cancel/Confirm pattern as DiplomaChangeConfirmModal above
// (never a native window.confirm()).
function CancelAiGenerationModal({ busy, error, onCancel, onConfirm }) {
  return (
    <Modal title="Cancel generation?" onClose={busy ? () => {} : onCancel} size="lg">
      <div className="space-y-4">
        <p className="text-sm text-slate-600">
          No further batches will be generated for this assessment.
        </p>
        <p className="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs font-semibold text-slate-600">
          Already-generated questions will remain in Question Review. Only future batches will stop.
        </p>
        {error && <p className="rounded-xl bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">{error}</p>}
        <div className="flex justify-end gap-2 pt-1">
          <button type="button" disabled={busy} onClick={onCancel} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 disabled:opacity-60">Keep generating</button>
          <button type="button" disabled={busy} onClick={onConfirm} className="rounded-xl bg-rose-700 px-4 py-2.5 text-xs font-bold text-white hover:bg-rose-800 disabled:opacity-60">
            {busy ? 'Cancelling…' : 'Cancel generation'}
          </button>
        </div>
      </div>
    </Modal>
  )
}

const blankBlueprint = () => ({
  total_marks: '',
  rows: [],
  type_counts: Object.values(QUESTION_TYPE).map((question_type) => ({ question_type, item_count: 0 })),
})

export default function AssessmentBuilder({ onNavigate, pageParams }) {
  const { user, can, activeRole } = useUser()
  const canRelease = can(CAPABILITY.ASSESSMENT_RELEASE)
  const canCreate = can(CAPABILITY.ASSESSMENT_CREATE)
  const canUpdate = can(CAPABILITY.ASSESSMENT_UPDATE)
  const canPublish = can(CAPABILITY.ASSESSMENT_PUBLISH)
  // Only the assembly authority (Academic Administrator) has this page — Instructor
  // and System Administrator never see the hand-off, matching the backend policy.
  const canReachFormAssembly = isPageAllowed(activeRole, 'form-assembly')
  const canReachTaxonomy = isPageAllowed(activeRole, 'topic-taxonomy')
  const [assessments, setAssessments] = useState([])
  // Incremental-load fix: the Assessments panel used to fetch the requester's
  // entire assessment set in one shot, which made the section (and the whole
  // page) grow indefinitely as more assessments were created. Now loaded one
  // page at a time — `assessmentsMeta` tracks the backend's own pagination
  // envelope (current_page/last_page/per_page/total) so loadMoreAssessments()
  // knows when to stop; `loadingMoreAssessments` only drives the small
  // "Loading more…" footer, never the page's own `loading` skeleton.
  const [assessmentsMeta, setAssessmentsMeta] = useState(null)
  const [loadingMoreAssessments, setLoadingMoreAssessments] = useState(false)
  const [topics, setTopics] = useState([])
  const [modules, setModules] = useState([])
  const [structures, setStructures] = useState([])
  // Pre-select an assessment handed over from Form Assembly (page-registry params).
  const [selectedId, setSelectedId] = useState(() => pageParams?.assessmentId || pageParams?.assessment_id || '')
  const [blueprint, setBlueprint] = useState(blankBlueprint())
  // Fingerprint of the blueprint as last loaded/saved on the server — used to
  // block AI generation while the screen shows unsaved changes.
  const [savedFingerprint, setSavedFingerprint] = useState(() => blueprintFingerprint(blankBlueprint()))
  // Global approved-pool readiness cells (status = APPROVED only, no source filter)
  // from /api/bank/readiness — the same rows Form Assembly uses.
  const [readiness, setReadiness] = useState([])
  // Form Assembly readiness/helper-text feature: the same endpoint's
  // additive `pending_ai` rows (source IN [ai, ai_generated], status IN
  // [draft, in_review]) — read-only visibility only, never folded into
  // `readiness` above or into the APPROVED-only coverage math.
  const [pendingAi, setPendingAi] = useState([])
  const [generating, setGenerating] = useState(false)
  // Background, click-once batched AI generation (see the audit) — the
  // current task for the SELECTED assessment only; reset whenever the
  // selection changes so a task from a previously-viewed assessment never
  // bleeds into this one's progress card/button.
  const [aiTask, setAiTask] = useState(null)
  const [confirmCancelAiTask, setConfirmCancelAiTask] = useState(false)
  const [cancellingAiTask, setCancellingAiTask] = useState(false)
  const [cancelAiTaskError, setCancelAiTaskError] = useState('')
  const [editor, setEditor] = useState(undefined)
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState('')
  const [error, setError] = useState('')
  // UX-2F: inline blueprint field errors (total_marks, rows.{i}.*, type_counts.{i}.*),
  // mapped from Laravel's 422 response — separate from `error`, which stays
  // reserved for network/500/unexpected-failure banners.
  const [blueprintErrors, setBlueprintErrors] = useState({})

  // Integration-audit Step 6: an advisory, explicit-action suggestion of
  // per-difficulty marks for NEW question authoring — never written back
  // into the blueprint or any question automatically.
  const [markSuggestion, setMarkSuggestion] = useState(null)
  const [allocatingMarks, setAllocatingMarks] = useState(false)
  const [allocateMarksError, setAllocateMarksError] = useState('')

  const readinessInFlight = useRef(false)
  const lastReadinessAt = useRef(0)
  // Guards loadMoreAssessments() against a second scroll-triggered call
  // firing while the first page-N+1 request is still in flight — same
  // in-flight-ref pattern readinessInFlight above already uses.
  const assessmentsPageInFlight = useRef(false)

  const refreshReadiness = useCallback(async (force = false) => {
    if (readinessInFlight.current) return
    if (!force && Date.now() - lastReadinessAt.current < 4000) return
    readinessInFlight.current = true
    try {
      const data = await getBankReadiness()
      setReadiness(Array.isArray(data?.items) ? data.items : [])
      setPendingAi(Array.isArray(data?.pending_ai) ? data.pending_ai : [])
      lastReadinessAt.current = Date.now()
    } catch { /* keep the stale coverage rather than blanking the panel */ }
    finally { readinessInFlight.current = false }
  }, [])

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const [assessmentData, topicData, structureData, moduleData, readinessData] = await Promise.all([
        listManagedAssessments({ page: 1, perPage: ASSESSMENTS_PAGE_SIZE }),
        listTopics(),
        fetchCollection(portalPaths.academicStructure).catch(() => []),
        listAcademicModules().catch(() => []),
        getBankReadiness().catch(() => ({ items: [], pending_ai: [] })),
      ])
      const items = assessmentData.items || []
      setAssessments(items)
      setAssessmentsMeta(assessmentData.meta || null)
      setTopics(Array.isArray(topicData) ? topicData : topicData.items || [])
      setStructures(Array.isArray(structureData) ? structureData : structureData?.items || [])
      setModules(Array.isArray(moduleData) ? moduleData : moduleData?.items || [])
      setReadiness(Array.isArray(readinessData?.items) ? readinessData.items : [])
      setPendingAi(Array.isArray(readinessData?.pending_ai) ? readinessData.pending_ai : [])
      lastReadinessAt.current = Date.now()
      // Incremental-load fix: page 1 never contains every assessment, so "not
      // found in the currently loaded page" no longer means "no longer
      // exists" (this app has no delete/archive action for assessments, so a
      // selection can only ever be stale by being on an as-yet-unloaded
      // page, never by pointing at a genuinely removed record). Only fall
      // back to the first item when there was truly no selection yet — an
      // existing selection (including a mutation like publish/submit-review
      // that just ran on it) is always preserved, even while its own page
      // hasn't been (re-)fetched.
      setSelectedId((current) => current || items[0]?.id || '')
    } catch (failure) { setError(failure.message) } finally { setLoading(false) }
  }, [])
  useEffect(() => { load() }, [load])

  // Incremental-load fix: fetches the next assessments page and appends it —
  // never replaces what's already loaded. Guarded against concurrent calls
  // (assessmentsPageInFlight, same pattern as readinessInFlight above) and
  // against re-fetching past the last page. Dedupes by id defensively (a
  // page boundary shifting by one row, if an assessment is created between
  // two scroll-triggered fetches, could otherwise repeat a row).
  const loadMoreAssessments = useCallback(async () => {
    if (assessmentsPageInFlight.current) return
    if (!assessmentsMeta || assessmentsMeta.current_page >= assessmentsMeta.last_page) return
    assessmentsPageInFlight.current = true
    setLoadingMoreAssessments(true)
    try {
      const nextPage = assessmentsMeta.current_page + 1
      const data = await listManagedAssessments({ page: nextPage, perPage: ASSESSMENTS_PAGE_SIZE })
      const newItems = data.items || []
      setAssessments((current) => {
        const seen = new Set(current.map((item) => String(item.id)))
        return [...current, ...newItems.filter((item) => !seen.has(String(item.id)))]
      })
      if (data.meta) setAssessmentsMeta(data.meta)
    } catch (failure) {
      setError(failure.message)
    } finally {
      assessmentsPageInFlight.current = false
      setLoadingMoreAssessments(false)
    }
  }, [assessmentsMeta])

  // Near-bottom detection on the Assessments list's OWN scroll container only
  // (never window/page scroll) — same `scrollHeight - scrollTop - clientHeight`
  // pattern Assistant.jsx's chat pane already uses, with a threshold that
  // starts the next fetch slightly before the user hits the true bottom.
  const handleAssessmentsScroll = useCallback((event) => {
    const el = event.currentTarget
    if (el.scrollHeight - el.scrollTop - el.clientHeight < 120) loadMoreAssessments()
  }, [loadMoreAssessments])

  // Approvals happen on another page — re-check coverage when the tab regains
  // focus so it can update without a full reload. Throttled inside refreshReadiness.
  useEffect(() => {
    const onFocus = () => refreshReadiness()
    window.addEventListener('focus', onFocus)
    document.addEventListener('visibilitychange', onFocus)
    return () => {
      window.removeEventListener('focus', onFocus)
      document.removeEventListener('visibilitychange', onFocus)
    }
  }, [refreshReadiness])

  useEffect(() => {
    setBlueprintErrors({})
    if (!selectedId) {
      const blank = blankBlueprint()
      setBlueprint(blank)
      setSavedFingerprint(blueprintFingerprint(blank))
      return
    }
    getBlueprint(selectedId).then((data) => {
      const next = blueprintFromServer(data)
      setBlueprint(next)
      setSavedFingerprint(blueprintFingerprint(next))
    }).catch((failure) => setError(failure.message))
  }, [selectedId])

  const selected = useMemo(() => assessments.find((item) => String(item.id) === String(selectedId)), [assessments, selectedId])

  // Assigned Groups — moved here from AssessmentEditor (see the audit): one
  // Academic Scope, shared by Groups and Topics alike. `assignedGroups` is
  // local editing state seeded from the authoritative `selected.groups`
  // whenever a different assessment is opened (not on every `assessments`
  // refresh — see below — so a background save from persistGroups() below
  // never fights with an in-flight local edit). Keyed on `loading` too so
  // an assessment pre-selected via pageParams (Form Assembly hand-off)
  // still gets seeded once the initial load actually resolves.
  //
  // Declared here (ahead of inferredDiplomaId/the seeding effect below,
  // which both read `assignedGroups`) to fix a temporal-dead-zone crash:
  // this state must exist before anything referencing it runs — plain
  // reordering only, no logic changed.
  const [assignedGroups, setAssignedGroups] = useState([])
  const [groupsSaving, setGroupsSaving] = useState(false)
  const [groupsSaveStatus, setGroupsSaveStatus] = useState('') // '' | 'saved' | 'error'
  const [groupsSaveError, setGroupsSaveError] = useState('')
  const groupSaveSeq = useRef(0)

  // MST-72 step 1: "Attach to Session" — local-only UI state for attaching
  // the CURRENTLY selected (existing) session_quiz assessment to an academic
  // session via the existing WorkPlacement attach endpoint (attachWorkItem()
  // extended to optionally carry an existing assessment id — see
  // assessmentCore.js). `attachedSessionTitle` is a same-session, post-attach
  // confirmation only (no new fetch is added to look this up on page load —
  // see the audit this builds on); it resets whenever the selected
  // assessment changes.
  const [attachSessionNodeId, setAttachSessionNodeId] = useState('')
  const [attachingToSession, setAttachingToSession] = useState(false)
  const [attachSessionError, setAttachSessionError] = useState('')
  const [attachedSessionTitle, setAttachedSessionTitle] = useState('')

  useEffect(() => {
    const current = assessments.find((item) => String(item.id) === String(selectedId))
    const groups = Array.isArray(current?.groups) ? current.groups.map((g) => ({ id: g.id, name: g.name })) : []
    setAssignedGroups(groups)
    setGroupsSaveStatus('')
    setGroupsSaveError('')
    setAttachSessionNodeId('')
    setAttachSessionError('')
    setAttachedSessionTitle('')
    // eslint-disable-next-line react-hooks/exhaustive-deps -- intentionally NOT
    // depending on `assessments` itself: a later save-driven assessments
    // update (see persistGroups) must never re-seed and clobber a newer,
    // still-in-flight local edit. Only re-seed when the user switches
    // assessments, or once the initial load resolves.
  }, [selectedId, loading])

  // Diploma → Topic cascading scope (see the audit + debug report).
  // `inferredDiplomaId`: academic_scope only auto-locks for Instructor —
  // Academic Administrator is never auto-locked by a user academic_scope
  // value, only by the selected assessment's own assigned groups — and it
  // is never overridable from here (product decision: no competing manual
  // override of an already-assigned scope). `explicitDiplomaId` only
  // matters as a fallback when nothing can be inferred;
  // resolveAssessmentDiplomaScope is the single place that reconciles the
  // two plus the blueprint's own rows.
  const inferredDiplomaId = useMemo(
    () => deriveInferredDiplomaId({ activeRole, user, selectedGroups: assignedGroups, structures }),
    [activeRole, user, assignedGroups, structures],
  )

  // Academic Administrator's explicit Diploma. THE FIX (see the debug
  // report): once this is set — whether by the one-time seed below or by
  // the user's own pick — it is the sole authority for this role and is
  // NEVER recomputed from groups/rows again. `explicitDiplomaSeededFor`
  // guards the one-time seed per assessment so a later group change can
  // never re-trigger it (that re-triggering was the actual bug: picking a
  // Group used to make the screen fall back into read-only "auto-detected"
  // mode because the old inference ran unconditionally on every render).
  const [explicitDiplomaId, setExplicitDiplomaId] = useState('')
  // Holds the newly-picked diploma while an in-app confirmation is open for
  // a change that would remove incompatible existing rows; null otherwise.
  const [pendingDiplomaChange, setPendingDiplomaChange] = useState(null)
  const explicitDiplomaSeededFor = useRef(null)

  // A different assessment was opened — clear the previous one's explicit
  // pick and allow one fresh seed attempt.
  useEffect(() => {
    setExplicitDiplomaId('')
    setPendingDiplomaChange(null)
    explicitDiplomaSeededFor.current = null
  }, [selectedId])

  // One-time initialization only (§15 of the fix): for Academic
  // Administrator, seed explicitDiplomaId from existing single-diploma
  // groups, then existing single-diploma blueprint rows — a normal,
  // editable preselection, never a lock. Retries on each render until it
  // either succeeds or the user picks manually (whichever comes first),
  // since `assignedGroups` is synchronously available on assessment select
  // but `blueprint.rows` loads asynchronously a moment later. Instructor
  // never uses explicitDiplomaId at all, so this never runs for them.
  useEffect(() => {
    if (activeRole === 'instructor') return
    if (!selectedId) return
    if (explicitDiplomaSeededFor.current === selectedId) return
    if (explicitDiplomaId) { explicitDiplomaSeededFor.current = selectedId; return }

    const seed = deriveInitialExplicitDiplomaId({ groups: assignedGroups, structures, rows: blueprint.rows, topics })
    if (seed) {
      setExplicitDiplomaId(seed)
      explicitDiplomaSeededFor.current = selectedId
    }
  }, [activeRole, selectedId, assignedGroups, structures, blueprint.rows, topics, explicitDiplomaId])

  // Groups belong to Assessment settings, not the Blueprint — persisted
  // immediately here via the existing updateManagedAssessment() endpoint,
  // never through saveBlueprint(). `selected` (AssessmentManagementResource)
  // already carries every field StoreAssessmentRequest validates, so it's a
  // complete, valid payload on its own; only group_ids actually changes.
  const persistGroups = useCallback(async (nextGroups) => {
    if (!selected) return
    const seq = ++groupSaveSeq.current
    setGroupsSaving(true)
    setGroupsSaveStatus('')
    setGroupsSaveError('')
    try {
      const payload = { ...selected, group_ids: nextGroups.map((g) => g.id) }
      delete payload.groups
      const updated = await updateManagedAssessment(selected.id, payload)
      if (seq !== groupSaveSeq.current) return // superseded by a later change — last state wins
      const savedAssessment = updated?.data?.data ?? updated?.data ?? updated
      if (savedAssessment?.id) {
        setAssessments((current) => current.map((a) => (String(a.id) === String(savedAssessment.id) ? savedAssessment : a)))
      }
      setGroupsSaving(false)
      setGroupsSaveStatus('saved')
    } catch (failure) {
      if (seq !== groupSaveSeq.current) return
      setGroupsSaving(false)
      setGroupsSaveStatus('error')
      setGroupsSaveError(failure.message || 'Unable to save assigned groups.')
      // Roll back to the last known-persisted value — never leave the UI
      // showing a selection that didn't actually make it to the server.
      setAssignedGroups(Array.isArray(selected.groups) ? selected.groups.map((g) => ({ id: g.id, name: g.name })) : [])
    }
  }, [selected])

  const toggleGroup = (group) => {
    const isAssigned = assignedGroups.some((g) => String(g.id) === String(group.id))
    const next = isAssigned
      ? assignedGroups.filter((g) => String(g.id) !== String(group.id))
      : [...assignedGroups, { id: group.id, name: group.name }]
    setAssignedGroups(next)
    persistGroups(next)
  }

  const diplomaScope = useMemo(
    () => resolveAssessmentDiplomaScope({ activeRole, inferredDiplomaId, explicitDiplomaId, rows: blueprint.rows, topics, groups: assignedGroups, structures }),
    [activeRole, inferredDiplomaId, explicitDiplomaId, blueprint.rows, topics, assignedGroups, structures],
  )
  const effectiveDiplomaId = diplomaScope.diplomaId || ''
  const effectiveDiploma = useMemo(
    () => structures.find((d) => String(d.id) === String(effectiveDiplomaId)) || null,
    [structures, effectiveDiplomaId],
  )
  // Bug fix: a diploma object's own `sessions` field (from
  // /api/academic/structure, AcademicStructureController::diplomaData()) is
  // a plain COUNT, not the list — the actual session nodes live under
  // `session_nodes` (both diploma-direct and course-nested sessions,
  // already flattened server-side). sessionOptions() is the same helper
  // AcademicWorkspace/UploadMaterialForm/etc. already use for this exact
  // field, reused here rather than re-deriving it locally.
  const availableSessions = useMemo(
    () => sessionOptions(effectiveDiploma ? [effectiveDiploma] : []),
    [effectiveDiploma],
  )
  // Diplomas selectable in the explicit fallback dropdown — every real
  // diploma is offered; nothing here needs its own filtering.
  const selectableDiplomas = structures

  const availableModules = useMemo(
    () => filterModulesByDiploma(modules, topics, effectiveDiplomaId),
    [modules, topics, effectiveDiplomaId],
  )
  const availableGroups = useMemo(
    () => groupsForDiploma(structures, effectiveDiplomaId),
    [structures, effectiveDiplomaId],
  )
  // Assigned groups that fall outside the currently-offered candidate list
  // (a different diploma, or an unresolvable legacy assignment) — kept
  // visible and individually removable rather than silently hidden.
  const outOfScopeGroups = useMemo(
    () => assignedGroups.filter((g) => !availableGroups.some((candidate) => String(candidate.id) === String(g.id))),
    [assignedGroups, availableGroups],
  )
  // Assigned groups that DO belong to the current diploma — the pills shown
  // under the dropdown. Old-diploma groups never appear here (only in
  // outOfScopeGroups above), so switching diploma never leaves stale
  // options behind.
  const assignedInScopeGroups = useMemo(
    () => assignedGroups.filter((g) => availableGroups.some((candidate) => String(candidate.id) === String(g.id))),
    [assignedGroups, availableGroups],
  )
  // The dropdown's own option list: current-diploma groups not already assigned.
  const selectableGroupsForDropdown = useMemo(() => {
    const assignedIds = new Set(assignedGroups.map((g) => String(g.id)))
    return availableGroups.filter((g) => !assignedIds.has(String(g.id)))
  }, [availableGroups, assignedGroups])

  const topicState = topicSelectionState({ diplomaId: effectiveDiplomaId, loading, optionCount: availableModules.length })
  const groupState = topicSelectionState({ diplomaId: effectiveDiplomaId, loading, optionCount: availableGroups.length })

  const handleAddGroup = (event) => {
    const groupId = event.target.value
    if (!groupId) return
    const candidate = availableGroups.find((g) => String(g.id) === String(groupId))
    if (candidate) toggleGroup(candidate)
    event.target.value = ''
  }

  const handleDiplomaSelect = (event) => {
    const newDiplomaId = event.target.value
    if (!newDiplomaId) return
    const incompatibleRows = rowsIncompatibleWithDiploma(blueprint.rows, topics, newDiplomaId)
    const incompatibleGroups = groupsIncompatibleWithDiploma(assignedGroups, structures, newDiplomaId)
    if (incompatibleRows.length === 0 && incompatibleGroups.length === 0) {
      setExplicitDiplomaId(newDiplomaId)
      return
    }
    setPendingDiplomaChange({
      diplomaId: newDiplomaId,
      incompatibleTopicIds: new Set(incompatibleRows.map((row) => String(row.topic_id))),
      incompatibleGroupIds: new Set(incompatibleGroups.map((group) => String(group.id))),
    })
  }

  const confirmDiplomaChange = () => {
    if (!pendingDiplomaChange) return
    const { diplomaId: newDiplomaId, incompatibleTopicIds, incompatibleGroupIds } = pendingDiplomaChange

    setBlueprint((current) => ({
      ...current,
      rows: current.rows.filter((row) => !incompatibleTopicIds.has(String(row.topic_id))),
    }))

    if (incompatibleGroupIds.size > 0) {
      const nextGroups = assignedGroups.filter((group) => !incompatibleGroupIds.has(String(group.id)))
      setAssignedGroups(nextGroups)
      persistGroups(nextGroups)
    }

    setExplicitDiplomaId(newDiplomaId)
    setPendingDiplomaChange(null)
  }

  const cancelDiplomaChange = () => setPendingDiplomaChange(null)

  const selectableModules = useMemo(() => {
    const selectedTopicIds = new Set(blueprint.rows.map((r) => String(r.topic_id)))
    return availableModules.filter((m) => !selectedTopicIds.has(String(m.id || m.topic_id)))
  }, [availableModules, blueprint.rows])

  const selectedModulePills = useMemo(() => {
    return blueprint.rows.map((row) => {
      const mod = modules.find((m) => String(m.id || m.topic_id) === String(row.topic_id))
      const topic = topics.find((t) => String(t.id) === String(row.topic_id))
      return {
        id: row.topic_id,
        name: mod?.name || topic?.name || `Module #${row.topic_id}`,
      }
    })
  }, [blueprint.rows, modules, topics])

  const handleAddModule = (event) => {
    const moduleId = event.target.value
    if (!moduleId) return
    if (!blueprint.rows.some((r) => String(r.topic_id) === String(moduleId))) {
      setBlueprint((current) => ({
        ...current,
        rows: [
          ...current.rows,
          { topic_id: moduleId, easy_count: 0, medium_count: 0, hard_count: 0, session_ids: [] },
        ],
      }))
    }
    event.target.value = ''
  }

  const handleRemoveModule = (moduleId) => {
    setBlueprint((current) => ({
      ...current,
      rows: current.rows.filter((r) => String(r.topic_id) !== String(moduleId)),
    }))
  }

  const handleAddSessionToRow = (rowIndex, sessionId) => {
    if (!sessionId) return
    setBlueprint((current) => ({
      ...current,
      rows: current.rows.map((row, idx) => {
        if (idx !== rowIndex) return row
        const currentSessionIds = row.session_ids || []
        if (currentSessionIds.some((id) => String(id) === String(sessionId))) return row
        return {
          ...row,
          session_ids: [...currentSessionIds, sessionId],
        }
      }),
    }))
  }

  const handleRemoveSessionFromRow = (rowIndex, sessionId) => {
    setBlueprint((current) => ({
      ...current,
      rows: current.rows.map((row, idx) => {
        if (idx !== rowIndex) return row
        return {
          ...row,
          session_ids: (row.session_ids || []).filter((id) => String(id) !== String(sessionId)),
        }
      }),
    }))
  }

  const rowItems = blueprint.rows.reduce((sum, row) => sum + Number(row.easy_count) + Number(row.medium_count) + Number(row.hard_count), 0)
  const typeItems = blueprint.type_counts.reduce((sum, row) => sum + Number(row.item_count), 0)
  // Integration-audit Step 6: the aggregate difficulty counts the allocate-marks
  // suggestion is computed from — summed across every topic row, same source
  // of truth as `rowItems` above.
  const aggregateDifficultyCounts = useMemo(() => blueprint.rows.reduce((acc, row) => ({
    easy: acc.easy + (Number(row.easy_count) || 0),
    medium: acc.medium + (Number(row.medium_count) || 0),
    hard: acc.hard + (Number(row.hard_count) || 0),
  }), { easy: 0, medium: 0, hard: 0 }), [blueprint.rows])
  // A stale suggestion (computed for a difficulty distribution/total that has
  // since changed) is actively misleading — clear it rather than let it drift.
  useEffect(() => { setMarkSuggestion(null); setAllocateMarksError('') }, [blueprintFingerprint(blueprint)])
  const suggestMarks = async () => {
    setAllocatingMarks(true)
    setAllocateMarksError('')
    try {
      setMarkSuggestion(await allocateMarks(Number(blueprint.total_marks), aggregateDifficultyCounts))
    } catch (failure) {
      setMarkSuggestion(null)
      setAllocateMarksError(failure.message || 'Unable to suggest marks for this distribution.')
    } finally {
      setAllocatingMarks(false)
    }
  }
  const changeRow = (index, key, value) => setBlueprint((current) => ({ ...current, rows: current.rows.map((row, rowIndex) => rowIndex === index ? { ...row, [key]: value } : row) }))
  const changeType = (index, value) => setBlueprint((current) => ({ ...current, type_counts: current.type_counts.map((row, rowIndex) => rowIndex === index ? { ...row, item_count: value } : row) }))
  const blueprintValid = Boolean(selected) && blueprint.rows.length > 0 && rowItems > 0 && rowItems === typeItems && Number(blueprint.total_marks) > 0

  // AI generation runs against the SAVED blueprint — never generate from a screen
  // that shows edits the server hasn't persisted.
  const blueprintDirty = blueprintFingerprint(blueprint) !== savedFingerprint

  const topicNameFor = useCallback((topicId) => {
    const key = String(topicId)
    const cell = readiness.find((c) => String(c.topic_id) === key && c.topic_name)
    if (cell?.topic_name) return cell.topic_name
    const mod = modules.find((m) => String(m.id || m.topic_id) === key)
    if (mod?.name || mod?.title) return mod.name || mod.title
    const topic = topics.find((t) => String(t.id) === key)
    return topic?.name || `Module #${topicId}`
  }, [readiness, modules, topics])

  // Approved-pool coverage for the SAVED graded blueprint. The calculation is the
  // shared computePoolCoverage helper (also used by Form Assembly) so both pages
  // report identically. See domain/assessmentCoverage.js for the semantics.
  const poolCoverage = useMemo(() => {
    if (!selected?.is_graded || !blueprintValid) return null
    return computePoolCoverage(blueprint, readiness, { resolveTopicName: topicNameFor, pendingAiCells: pendingAi })
  }, [selected, blueprintValid, blueprint, readiness, pendingAi, topicNameFor])

  // Canonical blueprint types the assessment AI path cannot currently produce.
  const aiUnsupportedTypeLabels = useMemo(() => blueprint.type_counts
    .filter((tc) => Number(tc.item_count) > 0 && !AI_SUPPORTED_TYPES.has(tc.question_type))
    .map((tc) => QUESTION_LABELS[tc.question_type] || tc.question_type), [blueprint.type_counts])

  // The academic is the approver, so they may still edit an assessment while it
  // is under their review; everyone else edits only Draft/Rejected work.
  const editableStatuses = activeRole === 'academic_administrator'
    ? ['draft', 'rejected', 'in_review']
    : ['draft', 'rejected']
  const blueprintLocked = !(canUpdate && editableStatuses.includes(selected?.status))

  // Backend re-checks Gate::authorize('update', $assessment) + diploma scope; this
  // only gates the button. AI can run only from a valid, saved, still-current
  // blueprint whose non-zero types are all AI-supported.
  const canGenerateWithAi = canUpdate
    && Boolean(selected?.is_graded)
    && editableStatuses.includes(selected?.status)
    && blueprintValid
    && !blueprintDirty
    && aiUnsupportedTypeLabels.length === 0

  // Background, click-once batched AI generation — page-independent
  // progress (see the audit). previousAiTaskRef lets loadAiTask detect a
  // NEW batch/status without making the comparison a side effect inside a
  // setState updater (React updater functions must stay pure).
  const previousAiTaskRef = useRef(null)
  const isMountedRef = useRef(true)
  useEffect(() => {
    isMountedRef.current = true
    return () => {
      isMountedRef.current = false
    }
  }, [])

  const loadAiTask = useCallback(async () => {
    if (!selected?.id) return
    try {
      const result = await fetchAssessmentAiGeneration(selected.id)
      if (!isMountedRef.current) return
      const previous = previousAiTaskRef.current
      // A new batch imported (or the task just reached a terminal state) —
      // refresh Approved pool coverage's own pending-AI visibility so it
      // stays in sync, without a second independent poll timer for it.
      if (!previous || result.task?.generated !== previous.generated || result.task?.status !== previous.status) {
        refreshReadiness(true)
      }
      previousAiTaskRef.current = result.task
      setAiTask(result.task)
    } catch {
      // Transient — the next poll tick (or the next selection change/mount) tries again.
    }
  }, [selected?.id, refreshReadiness])

  // Reset whenever the selected assessment changes, then fetch once immediately.
  useEffect(() => {
    previousAiTaskRef.current = null
    setAiTask(null)
    setConfirmCancelAiTask(false)
    setCancelAiTaskError('')
    if (selected?.id) loadAiTask()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [selected?.id])

  // Single interval, only while a task is active — cleared on every
  // dependency change (selection change via the effect above already resets
  // aiTask to null first, terminal state, or unmount).
  const aiTaskActive = isTaskActive(aiTask)
  useEffect(() => {
    if (!aiTaskActive) return undefined
    const timer = setInterval(loadAiTask, 4000)
    return () => clearInterval(timer)
  }, [aiTaskActive, loadAiTask])

  const cancelAiTask = async () => {
    if (!selected?.id) return
    setCancellingAiTask(true)
    setCancelAiTaskError('')
    try {
      const result = await cancelAssessmentAiGeneration(selected.id)
      previousAiTaskRef.current = result.task
      setAiTask(result.task)
      setConfirmCancelAiTask(false)
    } catch (failure) {
      setCancelAiTaskError(failure.message || 'Unable to cancel AI generation.')
    } finally {
      setCancellingAiTask(false)
    }
  }

  const save = async () => {
    if (!selected) return; setBusy(true); setError(''); setMessage(''); setBlueprintErrors({})
    try {
      await saveBlueprint(selected.id, buildBlueprintPayload(blueprint))
      setMessage('Blueprint saved and validated.')
      const freshData = await getBlueprint(selected.id)
      const next = blueprintFromServer(freshData)
      setBlueprint(next)
      setSavedFingerprint(blueprintFingerprint(next))
      refreshReadiness(true)
    } catch (failure) {
      if (isValidationFailure(failure)) {
        const mapped = fieldErrorsFromFailure(failure)
        setBlueprintErrors(mapped)
        focusFirstError(mapped)
      } else {
        setError(failure.message)
      }
    } finally {
      setBusy(false)
    }
  }
  const publish = async () => { if (!selected || !blueprintValid) return; setBusy(true); setError(''); setMessage(''); try { await publishManagedAssessment(selected.id); setMessage('Assessment published.'); await load() } catch (failure) { setError(failure.message) } finally { setBusy(false) } }
  // MST-72 step 1: attaches the EXISTING selected session_quiz assessment
  // (by id) to the chosen academic session, via the existing WorkPlacement
  // attach endpoint — never creates a second Assessment (see
  // WorkPlacementController::attach()'s existing-assessment branch).
  const attachToSession = async () => {
    if (!selected || !attachSessionNodeId) return
    setAttachingToSession(true)
    setAttachSessionError('')
    try {
      await attachWorkItem(attachSessionNodeId, 'quiz', undefined, selected.id)
      const sessionTitle = availableSessions.find((s) => String(s.id) === String(attachSessionNodeId))?.title
      setAttachedSessionTitle(sessionTitle || 'the selected session')
    } catch (failure) {
      setAttachSessionError(failure.message || 'Unable to attach this assessment to the selected session.')
    } finally {
      setAttachingToSession(false)
    }
  }
  const submitReview = async () => {
    if (!selected || !blueprintValid) return
    setBusy(true); setError(''); setMessage(''); setBlueprintErrors({})
    try {
      // Persist the blueprint the instructor sees before it reaches the academic.
      await saveBlueprint(selected.id, buildBlueprintPayload(blueprint))
      await submitAssessmentForReview(selected.id)
      setMessage('Assessment sent for Academic review.')
      await load()
    } catch (failure) {
      if (isValidationFailure(failure)) {
        const mapped = fieldErrorsFromFailure(failure)
        setBlueprintErrors(mapped)
        focusFirstError(mapped)
      } else {
        setError(failure.message)
      }
    } finally { setBusy(false) }
  }
  const decideReview = async (decision) => { if (!selected) return; const reason = decision === 'reject' ? window.prompt('Reason for rejection:') : ''; if (decision === 'reject' && !reason?.trim()) return; setBusy(true); setError(''); setMessage(''); try { await decideAssessmentReview(selected.id, decision, reason); setMessage(`Assessment ${decision === 'approve' ? 'approved' : 'rejected'}.`); await load() } catch (failure) { setError(failure.message) } finally { setBusy(false) } }
  const release = async () => { if (!selected) return; setBusy(true); setError(''); setMessage(''); try { await releaseAssessmentResults(selected.id); setMessage('Results released.') } catch (failure) { setError(failure.message) } finally { setBusy(false) } }

  return <div className="animate-in">
    <PageIntro title="Assessment Builder" description="Configure assessment defaults and one complete blueprint for comparable graded work." action={canCreate ? <button onClick={() => setEditor(null)} className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white"><Plus size={15} /> New assessment</button> : null} />
    {loading ? <StatGridSkeleton count={2} className="mb-6 xl:grid-cols-2" /> : <div className="mb-6 grid gap-4 sm:grid-cols-2"><StatCard icon={ClipboardCheck} label="Assessments" value={String(assessmentsMeta?.total ?? assessments.length)} /><StatCard icon={ClipboardCheck} label="Blueprint items" value={String(rowItems)} tone="blue" /></div>}
    {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}{message && <p className="mb-4 rounded-xl bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-700">{message}</p>}
    {loading ? <DetailSkeleton /> : !assessments.length ? <Panel><EmptyState icon={ClipboardCheck} title="No assessments yet" description="Create an assessment to configure its type defaults and blueprint." /></Panel> : <div className="grid gap-6 xl:grid-cols-[300px_1fr]">
      <Panel className="flex flex-col p-4 xl:h-0 xl:min-h-full xl:overflow-hidden">
        <p className="mb-3 shrink-0 text-xs font-bold uppercase tracking-wider text-slate-400">Assessments</p>
        {/* Incremental-load fix: plain xl:overflow-hidden alone never
            bounded this panel — overflow-hidden only clips AFTER a box
            already has a final size; it doesn't stop the panel's own
            (unboundedly growing) content from being what the grid's `auto`
            row track sizes itself to in the first place, so the row (and
            the whole page) kept growing with the assessment count. `xl:h-0`
            makes this panel contribute NOTHING to that row's auto-sizing —
            the Blueprint panel on the right (whose height is never
            artificially constrained) is left to size the row on its own —
            then `xl:min-h-full` stretches this panel back up, in the later
            layout pass, to exactly that now-resolved row height. Only then
            does xl:overflow-hidden + the list's xl:flex-1/min-h-0/overflow-
            y-auto below have an actual bounded box to scroll within. Pure
            CSS, no JS measurement. Unprefixed classes are unchanged so
            sub-xl (stacked) layout keeps today's existing grow-with-page
            behavior. */}
        <div onScroll={handleAssessmentsScroll} className="space-y-2 xl:min-h-0 xl:flex-1 xl:overflow-y-auto xl:pr-1">
          {assessments.map((assessment) => <button key={assessment.id} onClick={() => { setSelectedId(assessment.id); setMessage(''); setError('') }} className={`w-full rounded-2xl border p-4 text-left transition ${String(assessment.id) === String(selectedId) ? 'border-mint-400 bg-teal-50 shadow-sm' : 'border-slate-200 hover:border-slate-300 hover:bg-slate-50'}`}><div className="flex justify-between gap-2"><span className="text-sm font-bold text-ink-950">{assessment.title}</span><Pill tone={assessment.status === 'published' ? 'mint' : 'slate'}>{assessment.status}</Pill></div><p className="mt-2 text-[11px] text-slate-500">{TYPE_LABELS[assessment.type] || assessment.type} · {assessment.form_count} form(s)</p>{activeRole === 'academic_administrator' && assessment.creator?.name && <p className="mt-1 text-[10px] font-semibold text-slate-400">Created by: {assessment.creator.name}</p>}</button>)}
          {loadingMoreAssessments && <p className="py-2 text-center text-[10px] font-semibold text-slate-400">Loading more…</p>}
        </div>
      </Panel>
      <Panel><SectionHeader title={selected?.title || 'Blueprint'} subtitle={`Rows: ${rowItems} items · Type allocation: ${typeItems} items`} action={canUpdate ? <button title={editableStatuses.includes(selected?.status) ? 'Edit assessment settings' : 'Assessment is locked after approval or publication'} onClick={() => setEditor(selected)} disabled={!selected || !editableStatuses.includes(selected?.status)} className="grid h-9 w-9 place-items-center rounded-lg border border-slate-200 transition hover:border-mint-400 disabled:cursor-not-allowed disabled:opacity-40"><Edit3 size={15} /></button> : null} /><div className="space-y-5 p-5 sm:p-6">
        {selected?.status === 'in_review' && <p className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs font-semibold text-amber-800">{activeRole === 'academic_administrator' ? 'Under your review — adjust the blueprint or settings if needed, then Approve or Reject.' : 'This assessment is awaiting Academic approval.'}</p>}
        {selected?.status === 'rejected' && <p className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs font-semibold text-rose-800">Rejected: {selected.rejection_reason || 'No reason provided.'} Update it, then submit it again.</p>}
        <div className="grid gap-2 sm:grid-cols-2"><div className={`rounded-xl border p-3 text-xs font-bold ${rowItems === typeItems && rowItems > 0 ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-amber-200 bg-amber-50 text-amber-700'}`}>Item allocation: {rowItems} / {typeItems}</div><div className={`rounded-xl border p-3 text-xs font-bold ${Number(blueprint.total_marks) > 0 ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-amber-200 bg-amber-50 text-amber-700'}`}>Total marks: {blueprint.total_marks || 0}</div></div>
        {!blueprintValid && <div className="flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs leading-5 text-amber-800"><CircleAlert size={16} className="mt-0.5 shrink-0" />Complete the blueprint: difficulty counts must match question-type counts, and total marks must be greater than zero.</div>}
        {blueprintErrors.rows && typeof blueprintErrors.rows === 'string' && (
          <FieldError id="field-blueprint-rows-error" message={blueprintErrors.rows} />
        )}
        {blueprintErrors.type_counts && typeof blueprintErrors.type_counts === 'string' && (
          <FieldError id="field-blueprint-type_counts-error" message={blueprintErrors.type_counts} />
        )}
        
        <div className="space-y-2">
          <label className={labelClass}>Academic Scope</label>
          {diplomaScope.source === 'inferred-scope' ? (
            <div className="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5">
              <p className="flex items-center gap-2 text-xs font-bold text-ink-950">
                {effectiveDiploma?.title || effectiveDiploma?.name || 'Diploma'}
                <span className="rounded-full bg-slate-200 px-2 py-0.5 text-[10px] font-bold text-slate-600">Auto-detected</span>
              </p>
              <p className="mt-1 text-[10px] text-slate-400">Groups and topic options are scoped to the assessment's academic context.</p>
            </div>
          ) : (
            <>
              {diplomaScope.source === 'mixed' && (
                <div className="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2.5 text-[11px] leading-4 text-amber-800">
                  <p className="font-bold">Mixed academic scope</p>
                  <p className="mt-0.5">
                    This assessment's existing {diplomaScope.mixedFrom.includes('groups') && diplomaScope.mixedFrom.includes('rows')
                      ? 'assigned groups and blueprint topics already span'
                      : diplomaScope.mixedFrom.includes('groups')
                        ? 'assigned groups already span'
                        : 'blueprint topics already span'} more than one diploma. Nothing existing is removed — choose a diploma below to add new groups or topics.
                  </p>
                </div>
              )}
              <select
                disabled={blueprintLocked}
                value={explicitDiplomaId}
                onChange={handleDiplomaSelect}
                className={`${inputClass} disabled:bg-slate-100`}
              >
                <option value="">Select diploma</option>
                {selectableDiplomas.map((diploma) => (
                  <option key={diploma.id} value={diploma.id}>{diploma.title || diploma.name}</option>
                ))}
              </select>
            </>
          )}
        </div>

        <div className="space-y-2">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <label className={labelClass}>Assigned Groups</label>
            {groupsSaving && <span className="text-[10px] font-semibold text-slate-400">Saving groups…</span>}
            {!groupsSaving && groupsSaveStatus === 'saved' && <span className="text-[10px] font-semibold text-emerald-600">Groups saved</span>}
            {!groupsSaving && groupsSaveStatus === 'error' && <span className="text-[10px] font-semibold text-rose-600">{groupsSaveError}</span>}
          </div>
          <p className="text-[10px] text-slate-400">Leave empty to keep this assessment open to every eligible student. Group changes are saved immediately.</p>
          {groupState === TOPIC_SELECT_STATE.NO_DIPLOMA && <p className="text-[11px] font-semibold text-slate-400">Select diploma first</p>}
          {groupState === TOPIC_SELECT_STATE.LOADING && <p className="text-[11px] font-semibold text-slate-400">Loading groups...</p>}
          {groupState === TOPIC_SELECT_STATE.EMPTY && <p className="text-[11px] font-semibold text-slate-400">No groups available for this diploma.</p>}
          {groupState === TOPIC_SELECT_STATE.READY && (
            <>
              <select
                disabled={blueprintLocked || groupsSaving}
                value=""
                onChange={handleAddGroup}
                className={`${inputClass} disabled:bg-slate-100`}
              >
                <option value="" disabled>
                  {selectableGroupsForDropdown.length === 0 && assignedInScopeGroups.length > 0
                    ? '-- All groups assigned --'
                    : 'Select groups'}
                </option>
                {selectableGroupsForDropdown.map((group) => (
                  <option key={group.id} value={group.id}>{group.name}</option>
                ))}
              </select>
              {assignedInScopeGroups.length > 0 && (
                <div className="flex flex-wrap gap-2 pt-1">
                  {assignedInScopeGroups.map((group) => (
                    <span key={group.id} className="inline-flex items-center gap-2 rounded-full border border-mint-400 bg-teal-50 px-3.5 py-1.5 text-xs font-semibold text-ink-900 shadow-sm">
                      <Users size={14} className="shrink-0 text-mint-500" />
                      <span>{group.name}</span>
                      <button
                        type="button"
                        disabled={blueprintLocked || groupsSaving}
                        onClick={() => toggleGroup(group)}
                        className="flex h-4 w-4 items-center justify-center rounded-full bg-ink-900/10 text-[10px] font-bold text-ink-900 transition hover:bg-red-500 hover:text-white disabled:cursor-not-allowed disabled:opacity-40"
                        title="Unassign group"
                      >
                        ✕
                      </button>
                    </span>
                  ))}
                </div>
              )}
            </>
          )}
          {outOfScopeGroups.length > 0 && (
            <div className="space-y-1.5 pt-1">
              <p className="text-[10px] font-semibold text-amber-700">Other assigned groups (outside the current diploma):</p>
              <div className="flex flex-wrap gap-2">
                {outOfScopeGroups.map((group) => (
                  <span key={group.id} className="inline-flex items-center gap-2 rounded-full border border-amber-300 bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-800">
                    <Users size={13} className="shrink-0 text-amber-500" />
                    <span>{group.name}</span>
                    <button
                      type="button"
                      disabled={blueprintLocked || groupsSaving}
                      onClick={() => toggleGroup(group)}
                      className="flex h-4 w-4 items-center justify-center rounded-full bg-amber-900/10 text-[10px] font-bold text-amber-900 transition hover:bg-red-500 hover:text-white disabled:cursor-not-allowed disabled:opacity-40"
                      title="Unassign group"
                    >
                      ✕
                    </button>
                  </span>
                ))}
              </div>
            </div>
          )}
        </div>

        {/* MST-72 step 1: attach this EXISTING session_quiz assessment to an
            academic session — reuses the same WorkPlacement relationship the
            Quiz & Assignments page manages (WorkPlacementController::attach()),
            just pointed at this assessment's own id instead of minting a new
            one. Only relevant for session_quiz; other assessment types never
            attach to a session. */}
        {selected?.type === ASSESSMENT_TYPE.SESSION_QUIZ && (
          <div className="space-y-2">
            <label className={labelClass}>Attach to Session</label>
            <p className="text-[10px] text-slate-400">Link this existing quiz to one academic session (a session can have at most one quiz). Uses the same placement relationship as the Quiz &amp; Assignments page.</p>
            {attachedSessionTitle ? (
              <p className="rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2.5 text-xs font-semibold text-emerald-700">Attached to {attachedSessionTitle}.</p>
            ) : availableSessions.length === 0 ? (
              <p className="text-[11px] font-semibold text-slate-400">{effectiveDiplomaId ? 'No sessions available for this diploma.' : 'Select diploma first'}</p>
            ) : (
              <div className="flex flex-wrap items-center gap-2">
                <select
                  disabled={attachingToSession}
                  value={attachSessionNodeId}
                  onChange={(e) => { setAttachSessionNodeId(e.target.value); setAttachSessionError('') }}
                  className={`${inputClass} disabled:bg-slate-100`}
                >
                  <option value="">Select session</option>
                  {availableSessions.map((session) => (
                    <option key={session.id} value={session.id}>{session.title}</option>
                  ))}
                </select>
                <button
                  type="button"
                  disabled={attachingToSession || !attachSessionNodeId}
                  onClick={attachToSession}
                  className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:cursor-not-allowed disabled:opacity-40"
                >
                  {attachingToSession ? 'Attaching…' : 'Attach'}
                </button>
              </div>
            )}
            {attachSessionError && <p className="text-[10px] font-semibold text-rose-600">{attachSessionError}</p>}
          </div>
        )}

        <div className="grid gap-4 sm:grid-cols-2 items-start">
          {/* Left: Add modules */}
          <div className="space-y-2">
            <label className={labelClass}>Add modules</label>
            <select
              disabled={blueprintLocked || isTopicSelectDisabled(topicState)}
              value=""
              onChange={handleAddModule}
              className={`${inputClass} disabled:bg-slate-100`}
            >
              <option value="" disabled>
                {topicState === TOPIC_SELECT_STATE.NO_DIPLOMA
                  ? 'Select diploma first'
                  : topicState === TOPIC_SELECT_STATE.LOADING
                    ? 'Loading topics...'
                    : topicState === TOPIC_SELECT_STATE.EMPTY
                      ? 'No topics available for this diploma.'
                      : selectableModules.length === 0 && blueprint.rows.length > 0
                        ? '-- All modules added --'
                        : 'Add module/topic'}
              </option>
              {selectableModules.map((module) => (
                <option key={module.id} value={module.id}>
                  {module.name}
                </option>
              ))}
            </select>
            {topicState === TOPIC_SELECT_STATE.EMPTY && canReachTaxonomy && onNavigate && (
              <OpenTopicTaxonomyButton
                onNavigate={onNavigate}
                diplomaId={effectiveDiplomaId}
                className="inline-flex items-center rounded-xl border border-slate-200 px-3 py-1.5 text-[11px] font-bold text-slate-600 hover:border-slate-300"
              />
            )}
            {selectedModulePills.length > 0 && (
              <div className="flex flex-wrap gap-2 pt-1">
                {selectedModulePills.map((module) => (
                  <span
                    key={module.id}
                    className="inline-flex items-center gap-2 rounded-full border border-mint-400 bg-teal-50 px-3.5 py-1.5 text-xs font-semibold text-ink-900 shadow-sm"
                  >
                    <BookOpen size={14} className="text-mint-500 shrink-0" />
                    <span>{module.name}</span>
                    <button
                      type="button"
                      disabled={blueprintLocked}
                      onClick={() => handleRemoveModule(module.id)}
                      className="flex h-4 w-4 cursor-pointer items-center justify-center rounded-full bg-ink-900/10 text-[10px] font-bold text-ink-900 transition hover:bg-red-500 hover:text-white disabled:cursor-not-allowed disabled:opacity-40"
                      title="Deselect module"
                    >
                      ✕
                    </button>
                  </span>
                ))}
              </div>
            )}
          </div>

          {/* Right: Total marks */}
          <div className="space-y-2">
            <label htmlFor="field-total_marks" className={labelClass}>Total marks</label>
            <input
              id="field-total_marks"
              disabled={blueprintLocked}
              type="number"
              min="0.01"
              step="0.01"
              value={blueprint.total_marks}
              onChange={(event) => setBlueprint((current) => ({ ...current, total_marks: event.target.value }))}
              className={`${inputClass}${errorRingClass(Boolean(blueprintErrors.total_marks))} disabled:bg-slate-100`}
              placeholder="e.g. 10"
              aria-invalid={Boolean(blueprintErrors.total_marks) || undefined}
              aria-describedby={blueprintErrors.total_marks ? 'field-total_marks-error' : undefined}
            />
            <FieldError id="field-total_marks-error" message={blueprintErrors.total_marks} />
          </div>
        </div>

        <div id="field-rows" tabIndex={-1}>
          <div className="mb-2">
            <p className="text-xs font-bold text-slate-700">Topic and difficulty distribution</p>
          </div>
          {blueprint.rows.length === 0 ? (
            <div className="rounded-xl border border-dashed border-slate-200 bg-slate-50/50 p-6 text-center text-xs text-slate-500">
              No modules selected yet. Select a module from the "Add modules" dropdown above to configure its blueprint distribution.
            </div>
          ) : (
            <div className="space-y-3">
              {blueprint.rows.map((row, index) => {
                const mod = modules.find((m) => String(m.id || m.topic_id) === String(row.topic_id))
                const topic = mod || topics.find((item) => String(item.id) === String(row.topic_id))
                // AI-ready sessions for the selected module only — no academic-structure fallback.
                const moduleSessions = mod?.sessions || []
                const rowSessionIds = row.session_ids || []
                const selectableSessionsForRow = moduleSessions.filter(
                  (s) => !rowSessionIds.some((id) => String(id) === sessionKey(s))
                )

                const topicError = rowFieldError(blueprintErrors, index, 'topic_id')
                const sessionError = rowFieldError(blueprintErrors, index, 'session_ids')
                const easyError = rowFieldError(blueprintErrors, index, 'easy_count')
                const mediumError = rowFieldError(blueprintErrors, index, 'medium_count')
                const hardError = rowFieldError(blueprintErrors, index, 'hard_count')

                return (
                  <div
                    key={`${row.topic_id}-${index}`}
                    id={`field-rows.${index}.topic_id`}
                    tabIndex={-1}
                    className={`grid gap-3 rounded-2xl border bg-slate-50/50 p-4 lg:grid-cols-[1.8fr_repeat(3,1fr)_auto] items-start ${topicError ? 'border-rose-300' : 'border-slate-200'}`}
                  >
                    {/* Module box with module name on top and session selector */}
                    <div className="space-y-2">
                      <p className="text-xs font-bold text-ink-950 truncate" title={topic?.name || `Module #${row.topic_id}`}>
                        {topic?.name || `Module #${row.topic_id}`}
                      </p>
                      <FieldError id={`field-rows-${index}-topic_id-error`} message={topicError} />
                      <select
                        id={`field-rows.${index}.session_ids`}
                        disabled={blueprintLocked}
                        value=""
                        onChange={(event) => {
                          handleAddSessionToRow(index, event.target.value)
                          event.target.value = ''
                        }}
                        aria-invalid={Boolean(sessionError) || undefined}
                        aria-describedby={sessionError ? `field-rows-${index}-session_ids-error` : undefined}
                        className={`w-full rounded-xl border bg-white px-3 py-2 text-xs outline-none focus:border-mint-400 focus:ring-4 focus:ring-teal-500/5 disabled:bg-slate-100 ${sessionError ? 'border-rose-400' : 'border-slate-200'}`}
                      >
                        <option value="" disabled>
                          {moduleSessions.length === 0
                            ? '-- No sessions available --'
                            : selectableSessionsForRow.length === 0 && rowSessionIds.length > 0
                            ? '-- All sessions selected --'
                            : 'Select sessions'}
                        </option>
                        {selectableSessionsForRow.map((session) => (
                          <option key={sessionKey(session)} value={sessionKey(session)}>
                            {session.title || session.name}
                          </option>
                        ))}
                      </select>

                      {rowSessionIds.length > 0 && (
                        <div className="flex flex-wrap gap-1.5 pt-0.5">
                          {rowSessionIds.map((sessionId) => {
                            const sessionObj = moduleSessions.find((s) => sessionKey(s) === String(sessionId))
                            const displayName = sessionObj?.title || sessionObj?.name || `Session #${sessionId}`
                            return (
                              <span
                                key={sessionId}
                                className="inline-flex items-center gap-1.5 rounded-full border border-mint-400 bg-teal-50 px-2.5 py-1 text-xs font-semibold text-ink-900 shadow-sm"
                              >
                                <Calendar size={12} className="text-mint-500 shrink-0" />
                                <span>{displayName}</span>
                                <button
                                  type="button"
                                  disabled={blueprintLocked}
                                  onClick={() => handleRemoveSessionFromRow(index, sessionId)}
                                  className="flex h-3.5 w-3.5 cursor-pointer items-center justify-center rounded-full bg-ink-900/10 text-[9px] font-bold text-ink-900 transition hover:bg-red-500 hover:text-white disabled:cursor-not-allowed disabled:opacity-40"
                                  title="Deselect session"
                                >
                                  ✕
                                </button>
                              </span>
                            )
                          })}
                        </div>
                      )}
                      <FieldError id={`field-rows-${index}-session_ids-error`} message={sessionError} />
                    </div>

                    {/* Easy */}
                    <label className="text-[10px] font-bold uppercase tracking-wider text-slate-500">
                      Easy
                      <input
                        id={`field-rows.${index}.easy_count`}
                        disabled={blueprintLocked}
                        type="number"
                        min="0"
                        value={row.easy_count}
                        onChange={(event) => changeRow(index, 'easy_count', event.target.value)}
                        aria-invalid={Boolean(easyError) || undefined}
                        aria-describedby={easyError ? `field-rows-${index}-easy_count-error` : undefined}
                        className={`mt-1 w-full rounded-lg border bg-white px-2 py-2 text-xs disabled:bg-slate-100 ${easyError ? 'border-rose-400' : 'border-slate-200'}`}
                      />
                      <FieldError id={`field-rows-${index}-easy_count-error`} message={easyError} />
                    </label>

                    {/* Normal */}
                    <label className="text-[10px] font-bold uppercase tracking-wider text-slate-500">
                      Normal
                      <input
                        id={`field-rows.${index}.medium_count`}
                        disabled={blueprintLocked}
                        type="number"
                        min="0"
                        value={row.medium_count}
                        onChange={(event) => changeRow(index, 'medium_count', event.target.value)}
                        aria-invalid={Boolean(mediumError) || undefined}
                        aria-describedby={mediumError ? `field-rows-${index}-medium_count-error` : undefined}
                        className={`mt-1 w-full rounded-lg border bg-white px-2 py-2 text-xs disabled:bg-slate-100 ${mediumError ? 'border-rose-400' : 'border-slate-200'}`}
                      />
                      <FieldError id={`field-rows-${index}-medium_count-error`} message={mediumError} />
                    </label>

                    {/* Hard */}
                    <label className="text-[10px] font-bold uppercase tracking-wider text-slate-500">
                      Hard
                      <input
                        id={`field-rows.${index}.hard_count`}
                        disabled={blueprintLocked}
                        type="number"
                        min="0"
                        value={row.hard_count}
                        onChange={(event) => changeRow(index, 'hard_count', event.target.value)}
                        aria-invalid={Boolean(hardError) || undefined}
                        aria-describedby={hardError ? `field-rows-${index}-hard_count-error` : undefined}
                        className={`mt-1 w-full rounded-lg border bg-white px-2 py-2 text-xs disabled:bg-slate-100 ${hardError ? 'border-rose-400' : 'border-slate-200'}`}
                      />
                      <FieldError id={`field-rows-${index}-hard_count-error`} message={hardError} />
                    </label>

                    {/* Remove row */}
                    <button
                      type="button"
                      title="Remove module row"
                      disabled={blueprintLocked}
                      onClick={() => handleRemoveModule(row.topic_id)}
                      className="mt-5 grid h-8 w-8 place-items-center rounded-lg text-slate-400 transition hover:bg-rose-50 hover:text-rose-600 disabled:cursor-not-allowed disabled:opacity-30"
                    >
                      <Trash2 size={14} />
                    </button>
                  </div>
                )
              })}
            </div>
          )}
        </div>

        {/* Integration-audit Step 6: advisory-only marks-by-difficulty suggestion.
            Explicit action, never auto-run; never writes to the blueprint or any
            question. Distinct from DeterministicAssemblyService, which separately
            selects existing approved questions (by their own already-set marks)
            to hit a form's exact total — this only helps decide what a NEW
            question's mark should be while authoring. */}
        <div className="rounded-xl border border-slate-200 bg-slate-50/50 p-4">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <div>
              <p className="text-xs font-bold text-slate-700">Suggest marks by difficulty</p>
              <p className="mt-0.5 text-[11px] text-slate-500">
                Uses the AI Question Bank&apos;s allocator to suggest a per-question mark for new questions you author — it never changes this blueprint or any existing question.
              </p>
            </div>
            <button
              type="button"
              disabled={allocatingMarks || rowItems === 0 || !(Number(blueprint.total_marks) > 0)}
              onClick={suggestMarks}
              title={rowItems === 0 ? 'Add a topic/difficulty distribution first' : !(Number(blueprint.total_marks) > 0) ? 'Enter Total marks first' : undefined}
              className="inline-flex shrink-0 items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2 text-[11px] font-bold text-slate-700 transition hover:border-slate-300 disabled:cursor-not-allowed disabled:opacity-40"
            >
              {allocatingMarks ? 'Suggesting…' : 'Suggest marks'}
            </button>
          </div>
          {allocateMarksError && <p className="mt-3 rounded-lg bg-rose-50 px-3 py-2 text-[11px] font-semibold text-rose-700">{allocateMarksError}</p>}
          {markSuggestion && (
            <div className="mt-3 grid gap-2 sm:grid-cols-3">
              {Object.entries(DIFFICULTY_LABELS).map(([key, label]) => {
                const perQuestion = markSuggestion.summary?.[key]?.marks_per_question || []
                return (
                  <div key={key} className="rounded-lg border border-slate-200 bg-white p-3">
                    <p className="text-[10px] font-bold uppercase tracking-wider text-slate-400">{label}</p>
                    <p className="mt-1 text-xs font-bold text-ink-950">{markSuggestion.difficulty_counts?.[key] ?? 0} question(s)</p>
                    <p className="mt-0.5 text-[11px] text-slate-500">{perQuestion.length ? `${perQuestion.join(', ')} mark(s) each` : '—'}</p>
                  </div>
                )
              })}
              <p className="text-[11px] font-semibold text-slate-500 sm:col-span-3">
                Sum: {markSuggestion.allocations?.reduce((sum, item) => sum + (Number(item.mark) || 0), 0) ?? 0} / {markSuggestion.total_marks} total marks
              </p>
            </div>
          )}
        </div>

        <div id="field-type_counts" tabIndex={-1}><p className="mb-2 text-xs font-bold text-slate-700">Item counts per question type</p><div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">{blueprint.type_counts.map((row, index) => {
          const itemCountError = typeCountFieldError(blueprintErrors, index, 'item_count')
          return (
            <label key={row.question_type} className="rounded-xl border border-slate-200 p-3 text-[11px] font-bold text-slate-600">
              {QUESTION_LABELS[row.question_type] || row.question_type}
              <input
                id={`field-type_counts.${index}.item_count`}
                disabled={blueprintLocked} type="number" min="0" value={row.item_count} onChange={(event) => changeType(index, event.target.value)}
                aria-invalid={Boolean(itemCountError) || undefined}
                aria-describedby={itemCountError ? `field-type_counts-${index}-item_count-error` : undefined}
                className={`mt-2 w-full rounded-lg border px-2 py-2 text-sm disabled:bg-slate-100 ${itemCountError ? 'border-rose-400' : 'border-slate-200'}`}
              />
              <FieldError id={`field-type_counts-${index}-item_count-error`} message={itemCountError} />
            </label>
          )
        })}</div></div>

        {selected?.is_graded && (
          <div className="space-y-3 rounded-2xl border border-slate-200 bg-white p-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
              <div className="flex items-center gap-2">
                <Database size={15} className="text-slate-400" />
                <p className="text-xs font-bold text-slate-700">Approved pool coverage</p>
              </div>
              <div className="flex flex-wrap items-center gap-2">
                {canReachFormAssembly && onNavigate && selected && (
                  <button
                    type="button"
                    onClick={() => onNavigate('form-assembly', { assessmentId: selected.id })}
                    title="Open this assessment in Form Assembly"
                    className="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-bold text-slate-700 transition hover:border-slate-300"
                  >
                    <Boxes size={14} /> Open in Form Assembly
                  </button>
                )}
                {canUpdate && editableStatuses.includes(selected?.status) && (
                  <button
                    type="button"
                    onClick={() => { setError(''); setMessage(''); setGenerating(true) }}
                    disabled={!canGenerateWithAi || generating || aiTaskActive}
                    title={
                      aiTaskActive ? 'AI generation is already running in the background for this assessment'
                        : blueprintDirty ? 'Save the blueprint before generating with AI'
                          : !blueprintValid ? 'Complete the blueprint first'
                            : aiUnsupportedTypeLabels.length ? `Add ${aiUnsupportedTypeLabels.join(', ')} manually — AI cannot generate this type yet`
                              : 'Generate questions from the saved blueprint with AI'
                    }
                    className="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs font-bold text-slate-700 transition hover:border-slate-300 disabled:cursor-not-allowed disabled:opacity-40"
                  >
                    <Sparkles size={14} /> {outerGenerateButtonLabel(aiTask)}
                  </button>
                )}
              </div>
            </div>

            {aiTask && (
              <div className={`space-y-2 rounded-xl border p-3 ${aiTask.status === 'failed' ? 'border-rose-200 bg-rose-50/60' : 'border-slate-200 bg-slate-50'}`}>
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <p className="text-[10px] font-bold uppercase tracking-wider text-slate-500">AI Generation</p>
                  <p className={`text-[11px] font-bold ${aiTask.status === 'failed' ? 'text-rose-700' : 'text-slate-600'}`}>{taskStatusLabel(aiTask)}</p>
                </div>
                <div className="flex flex-wrap gap-x-4 gap-y-1 text-xs font-semibold text-ink-950">
                  <span>{generatedSummaryLabel(aiTask)}</span>
                  <span className="text-slate-600">{remainingSummaryLabel(aiTask)}</span>
                </div>
                {aiTaskActive && Number.isFinite(aiTask.next_batch_in_seconds) && aiTask.next_batch_in_seconds !== null && (
                  <p className="text-[11px] font-semibold text-slate-500">Next batch in {formatCountdown(aiTask.next_batch_in_seconds)}</p>
                )}
                {aiTask.last_error && (
                  <p className="flex items-start gap-1.5 text-[11px] font-semibold text-rose-700"><AlertTriangle size={12} className="mt-0.5 shrink-0" /> {aiTask.last_error}</p>
                )}
                {aiTaskActive && (
                  <p className="text-[11px] font-semibold text-slate-400">You can leave this page — generation will continue in the background.</p>
                )}
                {canCancel(aiTask) && canUpdate && (
                  <div className="pt-1">
                    <button
                      type="button"
                      onClick={() => { setCancelAiTaskError(''); setConfirmCancelAiTask(true) }}
                      className="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-[11px] font-bold text-slate-600 hover:bg-slate-50"
                    >
                      <X size={12} /> Cancel generation
                    </button>
                  </div>
                )}
              </div>
            )}

            {!blueprintValid ? (
              <p className="text-[11px] font-semibold text-slate-400">Save a complete blueprint to compare it against the approved Question Bank.</p>
            ) : blueprintDirty ? (
              <p className="rounded-xl border border-amber-200 bg-amber-50 p-3 text-[11px] font-semibold leading-4 text-amber-800">Unsaved blueprint changes — save to refresh coverage and enable AI generation.</p>
            ) : poolCoverage && (
              <div className="space-y-3">
                <div className="flex flex-wrap items-center gap-2 text-[11px]">
                  <span className="rounded-lg border border-slate-200 px-2 py-1 font-bold text-slate-600">{blueprintItemsLabel(poolCoverage.totalRequested)}</span>
                  <span className={`rounded-lg border px-2 py-1 font-bold ${poolCoverage.covered ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-amber-200 bg-amber-50 text-amber-700'}`}>
                    {coverageBreakdownLabel(poolCoverage)}
                  </span>
                </div>

                {poolCoverage.topicDifficultyGaps.length > 0 && (
                  <div className="overflow-x-auto">
                    <p className="mb-1 text-[10px] font-bold uppercase tracking-wider text-slate-400">Shortage by topic &amp; difficulty</p>
                    <table className="w-full min-w-[420px] text-left text-[11px]">
                      <thead className="text-slate-400"><tr><th className="pb-1 pr-3">Topic</th><th className="pb-1 pr-3">Difficulty</th><th className="pb-1 pr-3 text-right">Requested</th><th className="pb-1 pr-3 text-right">Approved</th><th className="pb-1 text-right">Missing</th></tr></thead>
                      <tbody>
                        {poolCoverage.topicDifficultyGaps.map((r) => {
                          const note = describeAwaitingReview({ kind: 'topic_difficulty', topicName: r.topicName, difficulty: r.difficulty, questionType: null, awaitingReview: r.awaitingReview })
                          return (
                            <Fragment key={`${r.topicId}-${r.difficulty}`}>
                              <tr className="border-t border-slate-100">
                                <td className="py-1 pr-3 font-semibold text-ink-950">{r.topicName}</td>
                                <td className="py-1 pr-3 text-slate-600">{DIFFICULTY_LABELS[r.difficulty]}</td>
                                <td className="py-1 pr-3 text-right text-slate-600">{r.requested}</td>
                                <td className="py-1 pr-3 text-right text-slate-600">{r.available}</td>
                                <td className="py-1 text-right font-bold text-rose-600">{r.missing}</td>
                              </tr>
                              {note && (
                                <tr>
                                  <td colSpan={5} className="pb-1.5 pt-0.5 text-[10px] font-medium leading-4 text-amber-700">{note}</td>
                                </tr>
                              )}
                            </Fragment>
                          )
                        })}
                      </tbody>
                    </table>
                  </div>
                )}

                {poolCoverage.typeGaps.length > 0 && (
                  <div className="overflow-x-auto">
                    <p className="mb-1 text-[10px] font-bold uppercase tracking-wider text-slate-400">Shortage by question type</p>
                    <table className="w-full min-w-[360px] text-left text-[11px]">
                      <thead className="text-slate-400"><tr><th className="pb-1 pr-3">Question type</th><th className="pb-1 pr-3 text-right">Requested</th><th className="pb-1 pr-3 text-right">Approved</th><th className="pb-1 text-right">Missing</th></tr></thead>
                      <tbody>
                        {poolCoverage.typeGaps.map((r) => {
                          const note = describeAwaitingReview({ kind: 'question_type', topicName: null, difficulty: null, questionType: r.questionType, awaitingReview: r.awaitingReview })
                          return (
                            <Fragment key={r.questionType}>
                              <tr className="border-t border-slate-100">
                                <td className="py-1 pr-3 font-semibold text-ink-950">{QUESTION_LABELS[r.questionType] || r.questionType}</td>
                                <td className="py-1 pr-3 text-right text-slate-600">{r.requested}</td>
                                <td className="py-1 pr-3 text-right text-slate-600">{r.available}</td>
                                <td className="py-1 text-right font-bold text-rose-600">{r.missing}</td>
                              </tr>
                              {note && (
                                <tr>
                                  <td colSpan={4} className="pb-1.5 pt-0.5 text-[10px] font-medium leading-4 text-amber-700">{note}</td>
                                </tr>
                              )}
                            </Fragment>
                          )
                        })}
                      </tbody>
                    </table>
                  </div>
                )}

                <p className="text-[10px] leading-4 text-slate-400">
                  Coverage checks approved questions per topic/difficulty and per question type — the same preflight the assembler runs. AI-generated questions start as drafts. After you accept them, they move to In Review. Only approved questions count toward pool coverage. Final form assembly also needs a question combination matching the exact total marks; confirm in Form Assembly.
                </p>
              </div>
            )}

            {aiUnsupportedTypeLabels.length > 0 && (
              <div className="rounded-xl border border-slate-200 bg-slate-50 p-3 text-[11px] leading-4 text-slate-600">
                {aiUnsupportedTypeLabels.map((label) => `${label} questions currently need to be added manually.`).join(' ')}
              </div>
            )}
          </div>
        )}

        <div className="flex flex-wrap justify-end gap-2">{canUpdate && <button title={!blueprintValid ? 'Complete the blueprint validation first' : 'Save blueprint'} onClick={save} disabled={busy || !editableStatuses.includes(selected?.status) || !blueprintValid} className="inline-flex items-center gap-2 rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold transition hover:border-mint-400 disabled:cursor-not-allowed disabled:opacity-40"><Save size={14} /> Save blueprint</button>}{activeRole === 'instructor' && ['draft', 'rejected'].includes(selected?.status) && <button onClick={submitReview} disabled={busy || !blueprintValid} className="inline-flex items-center gap-2 rounded-xl bg-amber-600 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-40"><Send size={14} /> Submit for review</button>}{activeRole === 'academic_administrator' && selected?.status === 'in_review' && <><button onClick={() => decideReview('reject')} disabled={busy} className="rounded-xl border border-rose-200 px-4 py-2.5 text-xs font-bold text-rose-700">Reject</button><button onClick={() => decideReview('approve')} disabled={busy} className="inline-flex items-center gap-2 rounded-xl bg-emerald-600 px-4 py-2.5 text-xs font-bold text-white"><ClipboardCheck size={14} /> Approve</button></>}{canPublish && selected?.is_graded && <button title={!['draft', 'rejected', 'approved'].includes(selected?.status) ? 'This assessment cannot be published in its current state' : !blueprintValid ? 'Complete the blueprint first' : 'Publish assessment'} onClick={publish} disabled={busy || !['draft', 'rejected', 'approved'].includes(selected?.status) || !blueprintValid} className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:cursor-not-allowed disabled:opacity-40"><Send size={14} /> Publish</button>}{canRelease && <button title={selected?.status !== 'published' ? 'Publish the assessment before releasing results' : 'Release results'} onClick={release} disabled={busy || !selected || selected?.status !== 'published'} className="inline-flex items-center gap-2 rounded-xl border border-teal-200 px-4 py-2.5 text-xs font-bold text-teal-800 disabled:cursor-not-allowed disabled:opacity-40"><ClipboardCheck size={14} /> Release results</button>}</div>
      </div></Panel>
    </div>}
    {editor !== undefined && <AssessmentEditor assessment={editor} onClose={() => setEditor(undefined)} onSaved={() => { setEditor(undefined); load() }} />}
    {generating && selected && (
      <AssessmentGenerateModal
        assessmentId={selected.id}
        unsupportedTypeLabels={aiUnsupportedTypeLabels}
        onStarted={(task) => { previousAiTaskRef.current = task; setAiTask(task) }}
        // Closing the modal must not leave this page's own "Approved pool
        // coverage" panel stale — the task-polling refresh it otherwise
        // depends on (loadAiTask -> refreshReadiness(true) on a detected
        // status change) is a best-effort, single-shot signal that can be
        // missed (see the audit). A plain forced refresh here is
        // unconditional and independent of that polling outcome.
        onClose={() => { setGenerating(false); refreshReadiness(true) }}
        onNavigate={onNavigate}
        aiTask={aiTask}
      />
    )}
    {confirmCancelAiTask && (
      <CancelAiGenerationModal
        busy={cancellingAiTask}
        error={cancelAiTaskError}
        onCancel={() => setConfirmCancelAiTask(false)}
        onConfirm={cancelAiTask}
      />
    )}
    {pendingDiplomaChange && (
      <DiplomaChangeConfirmModal
        diplomaName={selectableDiplomas.find((d) => String(d.id) === String(pendingDiplomaChange.diplomaId))?.title
          || selectableDiplomas.find((d) => String(d.id) === String(pendingDiplomaChange.diplomaId))?.name}
        incompatibleGroupCount={pendingDiplomaChange.incompatibleGroupIds.size}
        incompatibleTopicCount={pendingDiplomaChange.incompatibleTopicIds.size}
        onCancel={cancelDiplomaChange}
        onConfirm={confirmDiplomaChange}
      />
    )}
  </div>
}
