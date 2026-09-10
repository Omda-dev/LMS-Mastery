import { Plus, Sparkles } from 'lucide-react'
import { useCallback, useEffect, useMemo, useState } from 'react'
import { listAcademicModules, listQuestions, listTopics, submitQuestionForReview } from '../api/assessmentCore'
import { GenerateWithAiModal, QuestionAnswerKey, QuestionEditor, QuestionStats, QuestionTable } from '../components/question-bank'
import { TYPE_LABELS } from '../components/question-bank/questionForm'
import { Can } from '../components/auth'
import { Modal, PageIntro, Panel, SectionHeader, TableSkeleton } from '../components/ui'
import { CAPABILITY } from '../context/permissions'

// Read-only inspector for a canonical question — every status, no mutation.
// Deliberately NOT QuestionEditor: this must never be able to save.
function ViewDetailsModal({ question, topicName, onClose }) {
  return (
    <Modal title="Question details" onClose={onClose} size="2xl">
      <div className="space-y-4 text-sm">
        <div>
          <p className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Question</p>
          <p className="mt-1 font-semibold leading-6 text-ink-950">{question.text}</p>
        </div>
        <div className="grid grid-cols-2 gap-3 rounded-xl bg-slate-50 p-3 text-xs sm:grid-cols-3">
          <p><strong>Type:</strong> {TYPE_LABELS[question.type] || question.type || '—'}</p>
          <p><strong>Topic:</strong> {topicName || question.topic?.name || '—'}</p>
          <p><strong>Difficulty:</strong> <span className="capitalize">{question.difficulty || '—'}</span></p>
          <p><strong>Marks:</strong> {question.marks ?? '—'}</p>
          <p><strong>Source:</strong> {question.source || '—'}</p>
          <p><strong>Status:</strong> {String(question.status || '').replace('_', ' ') || '—'}</p>
          {question.language && <p><strong>Language:</strong> {String(question.language).toUpperCase()}</p>}
        </div>
        <QuestionAnswerKey type={question.type} answer={question.answer} explanation={question.explanation} />
      </div>
    </Modal>
  )
}

export default function QuestionBank({ onNavigate }) {
  const [data, setData] = useState({ items: [], counts: {} })
  const [topics, setTopics] = useState([])
  // AI generation must target topics that are guaranteed to map to an ingested
  // AI module (with real sessions_chatbot session ids), so it reads
  // /api/academic/modules rather than /api/topics + the academic-node tree.
  const [aiModules, setAiModules] = useState([])
  const [loadingQuestions, setLoadingQuestions] = useState(true)
  const [loadingTopics, setLoadingTopics] = useState(true)
  const [error, setError] = useState('')
  const [editor, setEditor] = useState(undefined)
  const [viewing, setViewing] = useState(null)
  const [generating, setGenerating] = useState(false)
  const [busy, setBusy] = useState(false)
  const [visibleLimit, setVisibleLimit] = useState(10)

  const loadQuestionBank = useCallback(async () => {
    setError('')
    setLoadingQuestions(true)
    setLoadingTopics(true)
    const questionsRequest = listQuestions()
      .then((questions) => setData(questions))
      .catch((failure) => setError(failure.message))
      .finally(() => setLoadingQuestions(false))
    const topicsRequest = listTopics()
      .then((topicItems) => setTopics(Array.isArray(topicItems) ? topicItems : topicItems.items || []))
      .catch((failure) => setError(failure.message))
      .finally(() => setLoadingTopics(false))
    // Modules (topic + AI-compatible sessions) for the "Generate with AI" modal.
    // A failure here only costs that modal, so it stays quiet.
    const modulesRequest = listAcademicModules()
      .then((modules) => setAiModules(Array.isArray(modules) ? modules : modules?.items || []))
      .catch(() => setAiModules([]))
    await Promise.all([questionsRequest, topicsRequest, modulesRequest])
  }, [])

  useEffect(() => {
    loadQuestionBank()
  }, [loadQuestionBank])

  const topicNames = useMemo(() => Object.fromEntries(topics.map((topic) => [topic.id, topic.name])), [topics])
  const allQuestions = data.items || []
  const shownQuestions = allQuestions.slice(0, visibleLimit)

  useEffect(() => { setVisibleLimit(10) }, [allQuestions.length])

  const closeEditorAndReload = (saved) => {
    if (!saved) return
    setEditor(undefined)
    setBusy(false)
    loadQuestionBank()
  }

  const submitForReview = async (question) => {
    setBusy(true)
    try {
      await submitQuestionForReview(question.id)
      await loadQuestionBank()
    } catch (failure) {
      setError(failure.message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="animate-in">
      <PageIntro title="Question Bank" description="Create traceable questions with the metadata and answer configuration required by assessment delivery." action={<Can permission={CAPABILITY.QUESTION_CREATE}><div className="flex flex-wrap gap-2"><button onClick={() => setGenerating(true)} className="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 transition hover:border-slate-300"><Sparkles size={15} /> Generate with AI</button><button onClick={() => setEditor(null)} className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white"><Plus size={15} /> New question</button></div></Can>} />
      <QuestionStats counts={data.counts} />
      {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}
      <Panel>
        <SectionHeader title="Questions" subtitle="Source and generation provenance cannot be changed after creation." />
        {loadingQuestions ? <TableSkeleton columns={8} /> : <>
          <QuestionTable questions={shownQuestions} topicNames={topicNames} busy={busy} onEdit={setEditor} onSubmitForReview={submitForReview} onView={setViewing} />
          {!!allQuestions.length && (
            <div className="flex flex-col items-center gap-2 border-t border-slate-100 px-5 pb-5 pt-4 sm:px-6">
              <p className="text-[11px] font-semibold text-slate-400">Showing {shownQuestions.length} of {allQuestions.length}</p>
              {(visibleLimit < allQuestions.length || visibleLimit > 10) && (
                <div className="flex gap-2">
                  {visibleLimit < allQuestions.length && <button type="button" onClick={() => setVisibleLimit((limit) => limit + 10)} className="inline-flex h-10 items-center rounded-lg border border-slate-200 bg-white px-5 text-xs font-bold text-slate-700 transition hover:bg-slate-50">Show more</button>}
                  {visibleLimit > 10 && <button type="button" onClick={() => setVisibleLimit(10)} className="inline-flex h-10 items-center rounded-lg border border-slate-200 bg-white px-5 text-xs font-bold text-slate-700 transition hover:bg-slate-50">Show less</button>}
                </div>
              )}
            </div>
          )}
        </>}
      </Panel>
      {editor !== undefined && <QuestionEditor question={editor} topics={topics} busy={busy} onClose={() => setEditor(undefined)} onSaved={closeEditorAndReload} />}
      {viewing && <ViewDetailsModal question={viewing} topicName={topicNames[viewing.topic_id]} onClose={() => setViewing(null)} />}
      {generating && (
        <GenerateWithAiModal
          modules={aiModules}
          onNavigate={onNavigate}
          onGenerated={loadQuestionBank}
          onClose={() => setGenerating(false)}
        />
      )}
    </div>
  )
}
