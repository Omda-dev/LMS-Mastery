import {
  Award,
  Calendar,
  CheckCircle2,
  ChevronDown,
  ChevronRight,
  ChevronUp,
  Clock,
  Layers,
  MessageSquareText,
  Plus,
  ShieldCheck,
  TrendingUp,
} from 'lucide-react'
import { useCallback, useEffect, useMemo, useState } from 'react'
import { listStudentResults } from '../api/assessmentCore'
import { addRevisionPlanTopic } from '../api/portal'
import { CollectionBanner, EmptyState, ListSkeleton, PageIntro, Panel, Pill, ProgressBar, SectionHeader } from '../components/ui'

const WEAK_TOPIC_THRESHOLD = 70

function formatReleasedAt(value) {
  if (!value) return ''
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return String(value)
  return date.toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })
}

function scoreLabel(result) {
  if (result.percentage != null && result.percentage !== '') return `${result.percentage}%`
  if (result.score != null && result.totalMarks) return `${result.score} / ${result.totalMarks}`
  if (result.score != null) return String(result.score)
  return '—'
}

function formatAttemptMeta(attemptNumber, attemptLimit) {
  if (attemptNumber != null && attemptLimit != null && Number(attemptLimit) > 0) {
    return `Attempt ${attemptNumber} of ${attemptLimit}`
  }
  if (attemptNumber != null) {
    return `Attempt ${attemptNumber}`
  }
  return null
}

function formatStudentAnswer(val) {
  if (val == null) return null
  if (Array.isArray(val)) {
    if (val.length === 0) return null
    const nonNull = val.filter((item) => item != null && String(item).trim() !== '')
    if (nonNull.length === 0) return null
    if (val.length === 1) return String(val[0])
    return val.map((v) => String(v)).join(', ')
  }
  if (typeof val === 'object') {
    try {
      const s = JSON.stringify(val)
      return s === '{}' || s === '[]' ? null : s
    } catch {
      return String(val)
    }
  }
  const s = String(val)
  return s.trim() === '' ? null : s
}

function normalizeResult(attempt) {
  const impacts = Array.isArray(attempt?.topic_scores)
    ? attempt.topic_scores
    : (attempt?.impacts || attempt?.topics || [])
  const percentage = attempt?.percentage == null || attempt?.percentage === '' ? null : Number(attempt.percentage)
  const answersMap = new Map(
    (attempt?.answers || []).map((a) => [String(a.id), a])
  )
  const questions = (Array.isArray(attempt?.questions) ? attempt.questions : []).map((q) => {
    const matched = answersMap.get(String(q.id))
    const studentAnswer = q.student_answer ?? matched?.answer ?? null
    return {
      ...q,
      student_answer: studentAnswer,
      studentAnswer,
    }
  })
  const attemptNumber = attempt?.attempt_number ?? attempt?.attemptNumber ?? null
  const attemptLimit = attempt?.attempt_limit ?? attempt?.attemptLimit ?? attempt?.assessment?.attempt_limit ?? attempt?.assessment?.max_attempts ?? null

  return {
    id: attempt?.id || attempt?.attempt_id,
    assessmentId: attempt?.assessment_id || attempt?.assessment?.id,
    title: attempt?.assessment?.title || attempt?.assessment_title || 'Result',
    type: String(attempt?.assessment?.type || attempt?.type || 'assessment').replaceAll('_', ' '),
    score: attempt?.score,
    totalMarks: attempt?.total_marks || attempt?.assessment?.total_marks || null,
    percentage: Number.isFinite(percentage) ? percentage : null,
    status: String(attempt?.state || attempt?.status || 'submitted').replaceAll('_', ' '),
    source: attempt?.source || 'Released by your instructor',
    releasedAt: attempt?.released_at || attempt?.submitted_at || '',
    feedback: attempt?.feedback || attempt?.instructor_feedback || '',
    masteryChange: attempt?.mastery_change || attempt?.masteryChange || 'No topic evidence yet',
    evidence: attempt?.evidence
      ?? (attempt?.evidence_count != null ? `${attempt.evidence_count} record${Number(attempt.evidence_count) === 1 ? '' : 's'}` : '0 records'),
    impacts: Array.isArray(impacts) ? impacts : [],
    questions,
    attemptNumber,
    attemptLimit,
    attemptMeta: formatAttemptMeta(attemptNumber, attemptLimit),
  }
}

