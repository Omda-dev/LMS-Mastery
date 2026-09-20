import { BookOpen, Eye, Plus, RefreshCw, Upload } from 'lucide-react'
import { useCallback, useEffect, useMemo, useState } from 'react'
import { portalPaths } from '../api/portal'
import { UploadMaterialForm } from '../components/forms/UploadMaterialForm'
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

const referenceLabel = (name) => String(name).replaceAll('_', ' ')

const deletionErrorMessage = (error) => {
  const references = error?.references
  if (error?.code !== 'topic_in_use' || !references || typeof references !== 'object') {
    return error?.message || 'The action could not be completed.'
  }

  const kind = error.payload?.data?.kind === 'group' ? 'topic group' : 'topic'
  const name = error.payload?.data?.name
  const parts = Object.entries(references)
    .filter(([, count]) => Number(count) > 0)
    .map(([key, count]) => `${count} ${referenceLabel(key)}`)

  const headline = name ? `Cannot delete ${kind} "${name}".` : (error.message || `Cannot delete this ${kind}.`)
  if (!parts.length) return `${headline} Retire the topic instead.`
  return `${headline} This ${kind} is referenced by: ${parts.join(', ')}. Retire the topic instead.`
}

export default function TopicTaxonomy({ pageParams }) {
  const { can } = useUser()
  const canManage = can(CAPABILITY.TAXONOMY_MANAGE)
  const canUploadMaterials = canManage && can(CAPABILITY.MATERIAL_UPLOAD)
  const structure = useCollection(portalPaths.academicStructure)
  const materials = useCollection(canUploadMaterials ? portalPaths.materials : null)
  const diplomas = structure.items.filter((item) => item.type === 'diploma' || item.kind === 'diploma')
  const [diplomaId, setDiplomaId] = useState(() => String(pageParams?.diploma_node_id || pageParams?.diplomaId || ''))
  const [taxonomy, setTaxonomy] = useState(null)
  const [loading, setLoading] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const [editor, setEditor] = useState(null)
  const [uploadOpen, setUploadOpen] = useState(false)

  useEffect(() => {
    if (!diplomas.length) return
    const ids = new Set(diplomas.map((item) => String(item.id)))
    if (diplomaId && ids.has(String(diplomaId))) return
    const requested = String(pageParams?.diploma_node_id || pageParams?.diplomaId || '')
    if (requested && ids.has(requested)) {
      setDiplomaId(requested)
      return
    }
    setDiplomaId(diplomas[0].id)
  }, [diplomaId, diplomas, pageParams])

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
  const activeUploadTopics = useMemo(
    () => groups.flatMap((group) => (
      String(group.status || 'active').toLowerCase() === 'retired'
        ? []
        : (group.children || [])
          .filter((topic) => String(topic.status || 'active').toLowerCase() !== 'retired')
          .map((topic) => ({ ...topic, groupName: group.name }))
    )),
    [groups],
  )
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
      setError(deletionErrorMessage(requestError))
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
    if (!window.confirm(`Delete “${item.name}” permanently? Referenced topics cannot be deleted and should be retired instead.`)) return
    try {
      await runAction(() => deleteTaxonomyItem(item.id), `${item.kind === 'group' ? 'Topic group' : 'Topic'} deleted.`)
    } catch {
      // The controlled API error is shown above the taxonomy.
    }
  }

  const toggleStatus = async (item) => {
    const retired = item.status === 'retired'
    if (!retired && !window.confirm(`Retire “${item.name}”? Historical questions, mastery records, and plan items stay linked. It will no longer appear in new topic selection.`)) return
    if (retired && !window.confirm(`Reactivate “${item.name}”?`)) return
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

      {canUploadMaterials && !!diplomaId && !loading && (
        <Panel className="mt-5 p-5">
          <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div>
              <h3 className="font-bold text-ink-950">Upload material</h3>
              <p className="mt-1 text-xs text-slate-500">Pick one of this diploma’s topics, then upload the file onto it. Indexed files are available to students and the assistant.</p>
            </div>
            <button
              type="button"
              disabled={!activeUploadTopics.length || busy}
              onClick={() => setUploadOpen(true)}
              className="inline-flex h-10 shrink-0 items-center gap-2 rounded-xl bg-ink-900 px-4 text-xs font-bold text-white disabled:opacity-50"
            >
              <Upload size={14} /> Upload material
            </button>
          </div>
          {activeUploadTopics.length ? (
            <div className="mt-4 flex flex-wrap gap-2">
              {activeUploadTopics.map((topic) => (
                <span key={topic.id} className="rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1.5 text-[11px] font-semibold text-slate-700">
                  {topic.groupName} · {topic.name}
                </span>
              ))}
            </div>
          ) : (
            <p className="mt-4 text-xs font-semibold text-amber-700">Add an active topic before uploading material onto this diploma.</p>
          )}
        </Panel>
      )}

      <TopicEditor editor={editor} groups={groups} onClose={() => setEditor(null)} onSave={saveEditor} />
      {canUploadMaterials && (
        <UploadMaterialForm
          open={uploadOpen}
          onClose={() => setUploadOpen(false)}
          onCreated={(created) => {
            const rows = Array.isArray(created) ? created : [created]
            materials.setItems((items) => [...rows, ...items])
            setNotice('Learning material uploaded.')
          }}
          diplomas={diplomas}
          taxonomyMode
          fixedDiplomaId={diplomaId}
          topicGroups={groups}
          existingMaterials={materials.items}
        />
      )}
    </div>
  )
}
