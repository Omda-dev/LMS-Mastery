import { Plus, Sparkles } from 'lucide-react'
import { useCallback, useEffect, useMemo, useState } from 'react'
import { bulkRetireQuestions, listQuestions, listTopics, retireQuestion } from '../api/assessmentCore'
import { fetchAiGenerationQuota } from '../api/questionBank'
import { portalPaths } from '../api/portal'
import { GenerateWithAiModal, QuestionAnswerKey, QuestionEditor, QuestionStats, QuestionTable } from '../components/question-bank'
import { OpenTopicTaxonomyButton } from '../components/topics'
import { isOuterButtonDisabled, normalizeQuota, outerButtonLabel } from '../components/question-bank/aiGenerationQuota'
import { TYPE_LABELS } from '../components/question-bank/questionForm'
import { Can } from '../components/auth'
import { Modal, PageIntro, Panel, SectionHeader, TableSkeleton } from '../components/ui'
import { CAPABILITY } from '../context/permissions'
import { isPageAllowed } from '../context/roleNavigation'
import { useUser } from '../context/UserContext'
import { QUESTION_DIFFICULTY, QUESTION_TYPE } from '../domain/assessment'
import { useCollection } from '../hooks/useCollection'

const PER_PAGE = 20
const STATUS_FILTER_OPTIONS = ['draft', 'in_review', 'approved', 'rejected', 'retired', 'archived']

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
          <p><strong>Default marks:</strong> {question.marks ?? '—'}</p>
          <p><strong>Source:</strong> {question.source || '—'}</p>
          <p><strong>Status:</strong> {String(question.status || '').replace('_', ' ') || '—'}</p>
          {question.language && <p><strong>Language:</strong> {String(question.language).toUpperCase()}</p>}
        </div>
        {/* Marks-architecture audit: a Question Bank question's own marks
            value is only a bank-wide default/base — the assessment it is
            actually used in assigns its real, authoritative mark
            independently (see Assessment Builder / Form Assembly), and that
            assigned mark can differ every time this question is reused. */}
        <p className="-mt-2 text-[11px] italic text-slate-400">
          Default marks is a Question Bank base value only. The mark this question is actually worth is assigned per assessment and may differ each time it is reused.
        </p>
        <QuestionAnswerKey type={question.type} answer={question.answer} explanation={question.explanation} />
      </div>
    </Modal>
  )
}

// Phase QB-UX-1/2, Part G: a small, reusable retire-confirmation modal — the
// exact copy the product decision specifies, with real loading/error states
// (never a blocking window.confirm()).
function ConfirmRetireModal({ count, busy, error, onCancel, onConfirm }) {
  const bulk = count > 1
  return (
    <Modal title={bulk ? 'Retire selected questions?' : 'Retire question?'} onClose={busy ? () => {} : onCancel} size="lg">
      <div className="space-y-4">
        <p className="text-sm text-slate-600">
          {bulk
            ? `${count} questions will be retired and will no longer be available for future assessments.`
            : 'This question will be retired and will no longer be available for future assessments.'}
        </p>
        <p className="text-xs font-semibold text-slate-400">This retires the question — it is not deleted, and its history is preserved.</p>
        {error && <p className="rounded-xl bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">{error}</p>}
        <div className="flex justify-end gap-2 pt-1">
          <button type="button" disabled={busy} onClick={onCancel} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 disabled:opacity-60">Cancel</button>
          <button type="button" disabled={busy} onClick={onConfirm} className="rounded-xl bg-rose-700 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60">
            {busy ? 'Retiring…' : bulk ? `Retire ${count} questions` : 'Retire question'}
          </button>
        </div>
      </div>
    </Modal>
  )
}

