import { BookOpen, Download, FileText, GraduationCap, Layers3, Pencil, Search, Trash2 } from 'lucide-react'
import { useCallback, useEffect, useMemo, useState } from 'react'
import { attachWorkItem, decideWorkPlacementReview, deleteWorkPlacement, getAssignmentSubmissions, getPlacements, gradeAssignmentSubmission, submitWorkPlacementForReview, updatePlacementStatus, updateWorkPlacement } from '../api/assessmentCore'
import { MATERIAL_LINK_REL, formatMaterialSize, submissionReportUrl } from '../api/materialLinks'
import { portalPaths } from '../api/portal'
import { DetailSkeleton, EmptyState, ListSkeleton, Modal, PageIntro, Panel, Pill, SectionHeader } from '../components/ui'
import { CAPABILITY } from '../context/permissions'
import { useUser } from '../context/UserContext'
import { useCollection } from '../hooks/useCollection'
import { courseOptions, sessionOptionsForCourse } from '../utils/academicOptions'

const inputClass = 'w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm outline-none focus:border-mint-400'
const formatDate = (value) => {
  if (!value) return '—'
  const parsed = new Date(value)
  return Number.isNaN(parsed.getTime()) ? '—' : parsed.toLocaleString()
}

export default function WorkPlacement() {
  const { user, can, activeRole } = useUser()
  const canManage = can(CAPABILITY.PLACEMENT_MANAGE) || can(CAPABILITY.ASSIGNMENT_CREATE)
  const [nodes, setNodes] = useState([])
  const [work, setWork] = useState({ kind: 'assignment', name: '', description: '', dueAt: '', attachments: [] })
  // Same instructorScope/academicStructure pattern MaterialManagement.jsx
  // already uses — /api/instructor/scope is already the backend's authoritative,
  // pre-filtered source for an Instructor's own Diploma(s); nothing here
  // re-derives or duplicates that filtering on the frontend.
  const structureRemote = useCollection(activeRole === 'instructor' ? portalPaths.instructorScope : portalPaths.academicStructure)
  const diplomas = useMemo(
    () => structureRemote.items.map((diploma) => ({ id: diploma.id, title: diploma.title || diploma.name })),
    [structureRemote.items]
  )
  // An Instructor's scope is already exactly the (0 or 1) diploma(s) the
  // backend returned in structureRemote — never a free choice. When present,
  // it is shown as fixed context, never as a selectable dropdown.
  const instructorDiploma = activeRole === 'instructor' ? (structureRemote.items[0] || null) : null
  const instructorHasNoScope = activeRole === 'instructor' && !structureRemote.loading && !instructorDiploma
  const [selectedDiplomaId, setSelectedDiplomaId] = useState('')
  const [selectedCourseId, setSelectedCourseId] = useState('')
  const [placementScope, setPlacementScope] = useState('diploma')
  const [selectedSessionId, setSelectedSessionId] = useState('')
  const effectiveDiplomaId = activeRole === 'instructor' ? (instructorDiploma?.id || '') : selectedDiplomaId
  // Diploma is always picked first (fixed context for an Instructor, an
  // explicit required choice for an Academic Administrator). Course options
  // are then constrained to THAT diploma only — never every course across
  // every diploma the caller can see — and Session options are constrained
  // to the selected Course by sessionOptionsForCourse() already.
  const coursesForSelectedDiploma = useMemo(
    () => courseOptions(structureRemote.items.filter((diploma) => String(diploma.id) === String(effectiveDiplomaId))),
    [structureRemote.items, effectiveDiplomaId]
  )
  const sessionsForSelectedCourse = useMemo(
    () => sessionOptionsForCourse(structureRemote.items, selectedCourseId),
    [structureRemote.items, selectedCourseId]
  )
  const placementNodeId = placementScope === 'session'
    ? selectedSessionId
    : placementScope === 'course'
      ? selectedCourseId
      : effectiveDiplomaId
  const placementComplete = !effectiveDiplomaId
    ? false
    : placementScope === 'session'
      ? Boolean(selectedCourseId) && Boolean(selectedSessionId)
      : placementScope === 'course'
        ? Boolean(selectedCourseId)
        : true
  const changeDiploma = (diplomaId) => {
    setSelectedDiplomaId(diplomaId)
    setSelectedCourseId('')
    setSelectedSessionId('')
  }
  const changeScope = (scope) => {
    setPlacementScope(scope)
    setSelectedCourseId('')
    setSelectedSessionId('')
  }
  const changeCourse = (courseId) => {
    setSelectedCourseId(courseId)
    setSelectedSessionId('')
  }
  const [error, setError] = useState(''); const [message, setMessage] = useState('')
  const [loading, setLoading] = useState(true)
  const load = useCallback(async () => { setLoading(true); try { const data = await getPlacements(); setNodes(data.items || []) } catch (failure) { setError(failure.message) } finally { setLoading(false) } }, [])
  useEffect(() => { load() }, [load])
  const act = async (operation, success) => { setError(''); setMessage(''); try { await operation(); setMessage(success); await load() } catch (failure) { setError(failure.message) } }
  const attach = (event) => {
    event.preventDefault()
    if (!placementComplete) return
    const extra = work.kind === 'assignment' ? { description: work.description, dueAt: work.dueAt, attachments: work.attachments } : undefined
    act(() => attachWorkItem(placementNodeId, work.kind, work.name, undefined, extra), `${work.kind} attached.`)
    setWork((current) => ({ ...current, name: '', description: '', dueAt: '', attachments: [] }))
  }
  // Rename/Delete: same underlying actions as before (updateWorkPlacement only
  // ever changes the title; deleteWorkPlacement is unchanged), just collected
  // through the project's Modal instead of window.prompt/window.confirm.
  const [renameModal, setRenameModal] = useState(null)
  const [renameValue, setRenameValue] = useState('')
  const rename = (item, label) => { setRenameModal({ item, label }); setRenameValue(item.name) }
  const submitRename = (event) => {
    event.preventDefault()
    if (!renameModal) return
    const name = renameValue.trim()
    if (name && name !== renameModal.item.name) act(() => updateWorkPlacement(renameModal.item.id, name), `${renameModal.label} updated.`)
    setRenameModal(null)
  }
  const [deleteModal, setDeleteModal] = useState(null)
  const remove = (item, label) => { setDeleteModal({ item, label }) }
  const confirmDelete = () => {
    if (!deleteModal) return
    act(() => deleteWorkPlacement(deleteModal.item.id), `${deleteModal.label} deleted.`)
    setDeleteModal(null)
  }
  // Every lifecycle/rename/delete/status action keys off the WorkPlacement's
  // own id (item.id) — never the underlying Assignment/Assessment id. Only
  // View Submissions (below) needs the real Assignment id.
  const submitReview = (item, label) => act(() => submitWorkPlacementForReview(item.id), `${label} submitted for Academic review.`)
  const decideReview = (item, label, decision) => { const reason = decision === 'reject' ? window.prompt(`Reason for rejecting this ${label.toLowerCase()}:`) : ''; if (decision === 'reject' && !reason?.trim()) return; act(() => decideWorkPlacementReview(item.id, decision, reason), `${label} ${decision === 'approve' ? 'approved' : 'rejected'}.`) }
  const changeStatus = (item, label, status) => act(() => updatePlacementStatus(item.id, status), `${label} status updated.`)

  // Assignment submissions / grading — both endpoints already exist and are
  // tested on the backend. openSubmissions() uses assignment_id (the real
  // Assignment id, now returned additively by placementData()), never the
  // WorkPlacement id used everywhere else on this row.
  const [submissionsModal, setSubmissionsModal] = useState(null)
  const [submissions, setSubmissions] = useState([])
  const [loadingSubmissions, setLoadingSubmissions] = useState(false)
  const [submissionsError, setSubmissionsError] = useState('')
  const openSubmissions = async (assignment) => {
    setSubmissionsModal({ assignment })
    setSubmissions([])
    setSubmissionsError('')
    setLoadingSubmissions(true)
    try {
      setSubmissions(await getAssignmentSubmissions(assignment.assignment_id))
    } catch (failure) {
      setSubmissionsError(failure.message)
    } finally {
      setLoadingSubmissions(false)
    }
  }
  const reloadSubmissions = async () => {
    if (!submissionsModal) return
    try {
      setSubmissions(await getAssignmentSubmissions(submissionsModal.assignment.assignment_id))
    } catch (failure) {
      setSubmissionsError(failure.message)
    }
  }
  const [gradeModal, setGradeModal] = useState(null)
  const [gradeForm, setGradeForm] = useState({ grade: '', feedback: '' })
  const [gradingBusy, setGradingBusy] = useState(false)
  const [gradeError, setGradeError] = useState('')
  const openGrade = (submission) => {
    setGradeModal({ submission })
    setGradeForm({ grade: submission.grade ?? '', feedback: submission.feedback ?? '' })
    setGradeError('')
  }
  const submitGrade = async (event) => {
    event.preventDefault()
    if (!gradeModal) return
    setGradingBusy(true)
    setGradeError('')
    try {
      // gradeModal.submission.id is the real Submission id, returned as-is
      // by getAssignmentSubmissions() — untouched by the assignment_id fix.
      await gradeAssignmentSubmission(gradeModal.submission.id, { grade: Number(gradeForm.grade), feedback: gradeForm.feedback || undefined })
      setGradeModal(null)
      setMessage('Submission graded.')
      await reloadSubmissions()
    } catch (failure) {
      setGradeError(failure.message)
    } finally {
      setGradingBusy(false)
    }
  }

  // Client-side only — groups the already-loaded flat `nodes` list into a
  // Diploma -> Course -> Session tree using parent_id, which every node
  // already carries. No new API, no new response shape.
  const diplomaTree = useMemo(() => {
    const byParent = (parentId, level) => nodes.filter((item) => item.level === level && item.parent_id === parentId)
    return nodes
      .filter((item) => item.level === 'diploma')
      .map((diploma) => ({
        ...diploma,
        courses: byParent(diploma.id, 'course').map((course) => ({
          ...course,
          sessions: byParent(course.id, 'session'),
        })),
      }))
  }, [nodes])
  const [nodeSearch, setNodeSearch] = useState('')
  const query = nodeSearch.trim().toLowerCase()
  const matchesQuery = (item) => !query || item.title?.toLowerCase().includes(query) || item.path?.toLowerCase().includes(query)
  const sessionVisible = (session) => matchesQuery(session)
  const courseVisible = (course) => matchesQuery(course) || course.sessions.some(sessionVisible)
  const diplomaVisible = (diploma) => matchesQuery(diploma) || diploma.courses.some(courseVisible)
  const ownWork = (item) => Boolean(item.quiz) || (item.assignments || []).length > 0
  const sessionHasWork = (session) => ownWork(session)
  const courseHasWork = (course) => ownWork(course) || course.sessions.some(sessionHasWork)
  const diplomaHasWork = (diploma) => ownWork(diploma) || diploma.courses.some(courseHasWork)
  const visibleDiplomas = diplomaTree.filter(diplomaVisible)

  // Renders one node's own Quiz (governance-only) and Assignments, clearly
  // sub-labelled so the two never read as the same kind of thing.
  const renderPlacements = (node) => {
    const hasQuiz = Boolean(node.quiz)
    const assignments = node.assignments || []
    if (!hasQuiz && !assignments.length) return null
    return (
      <div className="mt-3 space-y-3">
        {hasQuiz && (
          <div>
            <p className="mb-1.5 text-[10px] font-bold uppercase tracking-wide text-slate-400">Quiz</p>
            <WorkRow label="Quiz" item={node.quiz} canManage={canManage} activeRole={activeRole} currentUserId={user?.id} onSubmit={() => submitReview(node.quiz, 'Quiz')} onApprove={() => decideReview(node.quiz, 'Quiz', 'approve')} onReject={() => decideReview(node.quiz, 'Quiz', 'reject')} onStatus={(status) => changeStatus(node.quiz, 'Quiz', status)} onEdit={() => rename(node.quiz, 'Quiz')} onDelete={() => remove(node.quiz, 'Quiz')} />
          </div>
        )}
        {assignments.length > 0 && (
          <div>
            <p className="mb-1.5 text-[10px] font-bold uppercase tracking-wide text-slate-400">Assignments</p>
            <div className="space-y-2">
              {assignments.map((assignment) => (
                <WorkRow key={assignment.id} label="Assignment" item={assignment} canManage={canManage} activeRole={activeRole} currentUserId={user?.id} onSubmit={() => submitReview(assignment, 'Assignment')} onApprove={() => decideReview(assignment, 'Assignment', 'approve')} onReject={() => decideReview(assignment, 'Assignment', 'reject')} onStatus={(status) => changeStatus(assignment, 'Assignment', status)} onEdit={() => rename(assignment, 'Assignment')} onDelete={() => remove(assignment, 'Assignment')} onViewSubmissions={() => openSubmissions(assignment)} />
              ))}
            </div>
          </div>
        )}
      </div>
    )
  }

  return <div className="animate-in">
    <PageIntro title="Assignments Management" description="Create and place assignments, move them through review, approval, publishing and closing, then review student submissions. Quizzes are created in Assessment Builder; they only show up here for review and publishing." />
    {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}{message && <p className="mb-4 rounded-xl bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-700">{message}</p>}

    {canManage && (
      <Panel className="mb-6">
        <SectionHeader title="Create Assignment" subtitle="Define the assignment, then choose where it belongs." />
        {instructorHasNoScope ? (
          <div className="mx-5 mb-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-xs font-semibold text-amber-800 sm:mx-6">
            No academic scope is assigned to your account. Please contact an Academic Administrator.
          </div>
        ) : (
          <form onSubmit={attach} className="space-y-5 p-5 sm:p-6">
            <div>
              <p className="mb-3 text-[11px] font-bold uppercase tracking-wide text-slate-400">What</p>
              <div className="grid gap-3 sm:grid-cols-2">
                <input required placeholder="Assignment name" value={work.name} onChange={(e) => setWork({ ...work, name: e.target.value })} className={inputClass} />
                {work.kind === 'assignment' && <input type="date" value={work.dueAt} onChange={(e) => setWork({ ...work, dueAt: e.target.value })} className={inputClass} aria-label="Due date (optional)" />}
                {work.kind === 'assignment' && <textarea placeholder="Scenario / instructions for the student (optional)" value={work.description} onChange={(e) => setWork({ ...work, description: e.target.value })} rows={3} className={`${inputClass} sm:col-span-2`} />}
                {work.kind === 'assignment' && <div className="sm:col-span-2">
                  <input type="file" multiple onChange={(e) => setWork({ ...work, attachments: Array.from(e.target.files || []) })} className={`${inputClass} text-xs`} aria-label="Supporting files (optional)" />
                  {work.attachments.length > 0 && <p className="mt-1 text-[10px] text-slate-400">{work.attachments.length} file{work.attachments.length > 1 ? 's' : ''} selected.</p>}
                </div>}
              </div>
            </div>
            <div className="border-t border-slate-100 pt-5">
              <p className="mb-3 text-[11px] font-bold uppercase tracking-wide text-slate-400">Where</p>
              <div className="grid gap-3 sm:grid-cols-2">
                {activeRole === 'instructor' ? (
                  <div className="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5">
                    <p className="text-[10px] font-bold uppercase text-slate-400">Diploma</p>
                    <p className="mt-0.5 text-sm font-bold text-ink-950">{instructorDiploma?.title}</p>
                  </div>
                ) : (
                  <select required value={selectedDiplomaId} onChange={(e) => changeDiploma(e.target.value)} className={inputClass} aria-label="Select diploma">
                    <option value="">Select Diploma</option>
                    {diplomas.map((item) => <option key={item.id} value={item.id}>{item.title}</option>)}
                  </select>
                )}
                <select disabled={!effectiveDiplomaId} value={placementScope} onChange={(e) => changeScope(e.target.value)} className={inputClass} aria-label="Placement level">
                  <option value="diploma">Entire Diploma</option>
                  <option value="course">Specific Course</option>
                  <option value="session">Specific Session</option>
                </select>
                {(placementScope === 'course' || placementScope === 'session') && effectiveDiplomaId && (
                  <select required value={selectedCourseId} onChange={(e) => changeCourse(e.target.value)} className={inputClass} aria-label="Select course">
                    <option value="">Select Course</option>
                    {coursesForSelectedDiploma.map((item) => <option key={item.id} value={item.id}>{item.title}</option>)}
                  </select>
                )}
                {placementScope === 'session' && selectedCourseId && (
                  <select required value={selectedSessionId} onChange={(e) => setSelectedSessionId(e.target.value)} className={inputClass} aria-label="Select session">
                    <option value="">Select Session</option>
                    {sessionsForSelectedCourse.map((item) => <option key={item.id} value={item.id}>{item.title}</option>)}
                  </select>
                )}
              </div>
            </div>
            <button disabled={!placementComplete} className="rounded-xl bg-mint-500 px-4 py-2.5 text-xs font-bold text-white disabled:cursor-not-allowed disabled:opacity-50">Attach</button>
          </form>
        )}
      </Panel>
    )}
    {!canManage && <p className="mb-4 rounded-xl bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-700">You can inspect placements but cannot create or attach work.</p>}

    <SectionHeader title="Existing Assignments" subtitle="Diploma, Course and Session placements already in the system." action={!loading && nodes.length > 0 && (
      <div className="relative w-full sm:w-72">
        <Search size={14} className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
        <input type="text" placeholder="Search by title or path…" value={nodeSearch} onChange={(e) => setNodeSearch(e.target.value)} className="h-10 w-full rounded-xl border border-slate-200 bg-white pl-9 pr-3 text-xs outline-none focus:border-mint-400" aria-label="Search assignments and academic levels" />
      </div>
    )} />
    <div className="mt-4">
      {loading ? <DetailSkeleton /> : !nodes.length ? <Panel><EmptyState icon={Layers3} title="No academic work yet" description="Diplomas, courses, sessions, quizzes and assignments will appear here when they are created." /></Panel> : !visibleDiplomas.length ? <Panel><EmptyState icon={Search} title="No matches" description="Try a different search term." /></Panel> : (
        <div className="space-y-4">
          {visibleDiplomas.map((diploma) => (
            <Panel key={diploma.id} className={`p-5 ${diplomaHasWork(diploma) ? '' : 'opacity-60'}`}>
              <div className="flex items-center gap-2">
                <div className="grid h-9 w-9 shrink-0 place-items-center rounded-xl bg-teal-50 text-teal-700"><GraduationCap size={16} /></div>
                <h3 className="font-bold text-ink-950">{diploma.title}</h3>
                <Pill>{diploma.level}</Pill>
              </div>
              {renderPlacements(diploma)}
              {diploma.courses.filter(courseVisible).map((course) => (
                <div key={course.id} className={`mt-4 border-l-2 border-slate-100 pl-4 ${courseHasWork(course) ? '' : 'opacity-60'}`}>
                  <div className="flex items-center gap-2">
                    <BookOpen size={15} className="shrink-0 text-slate-400" />
                    <h4 className="text-sm font-bold text-ink-950">{course.title}</h4>
                    <Pill>{course.level}</Pill>
                  </div>
                  {renderPlacements(course)}
                  {course.sessions.filter(sessionVisible).map((session) => (
                    <div key={session.id} className={`mt-3 border-l-2 border-slate-100 pl-4 ${sessionHasWork(session) ? '' : 'opacity-60'}`}>
                      <div className="flex items-center gap-2">
                        <Layers3 size={14} className="shrink-0 text-slate-400" />
                        <h5 className="text-xs font-bold text-ink-950">{session.title}</h5>
                        <Pill>{session.level}</Pill>
                      </div>
                      {renderPlacements(session)}
                    </div>
                  ))}
                </div>
              ))}
            </Panel>
          ))}
        </div>
      )}
    </div>

    {renameModal && (
      <Modal title={`Rename ${renameModal.label}`} onClose={() => setRenameModal(null)}>
        <form onSubmit={submitRename} className="space-y-4">
          <input required autoFocus value={renameValue} onChange={(e) => setRenameValue(e.target.value)} className={inputClass} />
          <div className="flex justify-end gap-2 border-t border-slate-100 pt-4">
            <button type="button" onClick={() => setRenameModal(null)} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-600 hover:bg-slate-50">Cancel</button>
            <button type="submit" className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white hover:bg-black">Save</button>
          </div>
        </form>
      </Modal>
    )}

    {deleteModal && (
      <Modal title={`Delete ${deleteModal.label}`} onClose={() => setDeleteModal(null)}>
        <p className="text-sm text-slate-600">Delete {deleteModal.label.toLowerCase()} "{deleteModal.item.name}"? Published work must be closed first.</p>
        <div className="mt-4 flex justify-end gap-2 border-t border-slate-100 pt-4">
          <button type="button" onClick={() => setDeleteModal(null)} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-600 hover:bg-slate-50">Cancel</button>
          <button type="button" onClick={confirmDelete} className="rounded-xl bg-rose-600 px-4 py-2.5 text-xs font-bold text-white hover:bg-rose-700">Delete</button>
        </div>
      </Modal>
    )}

    {submissionsModal && (
      <Modal title={`Submissions · ${submissionsModal.assignment.name}`} size="xl" onClose={() => setSubmissionsModal(null)}>
        {loadingSubmissions && <ListSkeleton rows={3} />}
        {!loadingSubmissions && submissionsError && <div className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-xs font-medium text-rose-700">{submissionsError}</div>}
        {!loadingSubmissions && !submissionsError && submissions.length === 0 && (
          <EmptyState icon={FileText} title="No submissions yet" description="Nothing has been submitted for this assignment yet." />
        )}
        {!loadingSubmissions && !submissionsError && submissions.length > 0 && (
          <div className="space-y-3">
            {submissions.map((submission) => (
              <div key={submission.id} className="rounded-xl border border-slate-200 p-3">
                <div className="flex items-start justify-between gap-3">
                  <div className="min-w-0">
                    {/* The backend response only carries student_id (no student name/email field on SubmissionResource) — shown as-is rather than inventing a display name. */}
                    <p className="truncate text-xs font-bold text-ink-950">Student {submission.student_id}</p>
                    <p className="mt-1 text-[10px] text-slate-400">Submitted {formatDate(submission.submitted_at)}</p>
                  </div>
                  <Pill tone={submission.status === 'graded' ? 'mint' : submission.status === 'submitted' ? 'amber' : 'slate'}>{submission.status}</Pill>
                </div>
                <div className="mt-3 space-y-3">
                  {submission.report ? (
                    <div className="flex items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                      <FileText size={14} className="shrink-0 text-slate-400" />
                      <div className="min-w-0 flex-1">
                        <p className="truncate text-xs font-bold text-ink-950">{submission.report.name || 'Written report'}</p>
                        {submission.report.size_bytes ? <p className="text-[10px] text-slate-400">{formatMaterialSize(submission.report.size_bytes)}</p> : null}
                      </div>
                      <a href={submissionReportUrl(submission.id)} rel={MATERIAL_LINK_REL} className="inline-flex shrink-0 items-center gap-1 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-[10px] font-bold text-slate-600 hover:bg-slate-100">
                        <Download size={12} /> Open
                      </a>
                    </div>
                  ) : submission.content ? (
                    <p className="whitespace-pre-wrap text-xs text-slate-600">{submission.content}</p>
                  ) : null}
                  {submission.attachment_url && (
                    <div>
                      <p className="mb-1 text-[10px] font-bold uppercase text-slate-400">Live dashboard URL</p>
                      <a href={submission.attachment_url} target="_blank" rel="noreferrer" className="break-all text-xs font-semibold text-mint-600 underline">{submission.attachment_url}</a>
                    </div>
                  )}
                  {submission.sql_content && (
                    <div>
                      <p className="mb-1 text-[10px] font-bold uppercase text-slate-400">SQL queries</p>
                      <pre className="max-h-48 overflow-auto rounded-lg bg-ink-950 p-3 text-[11px] leading-5 text-emerald-300"><code>{submission.sql_content}</code></pre>
                    </div>
                  )}
                </div>
                {submission.status === 'graded' && (
                  <div className="mt-2 rounded-lg bg-slate-50 p-2">
                    <p className="text-xs font-bold text-ink-950">Grade: {submission.grade}</p>
                    {submission.feedback && <p className="mt-1 text-xs text-slate-600">{submission.feedback}</p>}
                  </div>
                )}
                <div className="mt-3 flex justify-end">
                  <button type="button" onClick={() => openGrade(submission)} className="rounded-lg bg-ink-900 px-3 py-1.5 text-[10px] font-bold text-white hover:bg-black">{submission.status === 'graded' ? 'Update grade' : 'Grade'}</button>
                </div>
              </div>
            ))}
          </div>
        )}
      </Modal>
    )}

    {gradeModal && (
      <Modal title="Grade Submission" onClose={() => setGradeModal(null)}>
        <form onSubmit={submitGrade} className="space-y-4">
          {gradeError && <div className="rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs font-medium text-rose-700">{gradeError}</div>}
          <div>
            <label className="text-xs font-bold text-slate-700">Grade (0–100)</label>
            <input required min="0" max="100" step="0.01" type="number" value={gradeForm.grade} onChange={(e) => setGradeForm((curr) => ({ ...curr, grade: e.target.value }))} className={inputClass} />
          </div>
          <div>
            <label className="text-xs font-bold text-slate-700">Feedback</label>
            <textarea rows={4} placeholder="Optional feedback for the student…" value={gradeForm.feedback} onChange={(e) => setGradeForm((curr) => ({ ...curr, feedback: e.target.value }))} className={inputClass} />
          </div>
          <div className="flex justify-end gap-2 border-t border-slate-100 pt-4">
            <button type="button" onClick={() => setGradeModal(null)} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-600 hover:bg-slate-50">Cancel</button>
            <button type="submit" disabled={gradingBusy} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white hover:bg-black disabled:opacity-50">{gradingBusy ? 'Saving…' : 'Submit Grade'}</button>
          </div>
        </form>
      </Modal>
    )}
  </div>
}

function WorkRow({ label, item, onStatus, onEdit, onDelete, onSubmit, onApprove, onReject, onViewSubmissions, canManage, activeRole, currentUserId }) {
  if (!item) return <p className="rounded-xl bg-slate-50 p-3 text-xs text-slate-400">No {label.toLowerCase()} attached.</p>
  const academic = activeRole === 'academic_administrator'
  const isQuiz = label === 'Quiz'
  // "Submit for Review" is only ever valid for the item's own creator — the
  // backend already enforces this (authorizePlacementOwner); the button is
  // now hidden for everyone else instead of surfacing a 403 after the click.
  const isOwner = currentUserId != null && String(item.created_by) === String(currentUserId)
  const canSubmit = !academic && isOwner && ['draft', 'rejected'].includes(item.status)
  return <div className={`rounded-xl border border-slate-200 border-l-4 p-3 ${isQuiz ? 'border-l-slate-300' : 'border-l-mint-400'}`}>
    <div className="flex items-start justify-between gap-3">
      <div className="min-w-0">
        <p className="text-[10px] font-bold uppercase text-slate-400">{label}</p>
        {isQuiz && <p className="text-[10px] text-slate-400">Managed in Assessment Builder</p>}
        <p className="mt-1 truncate text-xs font-bold text-ink-950">{item.name}</p>
        {academic && item.creator_name && <p className="mt-1 text-[10px] font-semibold text-slate-400">Created by: {item.creator_name}</p>}
        {item.status === 'rejected' && <p className="mt-1 text-[10px] font-semibold text-rose-600">Rejected: {item.rejection_reason || 'No reason provided.'}</p>}
      </div>
      <Pill>{item.status}</Pill>
    </div>
    {canManage && <div className="mt-3 flex flex-wrap justify-end gap-1.5">
      {onViewSubmissions && <button type="button" onClick={onViewSubmissions} className="rounded-lg border border-slate-200 px-2.5 py-1.5 text-[10px] font-bold text-slate-600 hover:bg-slate-50">View Submissions</button>}
      {canSubmit && <button type="button" onClick={onSubmit} className="rounded-lg bg-amber-600 px-2.5 py-1.5 text-[10px] font-bold text-white">Submit for Review</button>}
      {academic && item.status === 'in_review' && <><button type="button" onClick={onReject} className="rounded-lg border border-rose-200 px-2.5 py-1.5 text-[10px] font-bold text-rose-700">Reject</button><button type="button" onClick={onApprove} className="rounded-lg bg-emerald-600 px-2.5 py-1.5 text-[10px] font-bold text-white">Approve</button></>}
      {academic && item.status === 'approved' && <><button type="button" onClick={() => onStatus('published')} className="rounded-lg bg-mint-500 px-2.5 py-1.5 text-[10px] font-bold text-white">Publish</button><button type="button" onClick={() => onStatus('closed')} className="rounded-lg border border-slate-200 px-2.5 py-1.5 text-[10px] font-bold text-slate-600 hover:bg-slate-50">Close</button></>}
      {academic && item.status === 'published' && <button type="button" onClick={() => onStatus('closed')} className="rounded-lg border border-slate-200 px-2.5 py-1.5 text-[10px] font-bold text-slate-600 hover:bg-slate-50">Close</button>}
      {['draft', 'rejected'].includes(item.status) && <button type="button" onClick={onEdit} className="grid h-8 w-8 place-items-center rounded-lg border border-slate-200 text-slate-500"><Pencil size={13} /></button>}
      {item.status !== 'published' && <button type="button" onClick={onDelete} className="grid h-8 w-8 place-items-center rounded-lg border border-slate-200 text-slate-500 hover:border-rose-300 hover:text-rose-600"><Trash2 size={13} /></button>}
    </div>}
  </div>
}
