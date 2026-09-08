import { Plus } from 'lucide-react'
import { useCallback, useEffect, useMemo, useState } from 'react'
import { listQuestions, listTopics, submitQuestionForReview } from '../api/assessmentCore'
import { QuestionEditor, QuestionStats, QuestionTable } from '../components/question-bank'
import { Can } from '../components/auth'
import { PageIntro, Panel, SectionHeader, TableSkeleton } from '../components/ui'
import { CAPABILITY } from '../context/permissions'

export default function QuestionBank() {
  const [data, setData] = useState({ items: [], counts: {} })
  const [topics, setTopics] = useState([])
  const [loadingQuestions, setLoadingQuestions] = useState(true)
  const [loadingTopics, setLoadingTopics] = useState(true)
  const [error, setError] = useState('')
  const [editor, setEditor] = useState(undefined)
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
    await Promise.all([questionsRequest, topicsRequest])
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
      <PageIntro title="Question Bank" description="Create traceable questions with the metadata and answer configuration required by assessment delivery." action={<Can permission={CAPABILITY.QUESTION_CREATE}><button onClick={() => setEditor(null)} className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white"><Plus size={15} /> New question</button></Can>} />
      <QuestionStats counts={data.counts} />
      {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}
      <Panel>
        <SectionHeader title="Questions" subtitle="Source and generation provenance cannot be changed after creation." />
        {loadingQuestions ? <TableSkeleton columns={8} /> : <>
          <QuestionTable questions={shownQuestions} topicNames={topicNames} busy={busy} onEdit={setEditor} onSubmitForReview={submitForReview} />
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
    </div>
  )
}
