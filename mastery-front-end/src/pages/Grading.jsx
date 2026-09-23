import {
  AlertCircle,
  ArrowLeft,
  BookOpen,
  Check,
  CheckCircle2,
  ChevronDown,
  ChevronRight,
  ChevronUp,
  Clock,
  Code2,
  FileEdit,
  Loader2,
  RefreshCw,
  Search,
  Sparkles,
  User,
  Users,
  XCircle,
} from 'lucide-react'
import { useEffect, useMemo, useState } from 'react'
import {
  acceptGradeProposal,
  adjustGradeProposal,
  getGroupStudents,
  getInstructorGroups,
  getStudentAttempts,
  gradeAttempt,
  rejectGradeProposal,
  releaseAssessmentResults,
  requestAiGradeProposal,
} from '../api/instructor'
import { EmptyState, ListSkeleton, Modal, PageIntro, Panel, Pill } from '../components/ui'
import { CAPABILITY } from '../context/permissions'
import { useUser } from '../context/UserContext'
import { inputClass } from './InstructorShared'

const formatDate = (val) => {
  if (!val) return '—'
  const d = new Date(val)
  return Number.isNaN(d.getTime()) ? '—' : d.toLocaleString()
}

export function Grading() {
  const { can } = useUser()
  const canGrade = can(CAPABILITY.GRADING_GRADE)
  const canPropose = can(CAPABILITY.GRADING_PROPOSE)

  // Level 1: Group Selection
  const [groups, setGroups] = useState([])
  const [selectedGroupId, setSelectedGroupId] = useState('')
  const [loadingGroups, setLoadingGroups] = useState(true)
  const [groupsError, setGroupsError] = useState('')

  // Level 2: Students in Selected Group
  const [students, setStudents] = useState([])
  const [loadingStudents, setLoadingStudents] = useState(false)
  const [studentsError, setStudentsError] = useState('')
  const [studentSearchQuery, setStudentSearchQuery] = useState('')
  const [selectedStudent, setSelectedStudent] = useState(null)

  // Level 3: Student's Taken Exams (Attempts)
  const [attempts, setAttempts] = useState([])
  const [loadingAttempts, setLoadingAttempts] = useState(false)
  const [attemptsError, setAttemptsError] = useState('')
  const [selectedAttempt, setSelectedAttempt] = useState(null)

  // Level 4: Exam Question Details & Grading
  const [answerFilterTab, setAnswerFilterTab] = useState('all') // 'all' | 'proposals' | 'manual' | 'code'
  const [answerSearchQuery, setAnswerSearchQuery] = useState('')
  const [expandedCards, setExpandedCards] = useState({})
  const [busyId, setBusyId] = useState('')
  const [aiGeneratingId, setAiGeneratingId] = useState('')

  // Notifications
  const [error, setError] = useState('')
  const [successMessage, setSuccessMessage] = useState('')

  // Release Results — id of the assessment currently being released, '' when idle.
  // Same single-in-flight-id pattern busyId/aiGeneratingId already use below.
  const [releasingId, setReleasingId] = useState('')

  // Modals state
  const [manualGradeModal, setManualGradeModal] = useState(null)
  const [manualForm, setManualForm] = useState({ score: '', feedback: '' })

  const [proposalActionModal, setProposalActionModal] = useState(null)
  const [proposalForm, setProposalForm] = useState({ reason: '', final_marks: '', manual_marks: '' })

  // 1. Fetch Instructor Groups on Mount
  useEffect(() => {
    let cancelled = false
    setLoadingGroups(true)
    setGroupsError('')
    getInstructorGroups()
      .then((items) => {
        if (cancelled) return
        const list = Array.isArray(items) ? items : []
        setGroups(list)
        if (list.length > 0) {
          setSelectedGroupId((current) => current || list[0].id)
        }
      })
      .catch((err) => {
        if (!cancelled) setGroupsError(err.message || 'Failed to load assigned groups.')
      })
      .finally(() => {
        if (!cancelled) setLoadingGroups(false)
      })
    return () => {
      cancelled = true
    }
  }, [])

  // 2. Fetch Students when Selected Group Changes
  useEffect(() => {
    if (!selectedGroupId) {
      setStudents([])
      setSelectedStudent(null)
      setSelectedAttempt(null)
      return
    }
    let cancelled = false
    setLoadingStudents(true)
    setStudentsError('')
    setSelectedStudent(null)
    setSelectedAttempt(null)
    getGroupStudents(selectedGroupId)
      .then((data) => {
        if (cancelled) return
        const list = Array.isArray(data?.items) ? data.items : []
        setStudents(list)
      })
      .catch((err) => {
        if (!cancelled) setStudentsError(err.message || 'Failed to load group students.')
      })
      .finally(() => {
        if (!cancelled) setLoadingStudents(false)
      })
    return () => {
      cancelled = true
    }
  }, [selectedGroupId])

  // 3. Fetch Student's Attempts when Selected Student Changes
  useEffect(() => {
    if (!selectedStudent) {
      setAttempts([])
      setSelectedAttempt(null)
      return
    }
    let cancelled = false
    setLoadingAttempts(true)
    setAttemptsError('')
    setSelectedAttempt(null)
    getStudentAttempts(selectedStudent.id)
      .then((items) => {
        if (cancelled) return
        setAttempts(Array.isArray(items) ? items : [])
      })
      .catch((err) => {
        if (!cancelled) setAttemptsError(err.message || 'Failed to load student attempts.')
      })
      .finally(() => {
        if (!cancelled) setLoadingAttempts(false)
      })
    return () => {
      cancelled = true
    }
  }, [selectedStudent])

  // Reload Student Attempts after a grading action
  const reloadCurrentStudentAttempts = async () => {
    if (!selectedStudent) return
    try {
      const freshAttempts = await getStudentAttempts(selectedStudent.id)
      const list = Array.isArray(freshAttempts) ? freshAttempts : []
      setAttempts(list)
      if (selectedAttempt) {
        const freshAttempt = list.find((a) => a.id === selectedAttempt.id)
        if (freshAttempt) {
          setSelectedAttempt(freshAttempt)
        }
      }
    } catch (err) {
      setError(err.message || 'Failed to refresh student attempts.')
    }
  }

  // Release Results — grouped from the SAME `attempts` already fetched for
  // the selected student (no new/duplicate API call). Attempts are grouped
  // by assessment so a student with more than one attempt of the same exam
  // (re-attempts) is judged as a whole — "released"/"ready" only when every
  // one of THIS student's attempts for that assessment agrees, never from a
  // single card in isolation. The backend remains authoritative for
  // cross-student completeness/scope; this is the best-effort signal the
  // page can derive from data it already has, per the product decision.
  const attemptsByAssessmentId = useMemo(() => {
    const map = {}
    for (const item of attempts) {
      const assessmentId = item.assessment?.id || item.assessment_id
      if (!assessmentId) continue
      if (!map[assessmentId]) map[assessmentId] = []
      map[assessmentId].push(item)
    }
    return map
  }, [attempts])

  const releaseInfoForAssessment = (assessmentId) => {
    const group = attemptsByAssessmentId[assessmentId] || []
    const gradedCount = group.filter((item) => item.graded_at != null).length
    return {
      total: group.length,
      gradedCount,
      isFullyGraded: group.length > 0 && gradedCount === group.length,
      isReleased: group.length > 0 && group.every((item) => item.released_at != null),
    }
  }

  const handleReleaseResults = async (assessmentId, e) => {
    if (e) e.stopPropagation()
    if (releasingId) return
    setReleasingId(assessmentId)
    setError('')
    setSuccessMessage('')
    try {
      await releaseAssessmentResults(assessmentId)
      setSuccessMessage('Results released successfully!')
      // Update already-loaded attempts locally — no full reload needed.
      setAttempts((current) => current.map((item) => {
        const itemAssessmentId = item.assessment?.id || item.assessment_id
        return itemAssessmentId === assessmentId
          ? { ...item, released_at: item.released_at || new Date().toISOString() }
          : item
      }))
    } catch (err) {
      if (err.status === 403) {
        setError('You are not authorized to release results for this assessment.')
      } else if (err.status === 422) {
        setError(err.message || 'Grading must be completed before results can be released.')
        // The backend checks every relevant attempt across the whole
        // assessment (this page only ever sees one student at a time) —
        // reconcile with the real state rather than trust a stale local guess.
        await reloadCurrentStudentAttempts()
      } else {
        setError(err.message || 'Failed to release results. Please try again.')
      }
    } finally {
      setReleasingId('')
    }
  }

  // 1-Click Accept AI Proposal
  const handleAcceptProposal = async (proposalId, e) => {
    if (e) e.stopPropagation()
    setBusyId(proposalId)
    setError('')
    setSuccessMessage('')
    try {
      await acceptGradeProposal(proposalId, 'Accepted AI grading proposal')
      setSuccessMessage('AI Grade proposal accepted successfully!')
      await reloadCurrentStudentAttempts()
    } catch (err) {
      setError(err.message || 'Failed to accept proposal')
    } finally {
      setBusyId('')
    }
  }

  // Open Adjust Proposal Modal
  const openAdjustModal = (item, e) => {
    if (e) e.stopPropagation()
    const proposal = item.pending_proposal
    setProposalActionModal({
      type: 'adjust',
      proposalId: proposal.id,
      item,
      title: 'Adjust AI Grade Proposal',
    })
    setProposalForm({
      final_marks: proposal.proposed_marks ?? '',
      reason: 'Adjusted by instructor',
      manual_marks: '',
    })
    setError('')
  }

  // Open Reject Proposal Modal
  const openRejectModal = (item, e) => {
    if (e) e.stopPropagation()
    const proposal = item.pending_proposal
    setProposalActionModal({
      type: 'reject',
      proposalId: proposal.id,
      item,
      title: 'Reject AI Grade Proposal',
    })
    setProposalForm({
      final_marks: '',
      manual_marks: '0',
      reason: 'AI grading proposal rejected by instructor',
    })
    setError('')
  }

  // Submit Proposal Adjustment / Rejection
  const submitProposalAction = async (e) => {
    e.preventDefault()
    if (!proposalActionModal) return
    setBusyId(proposalActionModal.proposalId)
    setError('')
    setSuccessMessage('')
    try {
      if (proposalActionModal.type === 'adjust') {
        await adjustGradeProposal(proposalActionModal.proposalId, {
          final_marks: Number(proposalForm.final_marks),
          reason: proposalForm.reason || 'Adjusted',
        })
        setSuccessMessage('Proposal adjusted and grade applied successfully!')
      } else if (proposalActionModal.type === 'reject') {
        await rejectGradeProposal(proposalActionModal.proposalId, {
          manual_marks: Number(proposalForm.manual_marks),
          reason: proposalForm.reason || 'Rejected',
        })
        setSuccessMessage('Proposal rejected and manual grade applied!')
      }
      setProposalActionModal(null)
      await reloadCurrentStudentAttempts()
    } catch (err) {
      setError(err.message || 'Action failed')
    } finally {
      setBusyId('')
    }
  }

  // On-demand AI Proposal generation
  const handleRequestAi = async (answerId, e) => {
    if (e) e.stopPropagation()
    setAiGeneratingId(answerId)
    setError('')
    setSuccessMessage('')
    try {
      await requestAiGradeProposal(answerId)
      setSuccessMessage('AI Grade proposal generated successfully!')
      await reloadCurrentStudentAttempts()
    } catch (err) {
      setError(err.message || 'AI service could not evaluate this answer.')
    } finally {
      setAiGeneratingId('')
    }
  }

  // Open Manual Grading Modal
  const openManualGrade = (item, e) => {
    if (e) e.stopPropagation()
    setManualGradeModal(item)
    setManualForm({
      score: item.marks_awarded ?? item.score ?? item.pending_proposal?.proposed_marks ?? '',
      feedback: item.feedback || '',
    })
    setError('')
  }

  // Submit Manual Grade
  const submitManualGrade = async (e) => {
    e.preventDefault()
    if (!manualGradeModal) return
    setBusyId(manualGradeModal.id)
    setError('')
    setSuccessMessage('')
    try {
      await gradeAttempt(manualGradeModal.id, {
        score: manualForm.score,
        marks_awarded: manualForm.score,
        feedback: manualForm.feedback,
      })
      setSuccessMessage('Manual grade saved successfully!')
      setManualGradeModal(null)
      await reloadCurrentStudentAttempts()
    } catch (err) {
      setError(err.message || 'Failed to submit grade')
    } finally {
      setBusyId('')
    }
  }

  const toggleExpand = (id) => {
    setExpandedCards((prev) => ({ ...prev, [id]: !prev[id] }))
  }

  // Derived selected group
  const selectedGroup = useMemo(
    () => groups.find((g) => String(g.id) === String(selectedGroupId)),
    [groups, selectedGroupId]
  )

  // Filtered students in selected group
  const filteredStudents = useMemo(() => {
    if (!studentSearchQuery.trim()) return students
    const q = studentSearchQuery.toLowerCase()
    return students.filter(
      (s) => (s.name || '').toLowerCase().includes(q) || (s.email || '').toLowerCase().includes(q)
    )
  }, [students, studentSearchQuery])

  // Filtered answers in selected attempt
  const filteredAnswers = useMemo(() => {
    if (!selectedAttempt?.answers) return []
    let list = selectedAttempt.answers

    if (answerFilterTab === 'proposals') {
      list = list.filter((item) => Boolean(item.pending_proposal))
    } else if (answerFilterTab === 'manual') {
      list = list.filter((item) => !item.pending_proposal)
    } else if (answerFilterTab === 'code') {
      list = list.filter((item) => item.question_type === 'code')
    }

    if (answerSearchQuery.trim()) {
      const q = answerSearchQuery.toLowerCase()
      list = list.filter((item) => {
        const prompt = (item.prompt || item.question_title || '').toLowerCase()
        return prompt.includes(q)
      })
    }

    return list
  }, [selectedAttempt, answerFilterTab, answerSearchQuery])

  const answersTotalCount = selectedAttempt?.answers?.length || 0
  const answersProposalsCount = useMemo(
    () => (selectedAttempt?.answers || []).filter((item) => Boolean(item.pending_proposal)).length,
    [selectedAttempt]
  )
  const answersManualCount = useMemo(
    () => (selectedAttempt?.answers || []).filter((item) => !item.pending_proposal).length,
    [selectedAttempt]
  )
  const answersCodeCount = useMemo(
    () => (selectedAttempt?.answers || []).filter((item) => item.question_type === 'code').length,
    [selectedAttempt]
  )

  return (
    <div className="space-y-6 animate-in">
      <PageIntro
        eyebrow="Instructor Workspace"
        title="Grading & Evaluation"
        description="Select a group to review students, inspect taken exams, and evaluate submissions."
      />

      {/* Notifications */}
      {error && (
        <div className="flex items-center gap-3 rounded-2xl border border-rose-200 bg-rose-50/80 px-5 py-4 text-sm font-medium text-rose-800 shadow-sm backdrop-blur">
          <AlertCircle className="shrink-0 text-rose-600" size={18} />
          <div className="flex-1">{error}</div>
          <button type="button" onClick={() => setError('')} className="text-rose-600 hover:text-rose-800">
            <XCircle size={16} />
          </button>
        </div>
      )}

      {successMessage && (
        <div className="flex items-center gap-3 rounded-2xl border border-emerald-200 bg-emerald-50/80 px-5 py-4 text-sm font-medium text-emerald-800 shadow-sm backdrop-blur">
          <CheckCircle2 className="shrink-0 text-emerald-600" size={18} />
          <div className="flex-1">{successMessage}</div>
          <button type="button" onClick={() => setSuccessMessage('')} className="text-emerald-600 hover:text-emerald-800">
            <XCircle size={16} />
          </button>
        </div>
      )}

      {/* Group Selector & Breadcrumb Navigation Header */}
      <Panel className="overflow-hidden">
        <div className="flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between sm:p-6">
          <div className="w-full sm:max-w-xs">
            <label className="block text-xs font-bold text-slate-700">
              Group
              <select
                disabled={loadingGroups || !groups.length}
                value={selectedGroupId}
                onChange={(event) => {
                  setSelectedGroupId(event.target.value)
                  setSelectedStudent(null)
                  setSelectedAttempt(null)
                  setError('')
                }}
                className="mt-1.5 h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-slate-400 disabled:opacity-60"
              >
                {loadingGroups && <option value="">Loading groups…</option>}
                {!loadingGroups && !groups.length && <option value="">No groups assigned to you</option>}
                {groups.map((group) => (
                  <option key={group.id} value={group.id}>
                    {group.name || group.title}
                  </option>
                ))}
              </select>
            </label>
          </div>

          {/* Breadcrumb Navigation Trail */}
          <div className="flex flex-wrap items-center gap-2 text-xs text-slate-500">
            <span className="font-semibold text-slate-700">Instructor Grading</span>
            {selectedGroup && (
              <>
                <span className="text-slate-300">/</span>
                <button
                  type="button"
                  onClick={() => {
                    setSelectedStudent(null)
                    setSelectedAttempt(null)
                  }}
                  className={`transition ${
                    !selectedStudent ? 'font-bold text-ink-950' : 'font-semibold hover:text-ink-950 hover:underline'
                  }`}
                >
                  {selectedGroup.name || selectedGroup.title || 'Group'}
                </button>
              </>
            )}
            {selectedStudent && (
              <>
                <span className="text-slate-300">/</span>
                <button
                  type="button"
                  onClick={() => setSelectedAttempt(null)}
                  className={`transition ${
                    !selectedAttempt ? 'font-bold text-ink-950' : 'font-semibold hover:text-ink-950 hover:underline'
                  }`}
                >
                  {selectedStudent.name || 'Student'}
                </button>
              </>
            )}
            {selectedAttempt && (
              <>
                <span className="text-slate-300">/</span>
                <span className="font-bold text-ink-950">
                  {selectedAttempt.assessment?.title || 'Exam Submission'}
                </span>
              </>
            )}
          </div>
        </div>

        {groupsError && (
          <div className="border-t border-rose-100 bg-rose-50/70 px-6 py-3 text-xs font-semibold text-rose-700">
            {groupsError}
          </div>
        )}
      </Panel>

      {/* Main Content Area: Group Students -> Student's Exams -> Exam Details & Grading */}
      <Panel className="overflow-hidden">
        {/* VIEW 3: Exam Details & Question Grading */}
        {selectedAttempt && selectedStudent && (
          <div className="space-y-5 p-5 sm:p-6">
            {/* Exam Header */}
            <div className="flex flex-col gap-4 border-b border-slate-100 pb-5 lg:flex-row lg:items-center lg:justify-between">
              <div className="space-y-1.5">
                <div className="flex items-center gap-2">
                  <button
                    type="button"
                    onClick={() => setSelectedAttempt(null)}
                    className="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-xs font-bold text-slate-700 shadow-sm transition hover:border-slate-300 hover:bg-slate-50"
                  >
                    <ArrowLeft size={13} /> Back to Exams
                  </button>
                  <span className="text-slate-300">·</span>
                  <span className="flex items-center gap-1 text-xs font-semibold text-slate-600">
                    <User size={13} className="text-slate-400" />
                    {selectedStudent.name}
                  </span>
                </div>
                <h3 className="text-lg font-bold text-ink-950">
                  {selectedAttempt.assessment?.title || 'Assessment Submission'}
                </h3>
                <div className="flex flex-wrap items-center gap-3 text-xs text-slate-500">
                  <span>
                    Submitted: <strong>{formatDate(selectedAttempt.submitted_at || selectedAttempt.started_at)}</strong>
                  </span>
                  <span>·</span>
                  <Pill tone={selectedAttempt.state === 'graded' ? 'mint' : 'amber'}>
                    {selectedAttempt.state || selectedAttempt.status || 'submitted'}
                  </Pill>
                  {selectedAttempt.assessment?.type && (
                    <Pill tone="slate">{selectedAttempt.assessment.type.replace('_', ' ')}</Pill>
                  )}
                </div>
              </div>

              {/* Total Score Widget */}
              <div className="flex items-center gap-3 rounded-2xl border border-slate-200/80 bg-slate-50/70 px-4 py-3">
                <div className="text-right">
                  <p className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Total Score</p>
                  <p className="text-lg font-black text-ink-950">
                    {selectedAttempt.score != null ? selectedAttempt.score : '—'}{' '}
                    <span className="text-xs font-semibold text-slate-500">
                      / {selectedAttempt.total_marks ?? '—'}
                    </span>
                  </p>
                </div>
                {selectedAttempt.percentage != null && (
                  <Pill tone="mint">
                    <span className="font-bold">{selectedAttempt.percentage}%</span>
                  </Pill>
                )}
              </div>
            </div>

            {/* Answer Filters & Search Bar */}
            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
              <div className="flex flex-wrap items-center gap-1.5 rounded-xl bg-slate-100/80 p-1.5 text-xs font-semibold text-slate-600">
                <button
                  type="button"
                  onClick={() => setAnswerFilterTab('all')}
                  className={`rounded-lg px-3 py-1.5 transition-all ${
                    answerFilterTab === 'all'
                      ? 'bg-white font-bold text-ink-950 shadow-sm'
                      : 'hover:text-ink-950'
                  }`}
                >
                  All Questions ({answersTotalCount})
                </button>
                <button
                  type="button"
                  onClick={() => setAnswerFilterTab('proposals')}
                  className={`flex items-center gap-1.5 rounded-lg px-3 py-1.5 transition-all ${
                    answerFilterTab === 'proposals'
                      ? 'bg-white font-bold text-violet-700 shadow-sm'
                      : 'hover:text-violet-700'
                  }`}
                >
                  <Sparkles size={12} className="text-violet-500" />
                  AI Proposals ({answersProposalsCount})
                </button>
                <button
                  type="button"
                  onClick={() => setAnswerFilterTab('manual')}
                  className={`rounded-lg px-3 py-1.5 transition-all ${
                    answerFilterTab === 'manual'
                      ? 'bg-white font-bold text-ink-950 shadow-sm'
                      : 'hover:text-ink-950'
                  }`}
                >
                  Manual / Open ({answersManualCount})
                </button>
                {answersCodeCount > 0 && (
                  <button
                    type="button"
                    onClick={() => setAnswerFilterTab('code')}
                    className={`flex items-center gap-1.5 rounded-lg px-3 py-1.5 transition-all ${
                      answerFilterTab === 'code'
                        ? 'bg-white font-bold text-sky-700 shadow-sm'
                        : 'hover:text-sky-700'
                    }`}
                  >
                    <Code2 size={12} className="text-sky-500" />
                    Code ({answersCodeCount})
                  </button>
                )}
              </div>

              <div className="relative w-full sm:w-64">
                <Search className="absolute left-3 top-2.5 text-slate-400" size={14} />
                <input
                  type="text"
                  placeholder="Search question prompt…"
                  value={answerSearchQuery}
                  onChange={(e) => setAnswerSearchQuery(e.target.value)}
                  className="w-full rounded-xl border border-slate-200 bg-white py-2 pl-9 pr-3 text-xs placeholder:text-slate-400 focus:border-ink-900 focus:outline-none"
                />
              </div>
            </div>

            {/* Questions / Answers List */}
            {filteredAnswers.length === 0 ? (
              <div className="py-12">
                <EmptyState
                  icon={CheckCircle2}
                  title={answerSearchQuery ? 'No matching questions found' : 'No questions recorded'}
                  description={
                    answerSearchQuery
                      ? 'Try adjusting your search terms or filter.'
                      : 'This exam attempt does not have any recorded answers.'
                  }
                />
              </div>
            ) : (
              <div className="space-y-4 pt-2">
                {filteredAnswers.map((item, index) => {
                  const isExpanded = expandedCards[item.id] ?? true
                  const isCode = item.question_type === 'code'
                  const hasProposal = Boolean(item.pending_proposal)
                  const isAiBusy = aiGeneratingId === item.id
                  const isActionBusy = busyId === item.id || (hasProposal && busyId === item.pending_proposal.id)

                  return (
                    <div
                      key={item.id}
                      className="overflow-hidden rounded-2xl border border-slate-200/90 bg-white shadow-sm transition-all duration-200 hover:border-slate-300"
                    >
                      {/* Card Header */}
                      <div className="flex flex-col gap-3 bg-slate-50/70 px-5 py-3.5 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex flex-wrap items-center gap-2.5">
                          <span className="font-bold text-ink-950 text-sm">
                            Question {index + 1}
                            {item.question_title ? ` · ${item.question_title}` : ''}
                          </span>
                        </div>

                        <div className="flex items-center gap-2">
                          {item.question_type && (
                            <Pill tone={isCode ? 'blue' : 'slate'}>
                              {isCode ? <Code2 size={11} className="mr-1 inline" /> : null}
                              {item.question_type.replace('_', ' ')}
                            </Pill>
                          )}
                          {item.max_mark != null && (
                            <Pill tone="mint">Max: {item.max_mark} pts</Pill>
                          )}
                          {hasProposal && (
                            <span className="inline-flex items-center gap-1 rounded-full bg-violet-100 px-2.5 py-0.5 text-[11px] font-bold text-violet-800">
                              <Sparkles size={11} /> AI Proposal
                            </span>
                          )}
                          <button
                            type="button"
                            onClick={() => toggleExpand(item.id)}
                            className="rounded-lg p-1 text-slate-400 hover:bg-slate-200 hover:text-slate-700"
                          >
                            {isExpanded ? <ChevronUp size={16} /> : <ChevronDown size={16} />}
                          </button>
                        </div>
                      </div>

                      {/* Card Body */}
                      {isExpanded && (
                        <div className="space-y-4 p-5">
                          {/* Question Prompt */}
                          <div className="rounded-xl border border-slate-100 bg-slate-50/50 p-3.5">
                            <p className="text-[11px] font-bold uppercase tracking-wider text-slate-400">
                              Prompt
                            </p>
                            <p className="mt-1 text-sm font-medium leading-relaxed text-ink-950">
                              {item.prompt || item.question_title || 'Question prompt not provided in payload.'}
                            </p>
                          </div>

                          {/* Student's Answer */}
                          <div>
                            <div className="flex items-center justify-between mb-1.5">
                              <p className="text-[11px] font-bold uppercase tracking-wider text-slate-400">
                                Student's Answer
                              </p>
                              {isCode && (
                                <span className="text-[11px] font-mono text-slate-400">Code submission</span>
                              )}
                            </div>

                            {isCode ? (
                              <div className="overflow-hidden rounded-xl border border-slate-800 bg-slate-950 p-4 font-mono text-xs text-emerald-300">
                                <pre className="overflow-x-auto whitespace-pre-wrap">
                                  {typeof item.answer === 'string'
                                    ? item.answer
                                    : item.answer?.code || JSON.stringify(item.answer, null, 2)}
                                </pre>

                                {/* Execution Output if present */}
                                {item.execution_result && (
                                  <div className="mt-3 border-t border-slate-800 pt-3 text-[11px]">
                                    <div className="flex items-center gap-2 text-slate-400">
                                      <span>
                                        Status: <strong className="text-white">{item.execution_result.status || 'executed'}</strong>
                                      </span>
                                      <span>·</span>
                                      <span>
                                        Passed:{' '}
                                        <strong className="text-emerald-400">
                                          {item.execution_result.tests_passed ?? 0}
                                        </strong>{' '}
                                        / {item.execution_result.tests_total ?? 0} tests
                                      </span>
                                    </div>
                                  </div>
                                )}
                              </div>
                            ) : (
                              <div className="rounded-xl border border-slate-200 bg-white p-4 text-sm leading-relaxed text-slate-800 shadow-inner">
                                {item.answer != null && item.answer !== '' ? (
                                  typeof item.answer === 'string' ? (
                                    item.answer
                                  ) : (
                                    JSON.stringify(item.answer)
                                  )
                                ) : (
                                  <span className="italic text-slate-400">No answer provided by student.</span>
                                )}
                              </div>
                            )}
                          </div>

                          {/* AI Grade Proposal Banner */}
                          {hasProposal && (
                            <div className="relative overflow-hidden rounded-2xl border border-violet-200 bg-gradient-to-r from-violet-50 via-purple-50 to-indigo-50 p-4">
                              <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                                <div className="space-y-1">
                                  <div className="flex items-center gap-2">
                                    <span className="flex h-6 w-6 items-center justify-center rounded-lg bg-violet-600 text-white shadow-sm">
                                      <Sparkles size={13} />
                                    </span>
                                    <span className="text-xs font-bold uppercase tracking-wider text-violet-900">
                                      AI Grade Proposal
                                    </span>
                                    <span className="rounded-md bg-violet-200/70 px-2 py-0.5 text-[10px] font-bold text-violet-800">
                                      {item.pending_proposal.model_version || 'LLM Grader'}
                                    </span>
                                  </div>

                                  <div className="flex items-baseline gap-2 pt-1">
                                    <span className="text-2xl font-black text-violet-950">
                                      {item.pending_proposal.proposed_marks}
                                    </span>
                                    <span className="text-xs font-semibold text-violet-700">
                                      / {item.max_mark ?? '—'} Marks
                                    </span>
                                  </div>

                                  {item.pending_proposal.why && (
                                    <p className="pt-1 text-xs leading-relaxed text-violet-900">
                                      <strong className="font-semibold text-violet-950">AI Reasoning: </strong>
                                      {item.pending_proposal.why}
                                    </p>
                                  )}
                                </div>

                                {/* AI Proposal Action Buttons */}
                                {canPropose && (
                                  <div className="flex flex-wrap items-center gap-2 shrink-0 pt-2 lg:pt-0">
                                    <button
                                      type="button"
                                      disabled={isActionBusy}
                                      onClick={(e) => handleAcceptProposal(item.pending_proposal.id, e)}
                                      className="flex items-center gap-1.5 rounded-xl bg-ink-900 px-3.5 py-2 text-xs font-bold text-white shadow-sm transition hover:bg-black disabled:opacity-50"
                                    >
                                      {isActionBusy ? (
                                        <Loader2 size={13} className="animate-spin" />
                                      ) : (
                                        <Check size={13} />
                                      )}
                                      Accept Proposal
                                    </button>

                                    <button
                                      type="button"
                                      disabled={isActionBusy}
                                      onClick={(e) => openAdjustModal(item, e)}
                                      className="flex items-center gap-1.5 rounded-xl border border-violet-300 bg-white px-3 py-2 text-xs font-bold text-violet-900 transition hover:bg-violet-50 disabled:opacity-50"
                                    >
                                      Adjust Score
                                    </button>

                                    <button
                                      type="button"
                                      disabled={isActionBusy}
                                      onClick={(e) => openRejectModal(item, e)}
                                      className="flex items-center gap-1.5 rounded-xl border border-rose-200 bg-white px-3 py-2 text-xs font-bold text-rose-700 transition hover:bg-rose-50 disabled:opacity-50"
                                    >
                                      Reject
                                    </button>
                                  </div>
                                )}
                              </div>
                            </div>
                          )}

                          {/* Footer Controls */}
                          <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-3">
                            <div className="flex flex-wrap items-center gap-3 text-xs text-slate-500">
                              <div className="flex items-center gap-1.5">
                                <span>Status:</span>
                                <Pill
                                  tone={
                                    item.grading_status === 'manually_graded' || item.grading_status === 'auto_graded'
                                      ? 'mint'
                                      : 'amber'
                                  }
                                >
                                  {item.grading_status || 'review_required'}
                                </Pill>
                              </div>
                              {item.marks_awarded != null && (
                                <span className="font-semibold text-slate-700">
                                  Awarded: <strong>{item.marks_awarded}</strong> / {item.max_mark ?? '—'} pts
                                </span>
                              )}
                              {item.feedback && (
                                <span className="text-slate-400 italic truncate max-w-xs">
                                  "{item.feedback}"
                                </span>
                              )}
                            </div>

                            <div className="flex items-center gap-2">
                              {/* On-demand AI request button */}
                              {!hasProposal && item.is_ai_eligible && (
                                <button
                                  type="button"
                                  disabled={isAiBusy}
                                  onClick={(e) => handleRequestAi(item.id, e)}
                                  className="flex items-center gap-1.5 rounded-xl border border-violet-200 bg-violet-50 px-3 py-2 text-xs font-bold text-violet-800 transition hover:bg-violet-100 disabled:opacity-50"
                                >
                                  {isAiBusy ? (
                                    <Loader2 size={13} className="animate-spin" />
                                  ) : (
                                    <Sparkles size={13} />
                                  )}
                                  {isAiBusy ? 'Generating AI Proposal…' : 'Generate AI Proposal'}
                                </button>
                              )}

                              {/* Manual Grade Button */}
                              {canGrade && (
                                <button
                                  type="button"
                                  onClick={(e) => openManualGrade(item, e)}
                                  className="flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-xs font-bold text-slate-700 shadow-sm transition hover:border-slate-300 hover:bg-slate-50"
                                >
                                  <FileEdit size={13} />
                                  Manual Grade
                                </button>
                              )}
                            </div>
                          </div>
                        </div>
                      )}
                    </div>
                  )
                })}
              </div>
            )}
          </div>
        )}

        {/* VIEW 2: Student's Taken Exams */}
        {!selectedAttempt && selectedStudent && (
          <div className="space-y-5 p-5 sm:p-6">
            {/* Student Header */}
            <div className="flex flex-col gap-3 border-b border-slate-100 pb-5 sm:flex-row sm:items-center sm:justify-between">
              <div className="space-y-1">
                <div className="flex items-center gap-2">
                  <button
                    type="button"
                    onClick={() => setSelectedStudent(null)}
                    className="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-xs font-bold text-slate-700 shadow-sm transition hover:border-slate-300 hover:bg-slate-50"
                  >
                    <ArrowLeft size={13} /> Back to Students
                  </button>
                  <span className="text-slate-300">·</span>
                  <span className="text-xs font-semibold text-slate-500">
                    {selectedGroup?.name || selectedGroup?.title || 'Group'}
                  </span>
                </div>
                <h3 className="text-lg font-bold text-ink-950 flex items-center gap-2">
                  <User size={18} className="text-slate-400" />
                  {selectedStudent.name || 'Student'}
                </h3>
                {selectedStudent.email && (
                  <p className="text-xs text-slate-500">{selectedStudent.email}</p>
                )}
              </div>

              <button
                type="button"
                onClick={() => reloadCurrentStudentAttempts()}
                disabled={loadingAttempts}
                className="flex h-9 items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-700 transition hover:border-slate-300 hover:bg-slate-50 disabled:opacity-50"
              >
                <RefreshCw size={13} className={loadingAttempts ? 'animate-spin' : ''} />
                Refresh Exams
              </button>
            </div>

            {/* Attempts Loading / Error / List */}
            {loadingAttempts && <ListSkeleton rows={3} />}

            {attemptsError && (
              <div className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-xs font-medium text-rose-700">
                {attemptsError}
              </div>
            )}

            {!loadingAttempts && !attemptsError && attempts.length === 0 && (
              <div className="py-12">
                <EmptyState
                  icon={BookOpen}
                  title="No taken exams found"
                  description="This student has not submitted any assessment attempts yet."
                />
              </div>
            )}

            {!loadingAttempts && !attemptsError && attempts.length > 0 && (
              <div className="space-y-3">
                <p className="text-xs font-bold text-slate-500 uppercase tracking-wider">
                  Taken Assessments ({attempts.length})
                </p>

                {attempts.map((attempt) => {
                  const isGraded = attempt.state === 'graded' || attempt.status === 'graded'
                  const isSubmitted = attempt.state === 'submitted' || attempt.status === 'submitted'
                  const answers = attempt.answers || []
                  const proposalCount = answers.filter((a) => Boolean(a.pending_proposal)).length
                  const pendingCount = answers.filter(
                    (a) => a.grading_status === 'pending' || a.grading_status === 'review_required'
                  ).length
                  const assessmentId = attempt.assessment?.id || attempt.assessment_id
                  const releaseInfo = assessmentId ? releaseInfoForAssessment(assessmentId) : null
                  const isReleasing = releasingId === assessmentId

                  return (
                    <div
                      key={attempt.id}
                      onClick={() => setSelectedAttempt(attempt)}
                      className="group cursor-pointer rounded-2xl border border-slate-200 bg-white p-5 shadow-sm transition hover:border-slate-300 hover:shadow-md"
                    >
                      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div className="space-y-1.5">
                          <div className="flex flex-wrap items-center gap-2">
                            <span className="font-bold text-ink-950 text-sm sm:text-base group-hover:text-primary-600 transition">
                              {attempt.assessment?.title || 'Assessment'}
                            </span>
                            {attempt.assessment?.type && (
                              <Pill tone="slate">{attempt.assessment.type.replace('_', ' ')}</Pill>
                            )}
                            <Pill tone={isGraded ? 'mint' : isSubmitted ? 'amber' : 'slate'}>
                              {attempt.state || attempt.status || 'in_progress'}
                            </Pill>
                            {proposalCount > 0 && (
                              <span className="inline-flex items-center gap-1 rounded-full bg-violet-100 px-2.5 py-0.5 text-xs font-bold text-violet-800">
                                <Sparkles size={11} /> {proposalCount} AI Proposal{proposalCount > 1 ? 's' : ''}
                              </span>
                            )}
                            {pendingCount > 0 && (
                              <span className="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-bold text-amber-800">
                                <Clock size={11} /> {pendingCount} Needs Review
                              </span>
                            )}
                          </div>

                          <div className="flex flex-wrap items-center gap-3 text-xs text-slate-500">
                            <span>
                              Submitted: <strong>{formatDate(attempt.submitted_at || attempt.started_at)}</strong>
                            </span>
                            <span>·</span>
                            <span>{answers.length} Question{answers.length === 1 ? '' : 's'}</span>
                          </div>
                        </div>

                        <div className="flex items-center gap-4">
                          {attempt.score != null && (
                            <div className="text-right">
                              <div className="text-base font-black text-ink-950 sm:text-lg">
                                {attempt.score}{' '}
                                <span className="text-xs font-semibold text-slate-500">
                                  / {attempt.total_marks ?? '—'}
                                </span>
                              </div>
                              {attempt.percentage != null && (
                                <div className="text-xs font-bold text-emerald-600">
                                  {attempt.percentage}%
                                </div>
                              )}
                            </div>
                          )}

                          <button
                            type="button"
                            className="inline-flex items-center gap-1 rounded-xl bg-slate-100 px-3.5 py-2 text-xs font-bold text-slate-700 transition group-hover:bg-ink-900 group-hover:text-white"
                          >
                            Open Exam
                            <ChevronRight size={14} />
                          </button>
                        </div>
                      </div>

                      {releaseInfo && (
                        <div
                          onClick={(e) => e.stopPropagation()}
                          className="mt-4 flex flex-col gap-2 border-t border-slate-100 pt-4 sm:flex-row sm:items-center sm:justify-between"
                        >
                          <div className="flex flex-wrap items-center gap-2">
                            <Pill tone={releaseInfo.isReleased ? 'mint' : releaseInfo.isFullyGraded ? 'amber' : 'slate'}>
                              {releaseInfo.isReleased ? 'Released' : releaseInfo.isFullyGraded ? 'Ready to release' : 'Grading incomplete'}
                            </Pill>
                            {!releaseInfo.isReleased && (
                              <span className="text-[11px] font-semibold text-slate-400">
                                {releaseInfo.isFullyGraded
                                  ? `${releaseInfo.gradedCount}/${releaseInfo.total} attempt${releaseInfo.total === 1 ? '' : 's'} graded`
                                  : 'Complete grading all attempts before releasing results.'}
                              </span>
                            )}
                          </div>
                          <button
                            type="button"
                            disabled={releaseInfo.isReleased || !releaseInfo.isFullyGraded || isReleasing}
                            onClick={(e) => handleReleaseResults(assessmentId, e)}
                            className="inline-flex items-center justify-center gap-1.5 rounded-xl border border-teal-200 bg-white px-3.5 py-2 text-xs font-bold text-teal-800 transition hover:bg-teal-50 disabled:cursor-not-allowed disabled:opacity-50"
                          >
                            {isReleasing ? (
                              <><Loader2 size={13} className="animate-spin" /> Releasing...</>
                            ) : releaseInfo.isReleased ? (
                              <><CheckCircle2 size={13} /> Released</>
                            ) : (
                              'Release Results'
                            )}
                          </button>
                        </div>
                      )}
                    </div>
                  )
                })}
              </div>
            )}
          </div>
        )}

        {/* VIEW 1: Students in Selected Group */}
        {!selectedAttempt && !selectedStudent && (
          <div className="space-y-5 p-5 sm:p-6">
            <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between border-b border-slate-100 pb-5">
              <div>
                <h3 className="text-base font-bold text-ink-950 flex items-center gap-2">
                  <Users size={18} className="text-slate-500" />
                  Students in {selectedGroup?.name || selectedGroup?.title || 'Selected Group'}
                </h3>
                <p className="text-xs text-slate-500">
                  Select a student to view their submitted exams and evaluate their answers.
                </p>
              </div>

              {/* Student Search */}
              <div className="relative w-full sm:w-72">
                <Search className="absolute left-3 top-2.5 text-slate-400" size={14} />
                <input
                  type="text"
                  placeholder="Search student by name or email…"
                  value={studentSearchQuery}
                  onChange={(e) => setStudentSearchQuery(e.target.value)}
                  className="w-full rounded-xl border border-slate-200 bg-white py-2 pl-9 pr-3 text-xs placeholder:text-slate-400 focus:border-ink-900 focus:outline-none"
                />
              </div>
            </div>

            {/* Students Loading / Error / List */}
            {loadingStudents && <ListSkeleton rows={4} />}

            {studentsError && (
              <div className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-xs font-medium text-rose-700">
                {studentsError}
              </div>
            )}

            {!loadingStudents && !studentsError && filteredStudents.length === 0 && (
              <div className="py-12">
                <EmptyState
                  icon={User}
                  title={studentSearchQuery ? 'No matching students found' : 'No students in this group'}
                  description={
                    studentSearchQuery
                      ? 'Try different keywords to find the student.'
                      : 'This group does not contain any active students.'
                  }
                />
              </div>
            )}

            {!loadingStudents && !studentsError && filteredStudents.length > 0 && (
              <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                {filteredStudents.map((student) => (
                  <div
                    key={student.id}
                    onClick={() => setSelectedStudent(student)}
                    className="group flex cursor-pointer items-center justify-between rounded-2xl border border-slate-200 bg-white p-4 shadow-sm transition hover:border-slate-300 hover:shadow-md"
                  >
                    <div className="flex items-center gap-3 min-w-0">
                      <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-slate-100 text-slate-600 transition group-hover:bg-ink-900 group-hover:text-white">
                        <User size={18} />
                      </div>
                      <div className="min-w-0">
                        <h4 className="truncate text-sm font-bold text-ink-950 transition group-hover:text-primary-600">
                          {student.name || 'Unnamed Student'}
                        </h4>
                        {student.email && (
                          <p className="truncate text-xs text-slate-400">{student.email}</p>
                        )}
                      </div>
                    </div>
                    <ChevronRight size={16} className="shrink-0 text-slate-300 transition group-hover:text-ink-950" />
                  </div>
                ))}
              </div>
            )}
          </div>
        )}
      </Panel>

      {/* Manual Grade Modal */}
      {manualGradeModal && (
        <Modal title="Manual Grade Submission" onClose={() => setManualGradeModal(null)}>
          <form onSubmit={submitManualGrade} className="space-y-4">
            <div className="rounded-xl bg-slate-50 p-3 text-xs text-slate-600">
              <p className="font-bold text-ink-950">
                {manualGradeModal.student?.name || 'Student'} · {manualGradeModal.assessment_title || 'Assessment'}
              </p>
              {manualGradeModal.prompt && (
                <p className="mt-1 line-clamp-2 text-slate-500">{manualGradeModal.prompt}</p>
              )}
            </div>

            <div>
              <div className="flex items-center justify-between">
                <label className="text-xs font-bold text-slate-700">Marks Awarded</label>
                {manualGradeModal.max_mark != null && (
                  <span className="text-xs font-semibold text-slate-500">
                    Max allowed: {manualGradeModal.max_mark} pts
                  </span>
                )}
              </div>
              <input
                required
                min="0"
                max={manualGradeModal.max_mark ?? undefined}
                step="0.01"
                type="number"
                placeholder={manualGradeModal.max_mark ? `0 to ${manualGradeModal.max_mark}` : 'e.g. 5'}
                value={manualForm.score}
                onChange={(e) => setManualForm((curr) => ({ ...curr, score: e.target.value }))}
                className={inputClass}
              />
            </div>

            <div>
              <label className="text-xs font-bold text-slate-700">Feedback for Student</label>
              <textarea
                rows={4}
                placeholder="Optional feedback or rationale for the score…"
                value={manualForm.feedback}
                onChange={(e) => setManualForm((curr) => ({ ...curr, feedback: e.target.value }))}
                className={inputClass}
              />
            </div>

            <div className="flex justify-end gap-2 pt-2 border-t border-slate-100">
              <button
                type="button"
                onClick={() => setManualGradeModal(null)}
                className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-600 hover:bg-slate-50"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={busyId === manualGradeModal.id}
                className="flex items-center gap-1.5 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white transition hover:bg-black disabled:opacity-50"
              >
                {busyId === manualGradeModal.id && <Loader2 size={13} className="animate-spin" />}
                {busyId === manualGradeModal.id ? 'Saving…' : 'Submit Grade'}
              </button>
            </div>
          </form>
        </Modal>
      )}

      {/* Adjust / Reject Proposal Modal */}
      {proposalActionModal && (
        <Modal title={proposalActionModal.title} onClose={() => setProposalActionModal(null)}>
          <form onSubmit={submitProposalAction} className="space-y-4">
            <div className="rounded-xl bg-slate-50 p-3 text-xs text-slate-600">
              <p className="font-bold text-ink-950">
                {proposalActionModal.item.student?.name || 'Student'} · {proposalActionModal.item.assessment_title || 'Assessment'}
              </p>
              <p className="mt-1 text-slate-500">
                AI Proposed: <strong>{proposalActionModal.item.pending_proposal?.proposed_marks}</strong>
                {proposalActionModal.item.max_mark != null && ` / ${proposalActionModal.item.max_mark}`}
              </p>
            </div>

            {proposalActionModal.type === 'adjust' && (
              <div>
                <div className="flex items-center justify-between">
                  <label className="text-xs font-bold text-slate-700">Adjusted Marks</label>
                  {proposalActionModal.item.max_mark != null && (
                    <span className="text-xs font-semibold text-slate-500">
                      Max: {proposalActionModal.item.max_mark} pts
                    </span>
                  )}
                </div>
                <input
                  required
                  type="number"
                  step="0.1"
                  min="0"
                  max={proposalActionModal.item.max_mark ?? undefined}
                  value={proposalForm.final_marks}
                  onChange={(e) => setProposalForm((curr) => ({ ...curr, final_marks: e.target.value }))}
                  className={inputClass}
                />
              </div>
            )}

            {proposalActionModal.type === 'reject' && (
              <div>
                <div className="flex items-center justify-between">
                  <label className="text-xs font-bold text-slate-700">Manual Marks Override</label>
                  {proposalActionModal.item.max_mark != null && (
                    <span className="text-xs font-semibold text-slate-500">
                      Max: {proposalActionModal.item.max_mark} pts
                    </span>
                  )}
                </div>
                <input
                  required
                  type="number"
                  step="0.1"
                  min="0"
                  max={proposalActionModal.item.max_mark ?? undefined}
                  value={proposalForm.manual_marks}
                  onChange={(e) => setProposalForm((curr) => ({ ...curr, manual_marks: e.target.value }))}
                  className={inputClass}
                />
              </div>
            )}

            <div>
              <label className="text-xs font-bold text-slate-700">Reason / Notes</label>
              <textarea
                required
                rows={3}
                placeholder="Explain why this proposal is adjusted or rejected…"
                value={proposalForm.reason}
                onChange={(e) => setProposalForm((curr) => ({ ...curr, reason: e.target.value }))}
                className={inputClass}
              />
            </div>

            <div className="flex justify-end gap-2 pt-2 border-t border-slate-100">
              <button
                type="button"
                onClick={() => setProposalActionModal(null)}
                className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-600 hover:bg-slate-50"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={Boolean(busyId)}
                className="flex items-center gap-1.5 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white transition hover:bg-black disabled:opacity-50"
              >
                {busyId && <Loader2 size={13} className="animate-spin" />}
                {busyId ? 'Processing…' : 'Confirm & Save'}
              </button>
            </div>
          </form>
        </Modal>
      )}
    </div>
  )
}

export default Grading
