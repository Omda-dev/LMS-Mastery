import { Activity, BarChart3, BookCheck, ChevronRight, Info, Target } from 'lucide-react'
import { useEffect, useMemo, useState } from 'react'
import { getMasteryExplanation, listStudentMastery } from '../api/assessmentCore'
import { addRevisionPlanTopic } from '../api/portal'
import { EmptyState, ListSkeleton, Modal, PageIntro, Panel, Pill, ProgressBar, SectionHeader, Sparkline, StatCard, StatGridSkeleton } from '../components/ui'
import { BAND_FILTERS, bandFromScore, confidenceLabel, formatRelativeDay, MASTERY_BAND, masteryBand, sortByWeakest } from '../domain/mastery'

const NEEDS_WORK_BANDS = [MASTERY_BAND.WEAK, MASTERY_BAND.DEVELOPING, MASTERY_BAND.INSUFFICIENT_DATA]

function normalizeTopic(item) {
  const score = Number(item.score ?? item.mastery ?? item.percentage ?? 0)
  const rawBand = item.band ?? item.mastery_band
  return {
    // The API row id is the mastery-score record; downstream calls (explanation,
    // practice) all key off the topic, so prefer the topic id.
    id: item.topic_id || item.topic?.id || item.id,
    name: item.name || item.topic_name || item.topic?.name || 'Topic',
    score,
    band: rawBand ? String(rawBand).trim().toLowerCase().replace(/\s+/g, '_') : bandFromScore(score),
    evidence: item.evidence ?? item.evidence_count ?? item.evidence_volume ?? 0,
    confidence: item.confidence ?? item.confidence_level ?? null,
    calculatedAt: item.calculated_at ?? item.calculatedAt ?? null,
    trend: Array.isArray(item.trend) ? item.trend : [],
    delta: item.delta ?? null,
  }
}

function DeltaBadge({ delta }) {
  if (delta == null || Math.round(delta) === 0) return null
  const up = delta > 0
  return (
    <span className={`text-[10px] font-black ${up ? 'text-emerald-600' : 'text-rose-600'}`}>
      {up ? '▲' : '▼'} {Math.abs(Math.round(delta))}
    </span>
  )
}

// raw_score may be stored as a 0..1 fraction or a 0..100 percentage.
function scorePercent(rawScore) {
  const value = Number(rawScore) || 0
  return Math.min(100, Math.max(0, Math.round(value > 1 ? value : value * 100)))
}

