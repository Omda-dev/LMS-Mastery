import {
  AlertCircle,
  Check,
  CheckCircle2,
  ChevronDown,
  ChevronUp,
  Clock,
  Code2,
  FileEdit,
  Loader2,
  RefreshCw,
  Search,
  Sparkles,
  User,
  XCircle,
} from 'lucide-react'
import { useCallback, useMemo, useState } from 'react'
import {
  acceptGradeProposal,
  adjustGradeProposal,
  getGradingQueue,
  gradeAttempt,
  rejectGradeProposal,
  requestAiGradeProposal,
} from '../api/instructor'
import { EmptyState, ListSkeleton, Modal, PageIntro, Panel, Pill, StatCard } from '../components/ui'
import { CAPABILITY } from '../context/permissions'
import { useUser } from '../context/UserContext'
import { inputClass, useRemoteList } from './InstructorShared'

export function Grading() {
  const { can } = useUser()
  const canGrade = can(CAPABILITY.GRADING_GRADE)
  const canPropose = can(CAPABILITY.GRADING_PROPOSE)

  const load = useCallback(() => getGradingQueue(), [])
  const { items, loading, error, setError, reload } = useRemoteList('grading-queue', load)

  // Filter & Search states
  const [activeTab, setActiveTab] = useState('all') // 'all' | 'proposals' | 'manual' | 'code'
  const [searchQuery, setSearchQuery] = useState('')
  const [expandedCards, setExpandedCards] = useState({})

  // Action states
  const [busyId, setBusyId] = useState('')
  const [aiGeneratingId, setAiGeneratingId] = useState('')
  const [successMessage, setSuccessMessage] = useState('')

  // Modals state
  const [manualGradeModal, setManualGradeModal] = useState(null)
  const [manualForm, setManualForm] = useState({ score: '', feedback: '' })

  const [proposalActionModal, setProposalActionModal] = useState(null)
  const [proposalForm, setProposalForm] = useState({ reason: '', final_marks: '', manual_marks: '' })

  const toggleExpand = (id) => {
    setExpandedCards((prev) => ({ ...prev, [id]: !prev[id] }))
  }

  // Derived counts
  const totalCount = items.length
  const proposalsCount = useMemo(() => items.filter((item) => Boolean(item.pending_proposal)).length, [items])
  const codeCount = useMemo(() => items.filter((item) => item.question_type === 'code').length, [items])
  const manualCount = useMemo(() => items.filter((item) => !item.pending_proposal).length, [items])

  // Filtered list
  const filteredItems = useMemo(() => {
    let result = items

    if (activeTab === 'proposals') {
      result = result.filter((item) => Boolean(item.pending_proposal))
    } else if (activeTab === 'manual') {
      result = result.filter((item) => !item.pending_proposal)
    } else if (activeTab === 'code') {
      result = result.filter((item) => item.question_type === 'code')
    }

    if (searchQuery.trim()) {
      const q = searchQuery.toLowerCase()
      result = result.filter((item) => {
        const title = (item.assessment_title || item.assessment?.title || '').toLowerCase()
        const student = (item.student?.name || item.student?.email || '').toLowerCase()
        const prompt = (item.prompt || item.question_title || '').toLowerCase()
        return title.includes(q) || student.includes(q) || prompt.includes(q)
      })
    }

    return result
  }, [items, activeTab, searchQuery])

  // 1-Click Accept AI Proposal
  const handleAcceptProposal = async (proposalId, e) => {
    if (e) e.stopPropagation()
    setBusyId(proposalId)
    setError('')
    setSuccessMessage('')
    try {
      await acceptGradeProposal(proposalId, 'Accepted AI grading proposal')
      setSuccessMessage('AI Grade proposal accepted successfully!')
      await reload()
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
      await reload()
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
      await reload()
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
      await reload()
    } catch (err) {
      setError(err.message || 'Failed to submit grade')
    } finally {
      setBusyId('')
    }
  }

  return (
    <div className="space-y-6 animate-in">
      <PageIntro
        eyebrow="Instructor Workspace"
        title="Grading & Evaluation"
        description=""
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

      {/* KPI Cards */}
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <StatCard
          icon={Clock}
          label="Total Pending Submissions"
          value={loading ? '…' : totalCount}
          hint={totalCount > 0 ? 'Requires evaluation' : 'All caught up!'}
          tone="amber"
        />
        <StatCard
          icon={Sparkles}
          label="AI Proposals Ready ✨"
          value={loading ? '…' : proposalsCount}
          hint={proposalsCount > 0 ? 'Ready for 1-click approval' : 'No pending AI proposals'}
          tone="violet"
        />
        <StatCard
          icon={FileEdit}
          label="Needs Manual Grading"
          value={loading ? '…' : manualCount}
          hint={codeCount > 0 ? `${codeCount} code question(s)` : 'Direct grading required'}
          tone="blue"
        />
      </div>

      {/* Main Container */}
      <Panel className="overflow-hidden">
        {/* Navigation & Action Bar */}
        <div className="flex flex-col gap-4 border-b border-slate-100 p-5 lg:flex-row lg:items-center lg:justify-between">
          {/* Filter Tabs */}
          <div className="flex flex-wrap items-center gap-1.5 rounded-xl bg-slate-100/80 p-1.5 text-xs font-semibold text-slate-600">
            <button
              type="button"
              onClick={() => setActiveTab('all')}
              className={`rounded-lg px-3.5 py-1.5 transition-all ${
                activeTab === 'all'
                  ? 'bg-white font-bold text-ink-950 shadow-sm'
                  : 'hover:text-ink-950'
              }`}
            >
              All Submissions ({totalCount})
            </button>
            <button
              type="button"
              onClick={() => setActiveTab('proposals')}
              className={`flex items-center gap-1.5 rounded-lg px-3.5 py-1.5 transition-all ${
                activeTab === 'proposals'
                  ? 'bg-white font-bold text-violet-700 shadow-sm'
                  : 'hover:text-violet-700'
              }`}
            >
              <Sparkles size={13} className="text-violet-500" />
              AI Proposals Ready ({proposalsCount})
            </button>
            <button
              type="button"
              onClick={() => setActiveTab('manual')}
              className={`rounded-lg px-3.5 py-1.5 transition-all ${
                activeTab === 'manual'
                  ? 'bg-white font-bold text-ink-950 shadow-sm'
                  : 'hover:text-ink-950'
              }`}
            >
              Manual / Open ({manualCount})
            </button>
            {codeCount > 0 && (
              <button
                type="button"
                onClick={() => setActiveTab('code')}
                className={`flex items-center gap-1.5 rounded-lg px-3.5 py-1.5 transition-all ${
                  activeTab === 'code'
                    ? 'bg-white font-bold text-sky-700 shadow-sm'
                    : 'hover:text-sky-700'
                }`}
              >
                <Code2 size={13} className="text-sky-500" />
                Code ({codeCount})
              </button>
            )}
          </div>

          {/* Search & Refresh */}
          <div className="flex items-center gap-3">
            <div className="relative flex-1 lg:w-72">
              <Search className="absolute left-3 top-2.5 text-slate-400" size={15} />
              <input
                type="text"
                placeholder="Search student, assessment, question…"
                value={searchQuery}
                onChange={(e) => setSearchQuery(e.target.value)}
                className="w-full rounded-xl border border-slate-200 bg-white py-2 pl-9 pr-3 text-xs placeholder:text-slate-400 focus:border-ink-900 focus:outline-none"
              />
            </div>
            <button
              type="button"
              onClick={() => reload()}
              disabled={loading}
              title="Refresh queue"
              className="flex h-9 w-9 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-600 transition hover:border-slate-300 hover:text-ink-950 disabled:opacity-50"
            >
              <RefreshCw size={14} className={loading ? 'animate-spin' : ''} />
            </button>
          </div>
        </div>

        {/* Submissions List */}
        <div className="p-5">
          {loading && <ListSkeleton rows={4} />}

          {!loading && filteredItems.length === 0 && (
            <div className="py-12">
              <EmptyState
                icon={CheckCircle2}
                title={searchQuery ? 'No matching submissions found' : 'Grading queue is clear'}
                description={
                  searchQuery
                    ? 'Try adjusting your search keywords or active filter.'
                    : 'There are no pending submissions waiting for grading in your scope.'
                }
              />
            </div>
          )}

          {!loading && filteredItems.length > 0 && (
            <div className="space-y-4">
              {filteredItems.map((item) => {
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
                          {item.assessment_title || item.assessment?.title || 'Assessment Submission'}
                        </span>
                        <span className="text-slate-300">·</span>
                        <span className="flex items-center gap-1.5 text-xs text-slate-600">
                          <User size={13} className="text-slate-400" />
                          <span className="font-semibold text-slate-800">{item.student?.name || 'Student'}</span>
                          {item.student?.email && <span className="text-slate-400">({item.student.email})</span>}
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
                          <Pill tone="mint">
                            Max: {item.max_mark} pts
                          </Pill>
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
                            Question Prompt {item.question_title ? `· ${item.question_title}` : ''}
                          </p>
                          <p className="mt-1 text-sm font-medium leading-relaxed text-ink-950">
                            {item.prompt || item.question_title || 'Question prompt not provided in payload.'}
                          </p>
                        </div>

                        {/* Student Answer */}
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
                                    <span>Status: <strong className="text-white">{item.execution_result.status || 'executed'}</strong></span>
                                    <span>·</span>
                                    <span>Passed: <strong className="text-emerald-400">{item.execution_result.tests_passed ?? 0}</strong> / {item.execution_result.tests_total ?? 0} tests</span>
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
                          <div className="flex items-center gap-2 text-xs text-slate-500">
                            <span>Status:</span>
                            <Pill tone="amber">{item.grading_status || 'review_required'}</Pill>
                          </div>

                          <div className="flex items-center gap-2">
                            {/* On-demand AI request button if eligible and no proposal exists */}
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