export default function QuestionBank({ onNavigate }) {
  const { can, activeRole } = useUser()
  const canRetire = can(CAPABILITY.QUESTION_RETIRE)
  // Same pattern as AssessmentBuilder.jsx's AI-generation modal: computed by
  // the page (which knows the active role), passed down so the modal never
  // has to re-derive it — Instructor never sees "Go to question review".
  const canReachReview = isPageAllowed(activeRole, 'question-review')
  const canReachTaxonomy = isPageAllowed(activeRole, 'topic-taxonomy')

  const [data, setData] = useState({ items: [], meta: { current_page: 1, last_page: 1, per_page: PER_PAGE, total: 0 }, counts: {} })
  const [topics, setTopics] = useState([])
  // "All Topics" filter (product decision): a separate, narrower list of
  // just the topics that actually have a question in question_bank —
  // rendered ONLY by the topic filter dropdown below. `topics` above stays
  // the full operational taxonomy and keeps feeding QuestionEditor/
  // GenerateWithAiModal/topicNames exactly as before, so authoring the
  // first question for an empty topic is never blocked.
  const [topicsWithQuestions, setTopicsWithQuestions] = useState([])
  // Real diplomas for the Diploma → Topic cascading scope in both the
  // Generate-with-AI and Create/Edit-question modals — same reusable
  // collection/state pattern (SWR-backed, deduped by path) Learning
  // Materials already uses for the identical diploma dropdown.
  const diplomasRemote = useCollection(portalPaths.academicStructure)
  const diplomas = diplomasRemote.items
  const [loadingQuestions, setLoadingQuestions] = useState(true)
  const [loadingTopics, setLoadingTopics] = useState(true)
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')
  const [editor, setEditor] = useState(undefined)
  const [viewing, setViewing] = useState(null)
  const [generating, setGenerating] = useState(false)
  const [busy, setBusy] = useState(false)

  // AI generation quota (5 questions / 60s, per authenticated user) — Laravel
  // is the sole source of truth (AiGenerationQuotaService); this state is
  // only ever set from a server response, never guessed locally. Feeds both
  // the outer "Generate with AI" button below and the modal's own quota box.
  const [quota, setQuota] = useState(null)
  const applyQuota = useCallback((raw) => setQuota(normalizeQuota(raw)), [])
  const loadQuota = useCallback(() => {
    fetchAiGenerationQuota().then(applyQuota).catch(() => {})
  }, [applyQuota])
  useEffect(() => { loadQuota() }, [loadQuota])

  // A single, display-only countdown — ticks reset_in_seconds down every
  // second whenever a window is active (partial OR exhausted use both show a
  // "Resets in 00:xx" countdown), and re-syncs from the server the moment it
  // would reach zero rather than ever assuming the window has reset itself.
  // One interval only, torn down on every dependency change — never stacks.
  const windowActive = Boolean(quota && quota.reset_in_seconds > 0)
  useEffect(() => {
    if (!windowActive) return undefined
    const timer = setInterval(() => {
      setQuota((current) => {
        if (!current) return current
        const next = Math.max(0, (current.reset_in_seconds || 0) - 1)
        if (next === 0) loadQuota()
        return { ...current, reset_in_seconds: next }
      })
    }, 1000)
    return () => clearInterval(timer)
  }, [windowActive, loadQuota])

  // Server-side listing state (Part A/B) — type/difficulty/status/source/
  // topic_id are all backend filters, not client-side slicing. Phase
  // QB-UX-3.1: free-text search was removed from this UI (not exposed to
  // Academic users) — GET /api/questions still accepts ?search= server-side
  // (kept intact; see the report for why), this page just never sends it.
  const [page, setPage] = useState(1)
  const [filters, setFilters] = useState({ type: '', difficulty: '', status: '', source: '', topic_id: '' })

  // Selection (Part G): current-loaded-page only. Reset whenever the dataset
  // context changes (page or any filter) so a stale id from a page the user
  // can no longer see can never be sent.
  const [selectedIds, setSelectedIds] = useState(() => new Set())
  useEffect(() => { setSelectedIds(new Set()) }, [page, filters.type, filters.difficulty, filters.status, filters.source, filters.topic_id])
  useEffect(() => { setPage(1) }, [filters.type, filters.difficulty, filters.status, filters.source, filters.topic_id])

  // Retire / bulk-retire (Parts C, D, G).
  const [confirmRetireQuestion, setConfirmRetireQuestion] = useState(null)
  const [confirmBulk, setConfirmBulk] = useState(false)
  const [retiringId, setRetiringId] = useState(null)
  const [bulkRetiring, setBulkRetiring] = useState(false)
  const [retireError, setRetireError] = useState('')

  const loadQuestionBank = useCallback(async () => {
    setError('')
    setLoadingQuestions(true)
    try {
      const response = await listQuestions({
        page, per_page: PER_PAGE,
        type: filters.type || undefined, difficulty: filters.difficulty || undefined,
        status: filters.status || undefined, source: filters.source || undefined,
        topic_id: filters.topic_id || undefined,
      })
      setData(response)
    } catch (failure) {
      setError(failure.message)
    } finally {
      setLoadingQuestions(false)
    }
  }, [page, filters.type, filters.difficulty, filters.status, filters.source, filters.topic_id])

  useEffect(() => { loadQuestionBank() }, [loadQuestionBank])

  useEffect(() => {
    setLoadingTopics(true)
    listTopics()
      .then((topicItems) => setTopics(Array.isArray(topicItems) ? topicItems : topicItems.items || []))
      .catch((failure) => setError(failure.message))
      .finally(() => setLoadingTopics(false))
  }, [])

  // "All Topics" filter dropdown only — never affects `topics` above.
  useEffect(() => {
    listTopics({ in_question_bank: true })
      .then((topicItems) => setTopicsWithQuestions(Array.isArray(topicItems) ? topicItems : topicItems.items || []))
      .catch((failure) => setError(failure.message))
  }, [])

  const topicNames = useMemo(() => Object.fromEntries(topics.map((topic) => [topic.id, topic.name])), [topics])
  const items = data.items || []
  const meta = data.meta || { current_page: 1, last_page: 1, per_page: PER_PAGE, total: 0 }

  const closeEditorAndReload = (saved) => {
    if (!saved) return
    setEditor(undefined)
    setBusy(false)
    setMessage('Question saved.')
    loadQuestionBank()
  }

  // --- Selection -------------------------------------------------------

  const currentPageIds = useMemo(() => new Set(items.map((question) => question.id)), [items])
  const allSelected = currentPageIds.size > 0 && [...currentPageIds].every((id) => selectedIds.has(id))

  const toggleRow = (id) => setSelectedIds((current) => {
    const next = new Set(current)
    if (next.has(id)) next.delete(id); else next.add(id)
    return next
  })
  const toggleAll = () => setSelectedIds(allSelected ? new Set() : new Set(currentPageIds))
  const clearSelection = () => setSelectedIds(new Set())

  // --- Retire / bulk retire ---------------------------------------------

  const performRetire = async () => {
    if (!confirmRetireQuestion) return
    setRetiringId(confirmRetireQuestion.id)
    setRetireError('')
    try {
      await retireQuestion(confirmRetireQuestion.id)
      setConfirmRetireQuestion(null)
      setMessage('Question retired.')
      setSelectedIds((current) => {
        const next = new Set(current)
        next.delete(confirmRetireQuestion.id)
        return next
      })
      await loadQuestionBank()
    } catch (failure) {
      setRetireError(failure.message)
    } finally {
      setRetiringId(null)
    }
  }

  const performBulkRetire = async () => {
    setBulkRetiring(true)
    setRetireError('')
    try {
      const result = await bulkRetireQuestions([...selectedIds])
      setConfirmBulk(false)
      setMessage(`${result.count} question${result.count === 1 ? '' : 's'} retired.`)
      setSelectedIds(new Set())
      await loadQuestionBank()
    } catch (failure) {
      setRetireError(failure.message)
    } finally {
      setBulkRetiring(false)
    }
  }

  const updateFilter = (key) => (event) => setFilters((current) => ({ ...current, [key]: event.target.value }))
  const hasActiveFilters = Object.values(filters).some(Boolean)
  const clearFilters = () => setFilters({ type: '', difficulty: '', status: '', source: '', topic_id: '' })

  const filterSelectClass = 'h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-600 outline-none focus:border-mint-400'

  return (
    <div className="animate-in">
      <PageIntro title="Question Bank" description="Create traceable questions with the metadata and answer configuration required by assessment delivery." action={<Can permission={CAPABILITY.QUESTION_CREATE}><div className="flex flex-wrap gap-2"><button onClick={() => setGenerating(true)} disabled={isOuterButtonDisabled(quota)} className="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 transition hover:border-slate-300 disabled:cursor-not-allowed disabled:opacity-50"><Sparkles size={15} /> {outerButtonLabel(quota)}</button><button onClick={() => setEditor(null)} className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white"><Plus size={15} /> New question</button></div></Can>} />
      <QuestionStats counts={data.counts} />
      {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}
      {message && <p className="mb-4 rounded-xl bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-700">{message}</p>}
      <Panel>
        <SectionHeader title="Questions" subtitle="Source and generation provenance cannot be changed after creation." />

        {!loadingTopics && !topics.length && (
          <div className="mx-5 mb-4 rounded-xl bg-amber-50 px-4 py-3 sm:mx-6">
            <p className="text-xs font-semibold text-amber-800">No topics available. Create the Topic Taxonomy first so each question can belong to exactly one topic.</p>
            {canReachTaxonomy && onNavigate && (
              <OpenTopicTaxonomyButton
                onNavigate={onNavigate}
                className="mt-2 inline-flex items-center rounded-xl bg-ink-900 px-3 py-2 text-[11px] font-bold text-white"
              />
            )}
          </div>
        )}

        {/* Phase 3: presentation/order only — every select still writes the
            exact same filters.* key it always did, so query behavior
            (loadQuestionBank's listQuestions() call) is untouched. Fixed
            left-to-right order: type, topic, difficulty, source, status. */}
        <div className="grid grid-cols-2 gap-2 border-t border-slate-100 px-5 py-4 sm:grid-cols-3 sm:px-6 lg:grid-cols-5">
          <select value={filters.type} onChange={updateFilter('type')} className={filterSelectClass} aria-label="Filter by type">
            <option value="">All types</option>
            {Object.values(QUESTION_TYPE).map((type) => <option key={type} value={type}>{TYPE_LABELS[type]}</option>)}
          </select>
          <select value={filters.topic_id} onChange={updateFilter('topic_id')} className={filterSelectClass} aria-label="Filter by topic">
            <option value="">All topics</option>
            {topicsWithQuestions.map((topic) => <option key={topic.id} value={topic.id}>{topic.name}</option>)}
          </select>
          <select value={filters.difficulty} onChange={updateFilter('difficulty')} className={filterSelectClass} aria-label="Filter by difficulty">
            <option value="">All difficulties</option>
            {Object.values(QUESTION_DIFFICULTY).map((value) => <option key={value} value={value} className="capitalize">{value}</option>)}
          </select>
          <select value={filters.source} onChange={updateFilter('source')} className={filterSelectClass} aria-label="Filter by source">
            <option value="">All sources</option>
            <option value="human">Human</option>
            <option value="ai">AI</option>
          </select>
          {/* The backend's own default (no `status` param sent) already
              excludes retired/archived — QuestionController::index() docblock
              confirms this — so that behavior is unchanged; only the verbose
              parenthetical is removed from the visible label. */}
          <select value={filters.status} onChange={updateFilter('status')} className={filterSelectClass} aria-label="Filter by status">
            <option value="">All statuses</option>
            {STATUS_FILTER_OPTIONS.map((status) => <option key={status} value={status}>{status.replace('_', ' ')}</option>)}
          </select>
        </div>

        {hasActiveFilters && (
          <div className="flex justify-end px-5 pb-4 sm:px-6">
            <button type="button" onClick={clearFilters} className="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-bold text-slate-600 hover:bg-slate-50">Clear filters</button>
          </div>
        )}

        {canRetire && selectedIds.size > 0 && (
          <div className="mx-5 mb-2 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-mint-400 bg-teal-50 px-4 py-3 sm:mx-6">
            <p className="text-xs font-bold text-ink-950">{selectedIds.size} question{selectedIds.size === 1 ? '' : 's'} selected</p>
            <div className="flex gap-2">
              <button type="button" onClick={clearSelection} className="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-bold text-slate-600 hover:bg-slate-50">Clear selection</button>
              <button type="button" onClick={() => { setRetireError(''); setConfirmBulk(true) }} className="rounded-lg bg-rose-700 px-3 py-1.5 text-xs font-bold text-white hover:bg-rose-800">Retire selected</button>
            </div>
          </div>
        )}

        {loadingQuestions ? <TableSkeleton columns={canRetire ? 8 : 7} /> : <>
          <QuestionTable
            questions={items} topicNames={topicNames} busy={busy} onEdit={setEditor} onView={setViewing}
            selectable={canRetire} selectedIds={selectedIds} onToggleRow={toggleRow} onToggleAll={toggleAll} allSelected={allSelected}
            onRetire={(question) => { setRetireError(''); setConfirmRetireQuestion(question) }} retiringId={retiringId}
          />
          {!!items.length && (
            <div className="flex flex-col items-center gap-2 border-t border-slate-100 px-5 pb-5 pt-4 sm:px-6">
              <p className="text-[11px] font-semibold text-slate-400">
                Showing {(meta.current_page - 1) * meta.per_page + 1}–{Math.min(meta.current_page * meta.per_page, meta.total)} of {meta.total}
              </p>
              {meta.last_page > 1 && (
                <div className="flex items-center gap-2">
                  <button type="button" disabled={meta.current_page <= 1} onClick={() => setPage((current) => Math.max(1, current - 1))} className="inline-flex h-9 items-center rounded-lg border border-slate-200 bg-white px-4 text-xs font-bold text-slate-700 transition hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-40">Previous</button>
                  <span className="text-xs font-semibold text-slate-500">Page {meta.current_page} of {meta.last_page}</span>
                  <button type="button" disabled={meta.current_page >= meta.last_page} onClick={() => setPage((current) => Math.min(meta.last_page, current + 1))} className="inline-flex h-9 items-center rounded-lg border border-slate-200 bg-white px-4 text-xs font-bold text-slate-700 transition hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-40">Next</button>
                </div>
              )}
            </div>
          )}
        </>}
      </Panel>
      {editor !== undefined && (
        <QuestionEditor
          question={editor}
          topics={topics}
          diplomas={diplomas}
          busy={busy}
          onClose={() => setEditor(undefined)}
          onSaved={closeEditorAndReload}
          onNavigate={canReachTaxonomy ? onNavigate : undefined}
        />
      )}
      {viewing && <ViewDetailsModal question={viewing} topicName={topicNames[viewing.topic_id]} onClose={() => setViewing(null)} />}
      {generating && (
        <GenerateWithAiModal
          diplomas={diplomas}
          topics={topics}
          onNavigate={onNavigate}
          canReachReview={canReachReview}
          onGenerated={loadQuestionBank}
          onClose={() => setGenerating(false)}
          quota={quota}
          onQuotaChange={applyQuota}
        />
      )}
      {confirmRetireQuestion && (
        <ConfirmRetireModal
          count={1} busy={retiringId === confirmRetireQuestion.id} error={retireError}
          onCancel={() => setConfirmRetireQuestion(null)} onConfirm={performRetire}
        />
      )}
      {confirmBulk && (
        <ConfirmRetireModal
          count={selectedIds.size} busy={bulkRetiring} error={retireError}
          onCancel={() => setConfirmBulk(false)} onConfirm={performBulkRetire}
        />
      )}
    </div>
  )
}
