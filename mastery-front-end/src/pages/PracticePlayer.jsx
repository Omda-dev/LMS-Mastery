import { ArrowLeft, ArrowRight, BookOpenCheck, CheckCircle2, Circle, RotateCcw, Save, Sparkles, Timer } from 'lucide-react'
import { useEffect, useMemo, useState } from 'react'

const formatDuration = (totalSeconds) => {
  const safe = Math.max(0, Math.floor(totalSeconds))
  const hours = Math.floor(safe / 3600)
  const minutes = Math.floor((safe % 3600) / 60)
  const seconds = safe % 60
  const pad = (value) => String(value).padStart(2, '0')
  return hours > 0 ? `${hours}:${pad(minutes)}:${pad(seconds)}` : `${pad(minutes)}:${pad(seconds)}`
}
import { practicePath, revealPracticeAnswer } from '../api/portal'
import { CollectionBanner, DetailSkeleton, EmptyState, PageIntro, Panel, Pill, ProgressBar } from '../components/ui'
import { useCollection } from '../hooks/useCollection'
import { readLearningProgress, savePracticeProgress } from '../domain/learningProgress'
import { useUser } from '../context/UserContext'

export default function PracticePlayer({ pageParams }) {
  const { profile } = useUser()
  const userKey = profile.email || profile.name || 'student'
  const topicId = pageParams?.topic_id || pageParams?.topicId || ''
  const planId = pageParams?.plan_id || pageParams?.planId || ''
  const groupId = pageParams?.group_id || pageParams?.groupId || ''
  const savedProgress = useMemo(() => readLearningProgress(userKey).practice, [userKey])
  const { items: practiceQuestions, loading, error, reload } = useCollection(practicePath(topicId, planId, groupId))
  const [current, setCurrent] = useState(savedProgress.current)
  const [answers, setAnswers] = useState(savedProgress.answers)
  const [revealed, setRevealed] = useState(savedProgress.revealed)
  // Integration-audit Step 5: the correct option index, fetched from the
  // server per question (never present in the list response any more) —
  // see PracticeQuestionController::reveal().
  const [correctAnswers, setCorrectAnswers] = useState(savedProgress.correctAnswers)
  const [explanations, setExplanations] = useState(savedProgress.explanations || {})
  const [revealing, setRevealing] = useState(false)
  const [startedAt, setStartedAt] = useState(savedProgress.startedAt)
  const [elapsed, setElapsed] = useState(0)
  const [saved, setSaved] = useState(true)
  const question = practiceQuestions[current]
  const answered = Object.keys(answers).length
  const correct = useMemo(() => Object.entries(revealed).filter(([id]) => (
    revealed[id] && answers[id] === correctAnswers[id]
  )).length, [answers, revealed, correctAnswers])

  useEffect(() => {
    savePracticeProgress(userKey, { answers, revealed, correctAnswers, explanations, current, startedAt })
  }, [answers, correctAnswers, explanations, current, revealed, startedAt, userKey])

  useEffect(() => {
    if (practiceQuestions.length && current >= practiceQuestions.length) setCurrent(0)
  }, [current, practiceQuestions.length])

  useEffect(() => {
    if (practiceQuestions.length && !startedAt) setStartedAt(new Date().toISOString())
  }, [practiceQuestions.length, startedAt])

  useEffect(() => {
    if (!startedAt) return undefined
    const tick = () => setElapsed(Math.floor((Date.now() - new Date(startedAt).getTime()) / 1000))
    tick()
    const timer = setInterval(tick, 1000)
    return () => clearInterval(timer)
  }, [startedAt])
  const choose = (index) => { setAnswers((all) => ({ ...all, [question.id]: index })); setSaved(false) }
  const advance = () => { if (current < practiceQuestions.length - 1) setCurrent((i) => i + 1) }
  const next = async () => {
    if (answers[question.id] === undefined) { advance(); return }
    if (!revealed[question.id] && correctAnswers[question.id] === undefined) {
      setRevealing(true)
      try {
        const { answer, explanation } = await revealPracticeAnswer(question.id)
        setCorrectAnswers((all) => ({ ...all, [question.id]: answer }))
        if (explanation) {
          setExplanations((all) => ({ ...all, [question.id]: explanation }))
        }
      } catch {
        // Reveal is best-effort — the question just won't show a correct/
        // incorrect state yet; the student can still move on.
      } finally {
        setRevealing(false)
      }
    }
    setRevealed((all) => ({ ...all, [question.id]: true }))
    setSaved(true)
    advance()
  }
  const skip = () => { setSaved(true); advance() }
  if (!question) {
    return (
      <div className="animate-in">
        <PageIntro eyebrow="Personalised practice · not graded" title="Practice" description={loading ? 'Loading questions from the server…' : 'No practice questions are available yet.'} />
        <CollectionBanner error={error} onRetry={reload} />
        {loading ? <DetailSkeleton /> : !error && <Panel><EmptyState icon={BookOpenCheck} title="Practice is ready for content" description="Approved practice questions will appear here automatically when they are assigned to your topics." /></Panel>}
      </div>
    )
  }
  return <div className="animate-in"><PageIntro eyebrow={topicId ? `Topic ${topicId} · not graded` : 'Personalised practice · not graded'} title="Practice" description="Questions are loaded from the database for your account." action={<Pill tone="violet"><Sparkles size={11} className="mr-1" />Adaptive difficulty</Pill>} />
    <CollectionBanner error={error} onRetry={reload} />
    <div className="mb-5 grid gap-3 rounded-xl border border-slate-200 bg-white p-3 sm:grid-cols-[auto_minmax(0,1fr)_auto_auto] sm:items-center"><span className="text-[10px] font-bold text-slate-500">SESSION PROGRESS</span><div className="min-w-0"><ProgressBar value={(answered / practiceQuestions.length) * 100} /></div><div className="flex items-center justify-between gap-3 sm:contents"><span className="text-xs font-black text-ink-950">{answered}/{practiceQuestions.length}</span><span className="flex items-center gap-1.5 border-l border-slate-200 pl-3 text-xs font-black tabular-nums text-ink-950"><Timer size={13} className="text-mint-500" />{formatDuration(elapsed)}</span></div></div>
    <div className="grid gap-6 lg:grid-cols-[250px_1fr]">
      <Panel className="h-fit p-5"><div className="mb-4 flex items-center justify-between"><h2 className="text-xs font-bold text-ink-950">Question navigator</h2><button title="Restart practice session" onClick={() => { setAnswers({}); setRevealed({}); setCorrectAnswers({}); setExplanations({}); setCurrent(0); setStartedAt(new Date().toISOString()) }} className="text-slate-400 hover:text-mint-500"><RotateCcw size={14} /></button></div><div className="grid grid-cols-5 gap-2">{practiceQuestions.map((item, index) => <button key={item.id} onClick={() => setCurrent(index)} className={`grid h-9 place-items-center rounded-lg text-xs font-bold transition ${current === index ? 'bg-ink-900 text-white' : revealed[item.id] ? answers[item.id] === correctAnswers[item.id] ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700' : answers[item.id] !== undefined ? 'bg-teal-100 text-teal-700' : 'bg-slate-100 text-slate-500'}`}>{index + 1}</button>)}</div><div className="mt-5 border-t border-slate-100 pt-4"><p className="text-[10px] font-semibold text-slate-500">{answered} answered · {practiceQuestions.length - answered} remaining</p>{Object.keys(revealed).length > 0 && <p className="mt-2 text-[10px] font-bold text-emerald-600">{correct} correct so far</p>}</div></Panel>
      <Panel className="overflow-hidden"><div className="flex flex-wrap items-start justify-between gap-3 border-b border-slate-100 px-5 py-4 sm:px-6"><div className="flex min-w-0 flex-wrap items-center gap-3"><h2 className="font-bold text-ink-950">Question {current + 1} of {practiceQuestions.length}</h2><Pill tone={question.level === 'Easy' ? 'mint' : question.level === 'Medium' ? 'amber' : 'rose'}>{question.level}</Pill><Pill tone={question.practice_only ? 'violet' : 'slate'}>{question.label || 'Practice item · not graded'}</Pill></div><span className={`flex shrink-0 items-center gap-1 text-[10px] font-bold ${saved ? 'text-emerald-600' : 'text-amber-600'}`}>{saved ? <><CheckCircle2 size={13} />Saved</> : <><Save size={13} />Unsaved</>}</span></div>
        <div className="p-5 sm:p-6"><h3 className="text-lg font-bold leading-7 text-ink-950">{question.question}</h3><div className="mt-5 space-y-3">{(question.options || []).map((option,index) => { const selected = answers[question.id] === index; const show = revealed[question.id]; const isCorrect = index === correctAnswers[question.id]; return <button key={option} disabled={show} onClick={() => choose(index)} className={`flex w-full items-center gap-3 rounded-xl border p-4 text-left text-sm transition ${show && isCorrect ? 'border-emerald-400 bg-emerald-50 text-emerald-800' : show && selected && !isCorrect ? 'border-rose-400 bg-rose-50 text-rose-800' : selected ? 'border-mint-400 bg-teal-50 text-teal-800' : 'border-slate-200 text-slate-600 hover:border-mint-400'}`}>{selected ? <CheckCircle2 size={18} className="shrink-0 text-mint-500" /> : <Circle size={18} className="shrink-0 text-slate-300" />}<span>{option}</span>{show && isCorrect && <span className="ml-auto text-[10px] font-bold">Correct answer</span>}</button>})}</div>{revealed[question.id] && <div className={`mt-4 rounded-xl p-4 text-xs leading-5 ${answers[question.id] === correctAnswers[question.id] ? 'bg-emerald-50 text-emerald-700' : 'bg-blue-50 text-blue-700'}`}><p className="font-semibold">{answers[question.id] === correctAnswers[question.id] ? 'Correct. This answer supports your mastery evidence.' : `Review this concept: the correct answer is “${question.options[correctAnswers[question.id]]}”.`}</p>{explanations[question.id] && <p className="mt-2 border-t border-current/15 pt-2 text-xs font-normal opacity-90">{explanations[question.id]}</p>}</div>}</div>
        <div className="flex flex-col gap-3 border-t border-slate-100 px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6"><button disabled={current === 0} onClick={() => setCurrent((i) => Math.max(0,i-1))} className="flex items-center justify-center gap-2 rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-600 disabled:opacity-30"><ArrowLeft size={14} />Previous</button><div className="grid grid-cols-2 gap-2 sm:flex"><button onClick={skip} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-600">Skip</button><button onClick={next} className="flex items-center justify-center gap-2 rounded-xl bg-mint-500 px-4 py-2.5 text-xs font-bold text-white disabled:bg-slate-300" disabled={answers[question.id] === undefined || revealing}>{revealing ? 'Checking…' : revealed[question.id] ? 'Next question' : 'Save & check'}<ArrowRight size={14} /></button></div></div>
      </Panel>
    </div>
  </div>
}
