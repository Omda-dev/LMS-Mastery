import { BookOpen, Eye, Plus, RefreshCw } from 'lucide-react'
import { useCallback, useEffect, useMemo, useState } from 'react'
import { portalPaths } from '../api/portal'
import {
  createTaxonomyItem,
  deleteTaxonomyItem,
  getTopicTaxonomy,
  reactivateTaxonomyItem,
  reorderTaxonomyItems,
  retireTaxonomyItem,
  updateTaxonomyItem,
} from '../api/topics'
import { TopicEditor, TopicGroupCard } from '../components/topics'
import { DetailSkeleton, EmptyState, PageIntro, Panel, Pill, StatCard, StatGridSkeleton } from '../components/ui'
import { CAPABILITY } from '../context/permissions'
import { useUser } from '../context/UserContext'
import { useCollection } from '../hooks/useCollection'

const referenceText = (references = {}) => Object.entries(references)
  .filter(([, count]) => Number(count) > 0)
  .map(([name, count]) => `${String(name).replaceAll('_', ' ')}: ${count}`)
  .join(' · ')

export default function TopicTaxonomy() {
  const { can } = useUser()
  const canManage = can(CAPABILITY.TAXONOMY_MANAGE)
  const structure = useCollection(portalPaths.academicStructure)
  const diplomas = structure.items.filter((item) => item.type === 'diploma' || item.kind === 'diploma')
  const [diplomaId, setDiplomaId] = useState('')
  const [taxonomy, setTaxonomy] = useState(null)
  const [loading, setLoading] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const [editor, setEditor] = useState(null)

  useEffect(() => {
    if (!diplomaId && diplomas.length) setDiplomaId(diplomas[0].id)
  }, [diplomaId, diplomas])

  const loadTaxonomy = useCallback(async () => {
    if (!diplomaId) {
      setTaxonomy(null)
      return
    }
    setLoading(true)
    setError('')
    try {
      setTaxonomy(await getTopicTaxonomy(diplomaId))
    } catch (requestError) {
      setTaxonomy(null)
      setError(requestError.message || 'Unable to load topic taxonomy.')
    } finally {
      setLoading(false)
    }
  }, [diplomaId])

  useEffect(() => { loadTaxonomy() }, [loadTaxonomy])

  const groups = taxonomy?.groups || []
  const topics = useMemo(() => groups.flatMap((group) => group.children || []), [groups])
  const approvedCount = topics.reduce((total, topic) => total + Number(topic.approved_questions_count || 0), 0)
  const gapsCount = topics.filter((topic) => topic.status === 'active' && Number(topic.approved_questions_count || 0) === 0).length

  const runAction = async (action, successMessage) => {
    setBusy(true)
    setError('')
    setNotice('')
    try {
      await action()
      setNotice(successMessage)
      await loadTaxonomy()
    } catch (requestError) {
      const references = referenceText(requestError.references)
      setError(`${requestError.message || 'The action could not be completed.'}${references ? ` ${references}.` : ''}`)
      throw requestError
    } finally {
      setBusy(false)
    }
  }

  const saveEditor = async ({ name, parent_topic_id }) => {
    if (editor.item) {
      await runAction(
        () => updateTaxonomyItem(editor.item.id, {
          name,
          ...(editor.kind === 'topic' ? { parent_topic_id } : {}),
        }),
        `${editor.kind === 'topic' ? 'Topic' : 'Topic group'} updated.`,
      )
      return
    }
    await runAction(
      () => createTaxonomyItem({
        diploma_node_id: diplomaId,
        kind: editor.kind,
        name,
        ...(editor.kind === 'topic' ? { parent_topic_id } : {}),
        display_order: editor.kind === 'group'
          ? groups.length
          : (groups.find((group) => group.id === parent_topic_id)?.children || []).length,
      }),
      `${editor.kind === 'topic' ? 'Topic' : 'Topic group'} created.`,
    )
  }

  const removeItem = async (item) => {
    if (!window.confirm(`Delete “${item.name}” permanently? Referenced items cannot be deleted.`)) return
    try {
      await runAction(() => deleteTaxonomyItem(item.id), `${item.kind === 'group' ? 'Topic group' : 'Topic'} deleted.`)
    } catch {
      // The controlled API error is shown above the taxonomy.
    }
  }

  const toggleStatus = async (item) => {
    const retired = item.status === 'retired'
    try {
      await runAction(
        () => retired ? reactivateTaxonomyItem(item.id) : retireTaxonomyItem(item.id),
        `${item.kind === 'group' ? 'Topic group' : 'Topic'} ${retired ? 'reactivated' : 'retired'}.`,
      )
    } catch {
      // The controlled API error is shown above the taxonomy.
    }
  }

  const reorder = async (items, index, direction) => {
    const nextIndex = index + direction
    if (nextIndex < 0 || nextIndex >= items.length) return
    const ordered = [...items]
    ;[ordered[index], ordered[nextIndex]] = [ordered[nextIndex], ordered[index]]
    try {
      await runAction(
        () => reorderTaxonomyItems(diplomaId, ordered.map((item, position) => ({ id: item.id, display_order: position }))),
        'Display order updated.',
      )
    } catch {
      // The controlled API error is shown above the taxonomy.
    }
  }

  return (
    <div className="animate-in">
      <PageIntro
        eyebrow={canManage ? 'Academic governance' : 'System oversight'}
        title="Topic Taxonomy"
        description={canManage ? 'Define the official topic groups and topics instructors use when authoring questions.' : 'Monitor taxonomy structure and Question Bank coverage without changing academic content.'}
        action={canManage ? <button type="button" disabled={!diplomaId || busy} onClick={() => setEditor({ kind: 'group' })} className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-50"><Plus size={15} /> Add topic group</button> : <Pill tone="amber"><Eye size={12} className="mr-1" /> Read-only</Pill>}
      />

      <Panel className="mb-5 p-5">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
          <label className="block w-full max-w-sm text-xs font-bold text-slate-700">Diploma
            <select value={diplomaId} onChange={(event) => { setDiplomaId(event.target.value); setNotice('') }} className="mt-1.5 h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-slate-400">
              {!diplomas.length && <option value="">No diplomas available</option>}
              {diplomas.map((diploma) => <option key={diploma.id} value={diploma.id}>{diploma.name || diploma.title}</option>)}
            </select>
          </label>
          <button type="button" disabled={!diplomaId || loading} onClick={loadTaxonomy} className="inline-flex h-10 items-center justify-center gap-2 rounded-xl border border-slate-200 px-4 text-xs font-bold text-slate-700 disabled:opacity-50"><RefreshCw size={14} className={loading ? 'animate-spin' : ''} /> Refresh</button>
        </div>
      </Panel>

      {error && <div className="mb-5 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs font-semibold text-rose-700">{error}</div>}
      {notice && <div className="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-semibold text-emerald-700">{notice}</div>}

      {!!diplomaId && (loading ? <StatGridSkeleton className="mb-5" /> :
        <div className="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
          <StatCard icon={BookOpen} label="Topic groups" value={loading ? '…' : String(groups.length)} hint="Official structure" />
          <StatCard icon={BookOpen} label="Topics" value={loading ? '…' : String(topics.length)} hint="Selectable leaf topics" tone="violet" />
          <StatCard icon={BookOpen} label="Approved questions" value={loading ? '…' : String(approvedCount)} hint="Eligible for graded work" tone="blue" />
          <StatCard icon={BookOpen} label="Bank gaps" value={loading ? '…' : String(gapsCount)} hint="Active topics without approved items" tone="amber" />
        </div>
      )}

      {!structure.loading && !diplomas.length && <Panel><EmptyState icon={BookOpen} title="No diploma available" description="Create the academic diploma structure before defining its Topic Taxonomy." /></Panel>}
      {!!diplomaId && loading && <DetailSkeleton />}
      {!!diplomaId && !loading && !groups.length && <Panel><EmptyState icon={BookOpen} title="No topic groups yet" description={canManage ? 'Add the first topic group, then create topics inside it.' : 'The Academic Administrator has not created this taxonomy yet.'} /></Panel>}
      {!!groups.length && <div className={`space-y-4 ${busy ? 'pointer-events-none opacity-70' : ''}`}>{groups.map((group, index) => (
        <TopicGroupCard
          key={group.id}
          group={group}
          index={index}
          total={groups.length}
          canManage={canManage}
          onAddTopic={() => setEditor({ kind: 'topic', parentId: group.id })}
          onEdit={(item) => setEditor({ kind: item.kind, item, parentId: item.parent_topic_id })}
          onDelete={removeItem}
          onToggleStatus={toggleStatus}
          onMoveGroup={(direction) => reorder(groups, index, direction)}
          onMoveTopic={(topicIndex, direction) => reorder(group.children || [], topicIndex, direction)}
        />
      ))}</div>}

      {!!taxonomy?.ungrouped_topics?.length && (
        <Panel className="mt-5 p-5">
          <h3 className="font-bold text-ink-950">Legacy ungrouped topics</h3>
          <p className="mt-1 text-xs text-slate-500">Move these topics into an active group before they are used.</p>
          <div className="mt-4 flex flex-wrap gap-2">{taxonomy.ungrouped_topics.map((topic) => <button key={topic.id} type="button" disabled={!canManage} onClick={() => setEditor({ kind: 'topic', item: topic })} className="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs font-bold text-amber-800 disabled:cursor-default">{topic.name}</button>)}</div>
        </Panel>
      )}

      <TopicEditor editor={editor} groups={groups} onClose={() => setEditor(null)} onSave={saveEditor} />
    </div>
  )
}
