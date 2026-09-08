import { Award, CheckCircle2, MessageSquareText, Plus, TrendingUp } from 'lucide-react'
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

function normalizeResult(attempt) {
  const impacts = Array.isArray(attempt?.topic_scores)
    ? attempt.topic_scores
    : (attempt?.impacts || attempt?.topics || [])
  const percentage = attempt?.percentage == null || attempt?.percentage === '' ? null : Number(attempt.percentage)
  const questions = Array.isArray(attempt?.questions) ? attempt.questions : []

  return {
    id: attempt.id || attempt.attempt_id,
    assessmentId: attempt.assessment_id || attempt.assessment?.id,
    title: attempt.assessment?.title || attempt.assessment_title || 'Result',
    type: String(attempt.assessment?.type || attempt.type || 'assessment').replaceAll('_', ' '),
    score: attempt.score,
    totalMarks: attempt.total_marks || attempt.assessment?.total_marks || null,
    percentage: Number.isFinite(percentage) ? percentage : null,
    status: String(attempt.state || attempt.status || 'submitted').replaceAll('_', ' '),
    source: attempt.source || 'Released by your instructor',
    releasedAt: attempt.released_at || attempt.submitted_at || '',
    feedback: attempt.feedback || attempt.instructor_feedback || '',
    masteryChange: attempt.mastery_change || attempt.masteryChange || 'No topic evidence yet',
    evidence: attempt.evidence
      ?? (attempt.evidence_count != null ? `${attempt.evidence_count} record${Number(attempt.evidence_count) === 1 ? '' : 's'}` : '0 records'),
    impacts: Array.isArray(impacts) ? impacts : [],
    questions,
  }
}