export default function Results({ onNavigate, pageParams }) {
  const [results, setResults] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [selectedId, setSelectedId] = useState('')
  const [planBusy, setPlanBusy] = useState(false)
  const [planMessage, setPlanMessage] = useState('')
  const [collapsedQuestions, setCollapsedQuestions] = useState({})

  const reload = useCallback(() => {
    setError('')
    setLoading(true)
    listStudentResults()
      .then((items) => setResults((Array.isArray(items) ? items : []).map(normalizeResult)))
      .catch((failure) => setError(failure.message || 'Unable to load results.'))
      .finally(() => setLoading(false))
  }, [])

  useEffect(() => {
    reload()
  }, [reload])

  useEffect(() => {
    const target = pageParams?.assessmentId || pageParams?.assessment_id || pageParams?.attemptId || pageParams?.id
    if (!target || !results.length) return
    const match = results.find((item) => String(item.assessmentId) === String(target) || String(item.id) === String(target))
    if (match) setSelectedId(match.id)
  }, [pageParams, results])

  const result = results.find((item) => String(item.id) === String(selectedId)) || results[0]
  const impacts = result?.impacts || []
  const weakTopics = useMemo(
    () => impacts.filter((item) => Number(item.percentage ?? item.score) < WEAK_TOPIC_THRESHOLD && (item.topic_id || item.id)),
    [impacts],
  )

  const overviewStats = useMemo(() => {
    if (!results.length) return null
    const validScores = results.filter((item) => item.percentage != null && Number.isFinite(item.percentage))
    const avgScore = validScores.length
      ? Math.round(validScores.reduce((acc, curr) => acc + curr.percentage, 0) / validScores.length)
      : null
    return {
      total: results.length,
      avgScore: avgScore != null ? `${avgScore}%` : '—',
      latestTitle: results[0]?.title || 'Latest',
    }
  }, [results])

  const addWeakTopicsToPlan = async () => {
    if (!weakTopics.length) {
      onNavigate?.('mastery')
      return
    }
    setPlanBusy(true)
    setPlanMessage('')
    setError('')
    try {
      for (const topic of weakTopics) {
        await addRevisionPlanTopic(topic.topic_id || topic.id)
      }
      setPlanMessage(weakTopics.length === 1 ? 'Added to today’s plan.' : `${weakTopics.length} topics added to today’s plan.`)
    } catch (failure) {
      setError(failure.message || 'Unable to add topics to your plan.')
    } finally {
      setPlanBusy(false)
    }
  }

  const toggleQuestion = (qId) => {
    setCollapsedQuestions((prev) => ({
      ...prev,
      [qId]: !prev[qId],
    }))
  }

  return (
    <div className="animate-in space-y-6">
      <PageIntro
        eyebrow="Assessment Performance"
        title="Results"
        description="Released grades, feedback, and topic impact from your quizzes and exams. Only published assessment results appear here."
      />

      <CollectionBanner error={error} onRetry={reload} />

      {loading && !results.length && <ListSkeleton rows={4} />}

      {!loading && !results.length && !error && (
        <Panel>
          <EmptyState
            icon={Award}
            title="No released results yet"
            description="When an instructor releases a quiz or exam result, you will see your score, feedback, and topic impact here."
          />
        </Panel>
      )}

      {!!results.length && (
        <>
          {/* Summary / Overview area */}
          {overviewStats && (
            <div className="grid gap-4 sm:grid-cols-3">
              <div className="flex items-center gap-4 rounded-2xl border border-slate-200/80 bg-white p-5 shadow-[0_8px_30px_rgba(15,23,42,0.035)]">
                <div className="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-teal-50 text-teal-600">
                  <Award size={20} />
                </div>
                <div>
                  <p className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Total Assessments</p>
                  <p className="mt-0.5 text-2xl font-black text-ink-950">{overviewStats.total}</p>
                </div>
              </div>

              <div className="flex items-center gap-4 rounded-2xl border border-slate-200/80 bg-white p-5 shadow-[0_8px_30px_rgba(15,23,42,0.035)]">
                <div className="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-emerald-50 text-emerald-600">
                  <TrendingUp size={20} />
                </div>
                <div>
                  <p className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Average Score</p>
                  <p className="mt-0.5 text-2xl font-black text-ink-950">{overviewStats.avgScore}</p>
                </div>
              </div>

              <div className="flex items-center gap-4 rounded-2xl border border-slate-200/80 bg-white p-5 shadow-[0_8px_30px_rgba(15,23,42,0.035)]">
                <div className="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-blue-50 text-blue-600">
                  <Clock size={20} />
                </div>
                <div className="min-w-0">
                  <p className="text-[11px] font-bold uppercase tracking-wider text-slate-400">Latest Released</p>
                  <p className="mt-0.5 truncate text-sm font-bold text-ink-950">{overviewStats.latestTitle}</p>
                </div>
              </div>
            </div>
          )}

          {/* Master-Detail Layout */}
          <div className="grid gap-6 lg:grid-cols-[380px_1fr] items-start">
            {/* Left: Released Results List */}
            <Panel className="overflow-hidden">
              <SectionHeader
                title="Released Results"
                subtitle={`${results.length} assessment${results.length === 1 ? '' : 's'}`}
              />
              <div className="divide-y divide-slate-100 p-3 sm:p-4">
                {results.map((item) => {
                  const active = String(item.id) === String(result?.id)
                  return (
                    <button
                      key={item.id}
                      type="button"
                      onClick={() => {
                        setSelectedId(item.id)
                        setPlanMessage('')
                      }}
                      className={`group relative flex w-full flex-col gap-2 rounded-xl p-3.5 text-left transition ${
                        active
                          ? 'bg-mint-50/50 ring-1 ring-mint-400/80 shadow-xs'
                          : 'hover:bg-slate-50 opacity-90 hover:opacity-100'
                      }`}
                    >
                      <div className="flex items-start justify-between gap-2">
                        <div className="min-w-0 flex-1">
                          <h3 className={`truncate text-sm font-bold ${active ? 'text-teal-950' : 'text-ink-950'}`}>
                            {item.title}
                          </h3>
                          <div className="mt-1 flex flex-wrap items-center gap-1.5">
                            <Pill tone={active ? 'mint' : 'slate'}>{item.type}</Pill>
                            {item.attemptMeta && (
                              <span className="text-[10px] font-semibold text-slate-500">
                                {item.attemptMeta}
                              </span>
                            )}
                          </div>
                        </div>
                        <div className="text-right shrink-0">
                          <p className="text-sm font-black text-ink-950">{scoreLabel(item)}</p>
                          <span className="inline-block mt-0.5 text-[10px] font-semibold uppercase text-slate-400">
                            {item.status}
                          </span>
                        </div>
                      </div>

                      <div className="flex items-center justify-between pt-1 text-[11px] text-slate-400">
                        <span className="inline-flex items-center gap-1">
                          <Clock size={12} />
                          {formatReleasedAt(item.releasedAt) || 'Released'}
                        </span>
                        <ChevronRight
                          size={14}
                          className={`transition ${active ? 'text-teal-700 translate-x-0.5' : 'text-slate-300 group-hover:text-slate-500'}`}
                        />
                      </div>
                    </button>
                  )
                })}
              </div>
            </Panel>

            {/* Right: Selected Result Detail */}
            {result && (
              <div className="space-y-6">
                {/* [Result Header / Score Summary] */}
                <div className="overflow-hidden rounded-2xl bg-ink-900 p-6 text-white shadow-xl soft-grid sm:p-7">
                  <div className="flex flex-wrap items-center justify-between gap-3 border-b border-white/10 pb-4">
                    <div className="flex flex-wrap items-center gap-2">
                      <Pill tone="mint">{result.type}</Pill>
                      {result.attemptMeta && (
                        <span className="rounded-full bg-white/10 px-2.5 py-0.5 text-[10px] font-bold text-slate-200">
                          {result.attemptMeta}
                        </span>
                      )}
                    </div>
                    {result.releasedAt && (
                      <span className="inline-flex items-center gap-1.5 text-xs text-slate-400">
                        <Calendar size={13} />
                        {formatReleasedAt(result.releasedAt)}
                      </span>
                    )}
                  </div>

                  <div className="mt-5 grid gap-6 sm:grid-cols-[1fr_200px] sm:items-center">
                    <div>
                      <h2 className="text-xl font-bold sm:text-2xl text-white">{result.title}</h2>
                      <p className="mt-1 text-xs text-slate-400">{result.source}</p>
                    </div>

                    <div className="flex flex-col items-start sm:items-end justify-center rounded-xl bg-white/5 p-4 sm:border-l sm:border-white/10 sm:bg-transparent sm:p-0">
                      <p className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Final score</p>
                      <p className="text-4xl sm:text-5xl font-black text-white">{scoreLabel(result)}</p>
                      {result.score != null && result.totalMarks && (
                        <p className="mt-0.5 text-xs text-slate-400">
                          {result.score} / {result.totalMarks} marks
                        </p>
                      )}
                      <span className="mt-1 inline-block text-xs font-bold capitalize text-mint-400">
                        {result.status}
                      </span>
                    </div>
                  </div>
                </div>

                {/* [Result Overview] (Status | Grading Source | Mastery Change | Evidence) */}
                <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                  <div className="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs">
                    <div className="flex items-center gap-2 text-slate-400">
                      <Award size={15} />
                      <span className="text-[10px] font-bold uppercase tracking-wider">Status</span>
                    </div>
                    <p className="mt-2 text-sm font-bold capitalize text-ink-950">{result.status || '—'}</p>
                  </div>

                  <div className="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs">
                    <div className="flex items-center gap-2 text-slate-400">
                      <ShieldCheck size={15} />
                      <span className="text-[10px] font-bold uppercase tracking-wider">Grading Source</span>
                    </div>
                    <p className="mt-2 truncate text-sm font-bold text-ink-950">{result.source || 'Standard'}</p>
                  </div>

                  <div className="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs">
                    <div className="flex items-center gap-2 text-slate-400">
                      <TrendingUp size={15} />
                      <span className="text-[10px] font-bold uppercase tracking-wider">Mastery Change</span>
                    </div>
                    <p className="mt-2 truncate text-sm font-bold text-ink-950">
                      {result.masteryChange || 'No evidence'}
                    </p>
                  </div>

                  <div className="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs">
                    <div className="flex items-center gap-2 text-slate-400">
                      <Layers size={15} />
                      <span className="text-[10px] font-bold uppercase tracking-wider">Evidence</span>
                    </div>
                    <p className="mt-2 text-sm font-bold text-ink-950">{result.evidence ?? '0 records'}</p>
                  </div>
                </div>

                {/* Grid for Topic Performance & Instructor Feedback */}
                <div className="grid gap-6 xl:grid-cols-[1.25fr_.75fr]">
                  {/* [Topic Performance] */}
                  <Panel>
                    <SectionHeader
                      title="Topic Performance"
                      subtitle="Score from this attempt and impact on syllabus mastery"
                    />
                    <div className="space-y-5 p-5 sm:p-6">
                      {!impacts.length && (
                        <p className="text-sm text-slate-500">No topic breakdown for this assessment.</p>
                      )}
                      {impacts.map((item) => {
                        const value = Number(item.percentage ?? item.score)
                        const isWeak = value < WEAK_TOPIC_THRESHOLD
                        return (
                          <div
                            key={item.topic_id || item.name || item.topic_name}
                            className="rounded-xl border border-slate-100 bg-slate-50/50 p-3.5"
                          >
                            <div className="mb-2 flex items-center justify-between gap-2 text-xs">
                              <span className="font-bold text-slate-800">
                                {item.name || item.topic_name}
                              </span>
                              <div className="flex items-center gap-2 shrink-0">
                                <Pill tone={isWeak ? 'rose' : 'mint'}>
                                  {isWeak ? 'Needs Practice' : 'Proficient'}
                                </Pill>
                                <span className="font-black text-ink-950">
                                  {Number.isFinite(value) ? `${value}%` : '—'}
                                </span>
                              </div>
                            </div>
                            <ProgressBar
                              value={Number.isFinite(value) ? value : 0}
                              color={isWeak ? 'bg-rose-500' : 'bg-mint-500'}
                            />
                            {item.current_mastery != null && (
                              <p className="mt-2 text-[11px] font-medium text-slate-500">
                                Current overall mastery: {item.current_mastery}%
                              </p>
                            )}
                          </div>
                        )
                      })}
                    </div>
                  </Panel>

                  {/* [Instructor Feedback] */}
                  <Panel>
                    <SectionHeader title="Instructor Feedback" subtitle="Comments released with this result" />
                    <div className="p-5 sm:p-6 flex flex-col justify-between h-[calc(100%-80px)]">
                      <div className="flex gap-3 rounded-xl border border-slate-100 bg-slate-50 p-4">
                        <MessageSquareText size={18} className="shrink-0 text-mint-500 mt-0.5" />
                        <p className="text-xs leading-6 text-slate-700 whitespace-pre-line">
                          {result.feedback || 'No written instructor feedback was released for this assessment.'}
                        </p>
                      </div>

                      <div className="mt-5 pt-4 border-t border-slate-100">
                        <button
                          type="button"
                          disabled={planBusy}
                          onClick={addWeakTopicsToPlan}
                          className={`flex w-full items-center justify-center gap-2 rounded-xl px-4 py-3 text-xs font-bold transition disabled:opacity-50 ${
                            planMessage
                              ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                              : 'bg-ink-900 text-white hover:bg-ink-800'
                          }`}
                        >
                          {planBusy ? (
                            'Adding…'
                          ) : planMessage ? (
                            <>
                              <CheckCircle2 size={15} />
                              {planMessage}
                            </>
                          ) : weakTopics.length ? (
                            <>
                              <Plus size={15} />
                              Add weak topic{weakTopics.length === 1 ? '' : 's'} to plan
                            </>
                          ) : (
                            'Open mastery map'
                          )}
                        </button>
                        {planMessage && (
                          <button
                            type="button"
                            onClick={() => onNavigate?.('dashboard')}
                            className="mt-2 w-full text-center text-xs font-bold text-mint-500 hover:text-mint-600 transition"
                          >
                            Open today’s plan
                          </button>
                        )}
                      </div>
                    </div>
                  </Panel>
                </div>

                {/* [Question Breakdown] */}
                {!!result.questions.length && (
                  <Panel>
                    <SectionHeader
                      title="Question Breakdown"
                      subtitle={`${result.questions.length} question${result.questions.length === 1 ? '' : 's'} · Marks and feedback`}
                    />
                    <div className="divide-y divide-slate-100 px-5 pb-4 pt-2 sm:px-6">
                      {result.questions.map((question, index) => {
                        const qId = question.id || index
                        const isCollapsed = collapsedQuestions[qId]
                        const answerText = formatStudentAnswer(question.studentAnswer ?? question.student_answer)
                        return (
                          <div key={qId} className="py-4">
                            <div
                              onClick={() => toggleQuestion(qId)}
                              className="flex cursor-pointer items-start justify-between gap-3 select-none"
                            >
                              <div className="min-w-0 flex-1">
                                <div className="flex items-center gap-2">
                                  <span className="text-xs font-bold uppercase text-slate-400">
                                    Question {index + 1}
                                  </span>
                                  {question.grading_source && (
                                    <Pill tone="slate">{question.grading_source}</Pill>
                                  )}
                                </div>
                                <p className="mt-1 text-sm font-bold text-ink-950">
                                  {question.prompt || `Question ${index + 1}`}
                                </p>
                              </div>

                              <div className="flex items-center gap-3 shrink-0">
                                <span className="text-sm font-black text-ink-950">
                                  {question.marks_awarded ?? '—'}
                                  {question.max_marks != null ? ` / ${question.max_marks}` : ''}
                                </span>
                                <button
                                  type="button"
                                  onClick={(e) => {
                                    e.stopPropagation()
                                    toggleQuestion(qId)
                                  }}
                                  aria-label={isCollapsed ? 'Expand question' : 'Collapse question'}
                                  className="text-slate-400 hover:text-slate-600"
                                >
                                  {isCollapsed ? <ChevronDown size={16} /> : <ChevronUp size={16} />}
                                </button>
                              </div>
                            </div>

                            {!isCollapsed && (
                              <div className="mt-4 space-y-3 rounded-xl border border-slate-100 bg-slate-50/50 p-4">
                                <div>
                                  <div className="text-[11px] font-bold uppercase tracking-wider text-slate-400">
                                    Your Answer
                                  </div>
                                  <div className="mt-1.5">
                                    {answerText ? (
                                      <div className="rounded-lg border border-slate-200/80 bg-white p-3 text-xs font-medium text-ink-950 whitespace-pre-wrap font-mono sm:font-sans">
                                        {answerText}
                                      </div>
                                    ) : (
                                      <p className="text-xs italic text-slate-400">
                                        No answer submitted
                                      </p>
                                    )}
                                  </div>
                                </div>

                                <div className="flex flex-wrap items-center justify-between gap-2 border-y border-slate-200/60 py-2.5 text-xs">
                                  <div className="flex items-center gap-1.5">
                                    <span className="font-bold text-slate-500">Score:</span>
                                    <span className="font-black text-ink-950">
                                      {question.marks_awarded ?? '—'}
                                      {question.max_marks != null ? ` / ${question.max_marks}` : ''}
                                    </span>
                                  </div>
                                  {question.grading_source && (
                                    <div className="flex items-center gap-1.5 text-slate-500">
                                      <span className="font-bold">Grading Source:</span>
                                      <Pill tone="slate">{question.grading_source}</Pill>
                                    </div>
                                  )}
                                </div>

                                <div>
                                  <div className="text-[11px] font-bold uppercase tracking-wider text-slate-400">
                                    Grading Feedback
                                  </div>
                                  <div className="mt-1.5">
                                    {question.feedback ? (
                                      <p className="text-xs leading-5 text-slate-700 whitespace-pre-line">
                                        {question.feedback}
                                      </p>
                                    ) : (
                                      <p className="text-xs italic text-slate-400">
                                        No specific written remarks recorded for this question.
                                      </p>
                                    )}
                                  </div>
                                </div>
                              </div>
                            )}
                          </div>
                        )
                      })}
                    </div>
                  </Panel>
                )}
              </div>
            )}
          </div>
        </>
      )}
    </div>
  )
}