export default function Mastery({ onNavigate }) {
  const [masteryTopics, setMasteryTopics] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [selected, setSelected] = useState(null)
  const [explanation, setExplanation] = useState(null)
  const [filter, setFilter] = useState('all')
  const [planBusyId, setPlanBusyId] = useState('')
  const [planFeedback, setPlanFeedback] = useState({})

  useEffect(() => {
    listStudentMastery()
      .then((items) => setMasteryTopics((Array.isArray(items) ? items : []).map(normalizeTopic)))
      .catch((failure) => setError(failure.message))
      .finally(() => setLoading(false))
  }, [])

  const addToPlan = async (topic) => {
    setPlanBusyId(topic.id)
    setError('')
    try {
      const result = await addRevisionPlanTopic(topic.id)
      setPlanFeedback((current) => ({ ...current, [topic.id]: result?.message || 'Added to your revision plan' }))
    } catch (failure) {
      setError(failure.message || 'Unable to add this topic to your plan.')
    } finally {
      setPlanBusyId('')
    }
  }

  const openExplain = async (topic) => {
    setSelected(topic)
    setExplanation({ loading: true })
    try {
      const data = await getMasteryExplanation(topic.id)
      setExplanation({ loading: false, data })
    } catch (failure) {
      setExplanation({ loading: false, error: failure.message })
    }
  }

  const strong = masteryTopics.filter((topic) => topic.band === MASTERY_BAND.STRONG).length
  const weak = masteryTopics.filter((topic) => topic.band === MASTERY_BAND.WEAK).length
  const evidence = masteryTopics.reduce((sum, topic) => sum + Number(topic.evidence || 0), 0)
  const overall = masteryTopics.length ? Math.round(masteryTopics.reduce((sum, topic) => sum + Number(topic.score || 0), 0) / masteryTopics.length) : 0

  const visibleTopics = useMemo(() => {
    const ordered = sortByWeakest(masteryTopics)
    return filter === 'all' ? ordered : ordered.filter((topic) => topic.band === filter)
  }, [masteryTopics, filter])

  return (
    <div className="animate-in">
      <PageIntro eyebrow="Transparent, deterministic evidence" title="Your Mastery Map" description="See the official band, confidence, and evidence behind every score." />
      {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}
      {loading ? <StatGridSkeleton className="mb-6" /> : <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard icon={Target} label="Overall mastery" value={`${overall}%`} hint={loading ? 'Loading' : 'From database'} />
        <StatCard icon={BookCheck} label="Strong topics" value={String(strong)} hint="From your scores" tone="violet" />
        <StatCard icon={Activity} label="Weak topics" value={String(weak)} hint="Need practice" tone="amber" />
        <StatCard icon={BarChart3} label="Evidence" value={String(evidence)} hint="Answered items" tone="blue" />
      </div>}
      <Panel>
        <SectionHeader title="Topic evidence" subtitle="Scores update from completed and released evidence only" />
        {loading ? <ListSkeleton rows={4} /> : !masteryTopics.length ? (
          <EmptyState
            icon={Target}
            title="No mastery evidence yet"
            description="Topic scores will appear after released assessment or checked practice evidence is recorded."
            action={<button onClick={() => onNavigate('assessments')} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white">View assessments</button>}
          />
        ) : (
          <>
            <div className="flex flex-wrap gap-2 px-5 pt-4 sm:px-6">
              {BAND_FILTERS.map((option) => (
                <button
                  key={option.id}
                  onClick={() => setFilter(option.id)}
                  className={`rounded-full px-3 py-1 text-[10px] font-bold transition ${filter === option.id ? 'bg-ink-900 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'}`}
                >
                  {option.label}
                </button>
              ))}
            </div>
            {!visibleTopics.length ? (
              <p className="px-5 py-8 text-center text-sm text-slate-500 sm:px-6">No topics in this band.</p>
            ) : (
              <div className="divide-y divide-slate-100 px-5 pb-3 pt-2 sm:px-6">
                {visibleTopics.map((topic) => {
                  const meta = masteryBand(topic.band)
                  const updated = formatRelativeDay(topic.calculatedAt)
                  const needsWork = NEEDS_WORK_BANDS.includes(topic.band)
                  return (
                    <div key={topic.id || topic.name} className="py-5">
                      <div className="grid gap-4 sm:grid-cols-[1fr_auto_80px_minmax(130px,220px)_auto] sm:items-center">
                        <div>
                          <p className="text-xs font-bold text-ink-950">{topic.name}</p>
                          <p className="mt-1 text-[10px] text-slate-500">
                            {topic.evidence} evidence items · {confidenceLabel(topic.confidence)} confidence{updated ? ` · updated ${updated}` : ''}
                          </p>
                        </div>
                        <Pill tone={meta.tone}>{meta.label}</Pill>
                        <div className="sm:text-right">
                          <p className="text-xl font-black leading-none text-ink-950">{topic.score}%</p>
                          <DeltaBadge delta={topic.delta} />
                        </div>
                        <ProgressBar value={topic.score} color={meta.bar} />
                        <button onClick={() => openExplain(topic)} className="flex items-center justify-center gap-1 rounded-xl border border-slate-200 px-3 py-2 text-[10px] font-bold text-slate-600 hover:border-mint-400">Explain score <ChevronRight size={12} /></button>
                      </div>
                      {needsWork && (
                        <div className="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px] font-bold">
                          <button onClick={() => onNavigate('practice', { topic_id: topic.id })} className="text-teal-700 hover:underline">Practise this topic</button>
                          <button disabled={planBusyId === topic.id} onClick={() => addToPlan(topic)} className="text-teal-700 hover:underline disabled:opacity-50">
                            {planBusyId === topic.id ? 'Adding…' : 'Add to revision plan'}
                          </button>
                          {planFeedback[topic.id] && <span className="font-semibold text-emerald-600">{planFeedback[topic.id]}</span>}
                        </div>
                      )}
                    </div>
                  )
                })}
              </div>
            )}
          </>
        )}
      </Panel>
      {selected && (
        <Modal title={`Why is ${selected.name} ${selected.score}%?`} onClose={() => setSelected(null)}>
          <div className="space-y-5">
            <Pill tone={masteryBand(selected.band).tone}>{masteryBand(selected.band).label}</Pill>

            {selected.trend.length >= 2 && (
              <div className="rounded-xl bg-slate-50 p-4">
                <div className="flex items-center justify-between">
                  <span className="text-xs font-semibold text-slate-500">Score trend</span>
                  <DeltaBadge delta={selected.delta} />
                </div>
                <div className="mt-2"><Sparkline values={selected.trend.map((point) => point.score)} color={masteryBand(selected.band).stroke} /></div>
                <p className="mt-1 text-[10px] text-slate-400">Tracking since {formatRelativeDay(selected.trend[0].captured_at) || 'recently'}</p>
              </div>
            )}

            <div className="space-y-3">
              <Evidence label="Evidence volume" value={`${selected.evidence} released answers`} />
              <Evidence label="Confidence level" value={confidenceLabel(selected.confidence)} />
              {explanation?.data?.summary && <Evidence label="How it was calculated" value={explanation.data.summary} />}
            </div>

            <div>
              <p className="mb-2 text-xs font-bold text-slate-600">Contributing answers</p>
              {explanation?.loading ? (
                <p className="rounded-xl bg-slate-50 p-4 text-xs text-slate-500">Loading evidence…</p>
              ) : explanation?.error ? (
                <p className="rounded-xl bg-rose-50 p-4 text-xs font-semibold text-rose-700">{explanation.error}</p>
              ) : !(explanation?.data?.evidence?.length) ? (
                <p className="rounded-xl bg-slate-50 p-4 text-xs text-slate-500">No released answers have been recorded for this topic yet.</p>
              ) : (
                <div className="max-h-64 divide-y divide-slate-100 overflow-y-auto rounded-xl border border-slate-200">
                  {explanation.data.evidence.map((row) => (
                    <div key={row.id} className="flex items-center justify-between gap-3 px-3 py-2.5">
                      <div className="min-w-0">
                        <p className="truncate text-xs font-semibold text-ink-950">{row.assessment?.title || 'Practice answer'}</p>
                        <p className="text-[10px] text-slate-400">{formatRelativeDay(row.observed_at) || '—'}</p>
                      </div>
                      <span className="shrink-0 text-xs font-bold text-ink-950">{scorePercent(row.raw_score)}%</span>
                    </div>
                  ))}
                </div>
              )}
            </div>

            <div className="flex gap-3 rounded-xl bg-blue-50 p-4 text-blue-700">
              <Info size={18} className="shrink-0" />
              <p className="text-xs leading-5">This score comes from released quizzes and practice attempts. AI suggestions never modify the official mastery score.</p>
            </div>

            {selected.score < 70 && (
              <button onClick={() => { setSelected(null); onNavigate('practice', { topic_id: selected.id }) }} className="w-full rounded-xl bg-ink-900 px-4 py-3 text-xs font-bold text-white">
                Start targeted practice
              </button>
            )}
          </div>
        </Modal>
      )}
    </div>
  )
}

function Evidence({ label, value }) {
  return (
    <div className="flex items-center justify-between gap-3 rounded-xl bg-slate-50 p-4">
      <span className="text-xs font-semibold text-slate-500">{label}</span>
      <span className="text-right text-xs font-bold text-ink-950">{value}</span>
    </div>
  )
}