export default function Results({ onNavigate, pageParams }) {
  const [results, setResults] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [selectedId, setSelectedId] = useState('')
  const [planBusy, setPlanBusy] = useState(false)
  const [planMessage, setPlanMessage] = useState('')

  const reload = useCallback(() => {
    setError('')
    setLoading((current) => current || true)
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

  const addWeakTopicsToPlan = async () => {
    if (!weakTopics.length) {
      onNavigate('mastery')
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

  return (
    <div className="animate-in">
      <PageIntro
        eyebrow="Instructor-reviewed result"
        title="Results"
        description="Released grades, feedback, and topic impact. Only published results from your instructor appear here."
      />
      <CollectionBanner error={error} onRetry={reload} />
      {loading && !results.length && <ListSkeleton rows={4} />}
      {!loading && !results.length && !error && (
        <Panel>
          <EmptyState icon={Award} title="No released results yet" description="When an instructor releases a quiz, exam, or assignment result, you will see its score, feedback, and topic impact here." />
        </Panel>
      )}
      {!!results.length && (
        <Panel className="mb-6">
          <SectionHeader title="Released assessments" subtitle={`${results.length} result${results.length === 1 ? '' : 's'}`} />
          <div className="divide-y divide-slate-100 px-5 pb-3 pt-2 sm:px-6">
            {results.map((item) => {
              const active = String(item.id) === String(result?.id)
              return (
                <button
                  key={item.id}
                  type="button"
                  onClick={() => { setSelectedId(item.id); setPlanMessage('') }}
                  className={`flex w-full items-center justify-between gap-4 py-4 text-left transition ${active ? '' : 'opacity-80 hover:opacity-100'}`}
                >
                  <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                      <h3 className="truncate text-sm font-bold text-ink-950">{item.title}</h3>
                      <Pill tone={active ? 'mint' : 'slate'}>{item.type}</Pill>
                    </div>
                    <p className="mt-1 text-xs text-slate-500">{formatReleasedAt(item.releasedAt) || 'Released'}</p>
                  </div>
                  <p className="shrink-0 text-sm font-black text-ink-950">{scoreLabel(item)}</p>
                </button>
              )
            })}
          </div>
        </Panel>
      )}
      {result && (
        <>
          <div className="mb-6 overflow-hidden rounded-2xl bg-ink-900 p-6 text-white shadow-xl soft-grid sm:p-7">
            <div className="grid gap-6 sm:grid-cols-[220px_1fr] sm:items-center">
              <div className="sm:border-r sm:border-white/10">
                <p className="text-[10px] font-bold uppercase text-slate-400">Final score</p>
                <p className="mt-1 text-5xl font-black">{scoreLabel(result)}</p>
                <p className="mt-2 text-sm font-bold text-mint-400">{result.status || ''}</p>
              </div>
              <div>
                <h2 className="text-lg font-bold">{result.title}</h2>
                <p className="mt-2 text-xs text-slate-400">{result.source}</p>
                {result.releasedAt && <p className="mt-3 text-[10px] text-slate-500">{formatReleasedAt(result.releasedAt)}</p>}
              </div>
            </div>
          </div>
          <div className="grid gap-6 xl:grid-cols-[1.25fr_.75fr]">
            <Panel>
              <SectionHeader title="Topic mastery impact" subtitle="Score from this released attempt" />
              <div className="space-y-5 p-5 sm:p-6">
                {!impacts.length && <p className="text-sm text-slate-500">No topic breakdown yet.</p>}
                {impacts.map((item) => {
                  const value = Number(item.percentage ?? item.score)
                  return (
                    <div key={item.topic_id || item.name || item.topic_name}>
                      <div className="mb-2 flex justify-between text-xs">
                        <span className="font-bold text-slate-700">{item.name || item.topic_name}</span>
                        <span className="font-black text-ink-950">{Number.isFinite(value) ? `${value}%` : '—'}</span>
                      </div>
                      <ProgressBar value={Number.isFinite(value) ? value : 0} color={value < WEAK_TOPIC_THRESHOLD ? 'bg-rose-500' : 'bg-mint-500'} />
                      {item.current_mastery != null && (
                        <p className="mt-1 text-[10px] font-semibold text-slate-400">Current mastery {item.current_mastery}%</p>
                      )}
                    </div>
                  )
                })}
              </div>
            </Panel>
            <Panel>
              <SectionHeader title="Instructor feedback" subtitle="Released with this result" />
              <div className="p-5 sm:p-6">
                <div className="flex gap-3 rounded-xl bg-slate-50 p-4">
                  <MessageSquareText size={18} className="shrink-0 text-mint-500" />
                  <p className="text-xs leading-6 text-slate-600">{result.feedback || 'No feedback released yet.'}</p>
                </div>
                <button
                  type="button"
                  disabled={planBusy}
                  onClick={addWeakTopicsToPlan}
                  className={`mt-4 flex w-full items-center justify-center gap-2 rounded-xl px-4 py-3 text-xs font-bold disabled:opacity-50 ${planMessage ? 'bg-emerald-50 text-emerald-700' : 'bg-ink-900 text-white'}`}
                >
                  {planBusy ? 'Adding…' : planMessage ? <><CheckCircle2 size={15} />{planMessage}</> : weakTopics.length ? <><Plus size={15} />Add weak topic{weakTopics.length === 1 ? '' : 's'} to plan</> : 'Open mastery map'}
                </button>
                {planMessage && (
                  <button type="button" onClick={() => onNavigate('dashboard')} className="mt-2 w-full text-center text-[10px] font-bold text-mint-500">
                    Open today’s plan
                  </button>
                )}
              </div>
            </Panel>
          </div>
          {!!result.questions.length && (
            <Panel className="mt-6">
              <SectionHeader title="Question breakdown" subtitle="Marks released with this result" />
              <div className="divide-y divide-slate-100 px-5 pb-4 pt-2 sm:px-6">
                {result.questions.map((question, index) => (
                  <div key={question.id || index} className="py-4">
                    <div className="flex items-start justify-between gap-3">
                      <p className="text-sm font-bold text-ink-950">{question.prompt || `Question ${index + 1}`}</p>
                      <p className="shrink-0 text-xs font-black text-ink-950">
                        {question.marks_awarded ?? '—'}{question.max_marks != null ? ` / ${question.max_marks}` : ''}
                      </p>
                    </div>
                    {question.feedback && <p className="mt-2 text-xs leading-5 text-slate-500">{question.feedback}</p>}
                  </div>
                ))}
              </div>
            </Panel>
          )}
          <div className="mt-6 grid gap-4 sm:grid-cols-3">
            {[[Award, 'Result status', result.status || '—'], [TrendingUp, 'Mastery change', result.masteryChange || 'No topic evidence yet'], [CheckCircle2, 'Evidence created', result.evidence ?? '0 records']].map(([Icon, label, value]) => (
              <div key={label} className="flex items-center gap-4 rounded-2xl border border-slate-200 bg-white p-5">
                <div className="grid h-10 w-10 place-items-center rounded-xl bg-teal-50 text-teal-600"><Icon size={18} /></div>
                <div>
                  <p className="text-[10px] text-slate-400">{label}</p>
                  <p className="mt-1 text-xs font-bold text-ink-950">{value}</p>
                </div>
              </div>
            ))}
          </div>
        </>
      )}
    </div>
  )
}
