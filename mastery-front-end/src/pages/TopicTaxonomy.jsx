import { BookOpen, Eye, Plus, RefreshCw, Upload } from 'lucide-react'
import { useCallback, useEffect, useMemo, useState } from 'react'
import { portalPaths } from '../api/portal'
import { UploadMaterialForm } from '../components/forms/UploadMaterialForm'
import {
  createTaxonomyItem,
  deleteTaxonomyItem,
  getTopicTaxonomy,
  activateTaxonomyItem,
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
  const existingUploadTopics = useMemo(
    () => groups.flatMap((group) => (
      String(group.status || '').toLowerCase() === 'retired'
        ? []
        : (group.children || [])
          .filter((topic) => String(topic.status || 'active').toLowerCase() !== 'retired')
          .map((topic) => ({ ...topic, groupName: group.name }))
    )),
    [groups],
  )
  const approvedCount = topics.reduce((total, topic) => total + Number(topic.approved_questions_count || 0), 0)
  const gapsCount = topics.filter((topic) => {
    const group = groups.find((item) => item.children?.some((child) => child.id === topic.id))
    return String(group?.status || '').toLowerCase() === 'active'
      && topic.status === 'active'
      && Number(topic.approved_questions_count || 0) === 0
  }).length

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

  const academicGroupFor = (targetDiplomaId, academicGroupId) => {
    const diploma = diplomas.find((item) => String(item.id) === String(targetDiplomaId))
    const academicGroups = diploma?.groups || diploma?.group_list || []
    return academicGroups.find((group) => String(group.id) === String(academicGroupId))
  }

  const linkedAcademicGroupId = (taxonomyGroup, targetDiplomaId = diplomaId) => {
    if (taxonomyGroup?.academic_group_id) return String(taxonomyGroup.academic_group_id)
    const diploma = diplomas.find((item) => String(item.id) === String(targetDiplomaId || taxonomyGroup?.diploma_node_id))
    const academicGroups = diploma?.groups || diploma?.group_list || []
    const match = academicGroups.find((item) => String(item.name || item.title || '').trim().toLowerCase() === String(taxonomyGroup?.name || '').trim().toLowerCase())
    return match?.id ? String(match.id) : ''
  }

  const academicGroupNameFor = (taxonomyGroup) => {
    if (taxonomyGroup?.academic_group_name) return taxonomyGroup.academic_group_name
    const diploma = diplomas.find((item) => String(item.id) === String(taxonomyGroup?.diploma_node_id || diplomaId))
    const academicGroups = diploma?.groups || diploma?.group_list || []
    const match = academicGroups.find((item) => String(item.id) === linkedAcademicGroupId(taxonomyGroup))
    return match?.name || match?.title || ''
  }

  const resolveTaxonomyParent = async (targetDiplomaId, academicGroupId, groupTopicName) => {
    const academicGroup = academicGroupId ? academicGroupFor(targetDiplomaId, academicGroupId) : null
    if (academicGroupId && !academicGroup?.id) throw new Error('Select a valid Academic Structure group.')
    const folderName = String(groupTopicName || '').trim()
    if (!folderName) throw new Error('Enter a group topic name.')

    const targetGroups = String(targetDiplomaId) === String(diplomaId)
      ? groups
      : ((await getTopicTaxonomy(targetDiplomaId))?.groups || [])
    const existing = targetGroups.find((group) => String(group.name || '').trim().toLowerCase() === folderName.toLowerCase())
    if (existing) {
      if (String(existing.status || '').toLowerCase() === 'retired') {
        throw new Error(`A retired topic group named “${existing.name}” already exists. Reactivate it or choose another group topic.`)
      }
      if (academicGroup?.id && String(existing.academic_group_id || '') !== String(academicGroup.id)) {
        return updateTaxonomyItem(existing.id, { academic_group_id: academicGroup.id })
      }
      return existing
    }

    return createTaxonomyItem({
      diploma_node_id: targetDiplomaId,
      kind: 'group',
      name: folderName,
      display_order: targetGroups.length,
      ...(academicGroup?.id ? { academic_group_id: academicGroup.id } : {}),
    })
  }

  const saveEditor = async ({ name, diploma_node_id, academic_group_id, group_topic_name, topic_names, topic_rows }) => {
    const targetDiplomaId = diploma_node_id || diplomaId
    if (editor.item?.kind === 'group') {
      const rows = Array.isArray(topic_rows) ? topic_rows : []
      await runAction(async () => {
        await updateTaxonomyItem(editor.item.id, {
          name: group_topic_name || name,
          academic_group_id: academic_group_id || null,
        })
        const existingById = new Map((editor.item.children || []).map((topic) => [String(topic.id), topic]))
        const startOrder = (editor.item.children || []).length
        let added = 0
        for (const row of rows) {
          if (row.id) {
            const previous = existingById.get(String(row.id))
            if (previous && previous.name !== row.name) {
              await updateTaxonomyItem(row.id, { name: row.name })
            }
            continue
          }
          await createTaxonomyItem({
            diploma_node_id: targetDiplomaId,
            kind: 'topic',
            name: row.name,
            parent_topic_id: editor.item.id,
            display_order: startOrder + added,
          })
          added += 1
        }
      }, 'Group topic updated.')
      return
    }
    if (editor.item) {
      await runAction(
        () => updateTaxonomyItem(editor.item.id, { name }),
        `${editor.kind === 'topic' ? 'Topic' : 'Topic group'} updated.`,
      )
      return
    }
    const names = (Array.isArray(topic_names) ? topic_names : [name]).map((item) => String(item || '').trim()).filter(Boolean)
    await runAction(async () => {
      const parent = await resolveTaxonomyParent(targetDiplomaId, academic_group_id, group_topic_name)
      const parentId = parent?.id
      if (!parentId) throw new Error('Unable to attach this topic to the selected group topic.')
      const targetGroups = String(targetDiplomaId) === String(diplomaId) ? groups : []
      const startOrder = (targetGroups.find((group) => String(group.id) === String(parentId))?.children || []).length
      for (const [index, topicName] of names.entries()) {
        await createTaxonomyItem({
          diploma_node_id: targetDiplomaId,
          kind: 'topic',
          name: topicName,
          parent_topic_id: parentId,
          display_order: startOrder + index,
        })
      }
    }, names.length > 1 ? 'Topics created.' : 'Topic created.')
    if (targetDiplomaId && String(targetDiplomaId) !== String(diplomaId)) {
      setDiplomaId(targetDiplomaId)
    }
  }

  const removeItem = async (item) => {
    const isGroup = item.kind === 'group'
    const message = isGroup
      ? `Delete “${item.name}” and every topic inside it? Topics that are already in use cannot be deleted.`
      : `Delete “${item.name}” permanently? Referenced topics cannot be deleted and should be retired instead.`
    if (!window.confirm(message)) return
    try {
      await runAction(() => deleteTaxonomyItem(item.id), `${isGroup ? 'Topic group' : 'Topic'} deleted.`)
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

  const activateGroup = async (group) => {
    if (!window.confirm(`Activate “${group.name}”? Its topics become operational. Other active groups keep their current topics.`)) return
    try {
      await runAction(() => activateTaxonomyItem(group.id), 'Topic group activated.')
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
        title="Topic Taxonomy"
        description={canManage ? 'Each topic group keeps its own topics. New topics go into upcoming groups. Activating an upcoming group does not change other active groups.' : 'Monitor taxonomy structure and Question Bank coverage without changing academic content.'}
        action={canManage ? (
          <div className="flex flex-wrap gap-2">
            <button type="button" disabled={!diplomaId || busy} onClick={() => setEditor({ kind: 'topic', diplomaId })} className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-50">Add topic <Plus size={15} /></button>
            {canUploadMaterials && (
              <button
                type="button"
                disabled={!diplomaId || busy || loading || !existingUploadTopics.length}
                onClick={() => setUploadOpen(true)}
                className="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 disabled:opacity-50"
              >
                Upload material <Upload size={14} />
              </button>
            )}
          </div>
        ) : <Pill tone="amber"><Eye size={12} className="mr-1" /> Read-only</Pill>}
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
      {!!diplomaId && !loading && !groups.length && <Panel><EmptyState icon={BookOpen} title="No topic groups yet" description={canManage ? 'Add a topic and enter a group topic name. Academic Structure group is optional.' : 'The Academic Administrator has not created this taxonomy yet.'} /></Panel>}
      {!!groups.length && <div className={`space-y-4 ${busy ? 'pointer-events-none opacity-70' : ''}`}>{groups.map((group, index) => (
        <TopicGroupCard
          key={group.id}
          group={group}
          index={index}
          total={groups.length}
          canManage={canManage}
          onAddTopic={() => {
            setEditor({
              kind: 'topic',
              diplomaId,
              parentId: group.id,
              academicGroupId: linkedAcademicGroupId(group),
              groupTopicName: group.name,
            })
          }}
          onEdit={(item) => setEditor({
            kind: item.kind,
            item,
            parentId: item.parent_topic_id,
            academicGroupId: item.kind === 'group' ? linkedAcademicGroupId(item) : linkedAcademicGroupId(group),
          })}
          academicGroupName={academicGroupNameFor(group)}
          onDelete={removeItem}
          onToggleStatus={toggleStatus}
          onActivate={() => activateGroup(group)}
          onMoveGroup={(direction) => reorder(groups, index, direction)}
          onMoveTopic={(topicIndex, direction) => reorder(group.children || [], topicIndex, direction)}
        />
      ))}</div>}

      <TopicEditor
        editor={editor}
        diplomas={diplomas}
        taxonomyGroups={groups}
        diplomaId={diplomaId}
        onClose={() => setEditor(null)}
        onSave={saveEditor}
        onAcademicGroupCreated={(group, targetDiplomaId) => {
          structure.setItems((items) => (Array.isArray(items) ? items : []).map((item) => {
            if (String(item.id) !== String(targetDiplomaId)) return item
            const current = item.groups || item.group_list || []
            if (current.some((existing) => String(existing.id) === String(group.id))) return item
            return { ...item, groups: [...current, group] }
          }))
          structure.reload()
        }}
      />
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
