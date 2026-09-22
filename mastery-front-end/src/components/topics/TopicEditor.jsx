import { Plus, Trash2 } from 'lucide-react'
import { useEffect, useMemo, useState } from 'react'
import { createAcademicGroup, notifyAcademicStructureChanged } from '../../api/portal'
import { unwrapRecord } from '../../api/unwrap'
import { firstInvalidTitle, TITLE_RULE_MESSAGE } from '../../utils/academicOptions'
import { Modal } from '../ui'

const diplomaLabel = (item) => item?.name || item?.title || 'Diploma'
const groupName = (group) => group?.name || group?.title || 'Group'
const groupEnded = (group) => {
  const status = String(group?.status || '').toLowerCase()
  return status === 'end' || status === 'completed' || status === 'cancelled'
}
const academicGroupsForDiploma = (diplomas, diplomaId) => {
  const diploma = (diplomas || []).find((item) => String(item.id) === String(diplomaId))
  return diploma?.groups || diploma?.group_list || []
}
const emptyTopicRow = () => ({ id: '', name: '' })
const topicRowsFrom = (editor) => {
  const item = editor?.item
  if (item?.kind === 'group') {
    const children = item.children || []
    return children.length ? children.map((topic) => ({ id: String(topic.id), name: topic.name || '' })) : [emptyTopicRow()]
  }
  if (item?.kind === 'topic') return [{ id: String(item.id || ''), name: item.name || '' }]
  return [emptyTopicRow()]
}

export function TopicEditor({ editor, diplomas = [], taxonomyGroups = [], diplomaId = '', onClose, onSave, onAcademicGroupCreated }) {
  const [topicRows, setTopicRows] = useState([emptyTopicRow()])
  const [groupTopicName, setGroupTopicName] = useState('')
  const [formDiplomaId, setFormDiplomaId] = useState('')
  const [academicGroupId, setAcademicGroupId] = useState('')
  const [courseId, setCourseId] = useState('')
  const [sessionId, setSessionId] = useState('')
  const [addingGroup, setAddingGroup] = useState(false)
  const [newGroupName, setNewGroupName] = useState('')
  const [creatingGroup, setCreatingGroup] = useState(false)
  const [error, setError] = useState('')
  const [submitting, setSubmitting] = useState(false)

  const isTopic = editor?.kind === 'topic'
  const isEditing = Boolean(editor?.item)
  const isEditingGroup = isEditing && editor?.item?.kind === 'group'
  const isEditingTopic = isEditing && isTopic
  const showComposer = (!isEditing && isTopic) || isEditingGroup
  const retiredGroup = String(editor?.item?.status || '').toLowerCase() === 'retired'

  const currentTaxonomyGroup = useMemo(() => {
    const parentId = editor?.item?.parent_topic_id || editor?.parentId
    return (taxonomyGroups || []).find((group) => String(group.id) === String(parentId))
      || (taxonomyGroups || []).find((group) => String(group.id) === String(editor?.item?.id))
  }, [editor, taxonomyGroups])

  useEffect(() => {
    setTopicRows(topicRowsFrom(editor))
    setGroupTopicName(editor?.item?.kind === 'group' ? (editor?.item?.name || '') : (editor?.groupTopicName || currentTaxonomyGroup?.name || ''))
    setFormDiplomaId(String(editor?.item?.diploma_node_id || editor?.diplomaId || diplomaId || ''))
    setAcademicGroupId(String(editor?.academicGroupId || editor?.item?.academic_group_id || ''))
    setCourseId(String(editor?.courseNodeId || editor?.item?.course_node_id || ''))
    setSessionId(String(editor?.sessionNodeId || editor?.item?.session_node_id || ''))
    setAddingGroup(false)
    setNewGroupName('')
    setError('')
    setSubmitting(false)
  }, [currentTaxonomyGroup, diplomaId, editor])

  const selectableGroups = useMemo(
    () => academicGroupsForDiploma(diplomas, formDiplomaId).filter((group) => !groupEnded(group)),
    [diplomas, formDiplomaId],
  )
  const linkedAcademicGroup = selectableGroups.find((group) => String(group.id) === String(academicGroupId))
    || academicGroupsForDiploma(diplomas, formDiplomaId).find((group) => String(group.id) === String(academicGroupId))
  const selectedDiploma = useMemo(
    () => (diplomas || []).find((item) => String(item.id) === String(formDiplomaId)),
    [diplomas, formDiplomaId],
  )
  const courseChoices = selectedDiploma?.course_nodes || []
  const selectedCourse = courseChoices.find((item) => String(item.id) === String(courseId))
  const sessionChoices = selectedCourse?.session_nodes || []

  useEffect(() => {
    if (isEditingTopic || !academicGroupId) return
    if (selectableGroups.some((group) => String(group.id) === String(academicGroupId))) return
    if (linkedAcademicGroup) return
    setAcademicGroupId('')
  }, [academicGroupId, isEditingTopic, linkedAcademicGroup, selectableGroups])

  if (!editor) return null

  const createStructureGroup = async () => {
    const cleanGroupName = newGroupName.trim()
    if (!formDiplomaId) return setError('Select a diploma first.')
    if (!cleanGroupName) return setError('Enter a group name.')
    if (cleanGroupName.length > 25) return setError('Group names cannot exceed 25 characters.')
    if (firstInvalidTitle([cleanGroupName])) return setError(TITLE_RULE_MESSAGE)
    const taken = selectableGroups.some((group) => String(groupName(group)).trim().toLowerCase() === cleanGroupName.toLowerCase())
    if (taken) return setError(`A group named “${cleanGroupName}” already exists for this diploma.`)
    setCreatingGroup(true)
    setError('')
    try {
      const group = unwrapRecord(await createAcademicGroup({
        name: cleanGroupName,
        names: [cleanGroupName],
        diploma_id: formDiplomaId,
        diploma_node_id: formDiplomaId,
      }))
      if (!group?.id) throw new Error('Unable to create this group.')
      notifyAcademicStructureChanged()
      onAcademicGroupCreated?.(group, formDiplomaId)
      setAcademicGroupId(String(group.id))
      setAddingGroup(false)
      setNewGroupName('')
    } catch (requestError) {
      setError(requestError.message || 'Unable to create this group.')
    } finally {
      setCreatingGroup(false)
    }
  }

  const submit = async (event) => {
    event.preventDefault()
    const rows = topicRows.map((row) => ({ id: row.id, name: String(row.name || '').trim() }))
    const namedRows = rows.filter((row) => row.name)
    const names = namedRows.map((row) => row.name)
    const cleanGroupTopic = groupTopicName.trim()
    const duplicate = names.find((item, index) => names.some((other, otherIndex) => otherIndex !== index && other.toLowerCase() === item.toLowerCase()))
    if (!isEditing && !formDiplomaId) return setError('Select a diploma.')
    if (!isEditing && !courseId) return setError('Choose a course.')
    if (!isEditing && !sessionId) return setError('Choose a session.')
    if (showComposer && !cleanGroupTopic) return setError('Enter a group topic name.')
    if (isTopic && !namedRows.length) return setError('Enter at least one topic name.')
    if (isEditingGroup && rows.some((row) => row.id && !row.name)) return setError('Existing topics cannot be blank. Remove is only for new rows.')
    if (duplicate) return setError(`“${duplicate}” is listed more than once.`)
    if (names.some((item) => item.length > 120) || cleanGroupTopic.length > 120) return setError('The name cannot exceed 120 characters.')

    setSubmitting(true)
    setError('')
    try {
      await onSave({
        name: isTopic ? names[0] : cleanGroupTopic,
        topic_names: !isEditing && isTopic ? names : undefined,
        topic_rows: isEditingGroup ? namedRows : undefined,
        group_topic_name: showComposer ? cleanGroupTopic : undefined,
        diploma_node_id: formDiplomaId,
        academic_group_id: showComposer ? (academicGroupId || null) : undefined,
        course_node_id: courseId || null,
        session_node_id: sessionId || null,
      })
      onClose()
    } catch (requestError) {
      setError(requestError.message || 'Unable to save this item.')
      setSubmitting(false)
    }
  }

  const title = isEditing
    ? `Edit ${isTopic ? 'topic' : 'group topic'}`
    : 'Add topic'

  return (
    <Modal title={title} onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <label className="block text-xs font-bold text-slate-700">
          Diploma
          <select
            value={formDiplomaId}
            disabled={isEditing || submitting}
            onChange={(event) => { setFormDiplomaId(event.target.value); setAcademicGroupId(''); setCourseId(''); setSessionId(''); setError('') }}
            className="mt-1.5 h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-slate-400 disabled:bg-slate-50 disabled:text-slate-500"
          >
            <option value="">{diplomas.length ? 'Select diploma' : 'No diplomas'}</option>
            {diplomas.map((diploma) => <option key={diploma.id} value={diploma.id}>{diplomaLabel(diploma)}</option>)}
          </select>
        </label>

        <label className="block text-xs font-bold text-slate-700">
          Course
          <select
            value={courseId}
            disabled={submitting || !formDiplomaId}
            onChange={(event) => { setCourseId(event.target.value); setSessionId(''); setError('') }}
            className="mt-1.5 h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-slate-400 disabled:bg-slate-50 disabled:text-slate-500"
          >
            <option value="">{formDiplomaId ? 'Select course' : 'Choose a diploma first'}</option>
            {courseChoices.map((course) => <option key={course.id} value={course.id}>{course.title || course.name}</option>)}
          </select>
          {formDiplomaId && !courseChoices.length && <span className="mt-1 block text-[11px] font-semibold text-amber-700">This diploma has no courses yet. Add them in Academic Structure.</span>}
        </label>

        <label className="block text-xs font-bold text-slate-700">
          Session
          <select
            value={sessionId}
            disabled={submitting || !courseId}
            onChange={(event) => { setSessionId(event.target.value); setError('') }}
            className="mt-1.5 h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-slate-400 disabled:bg-slate-50 disabled:text-slate-500"
          >
            <option value="">{courseId ? 'Select session' : 'Choose a course first'}</option>
            {sessionChoices.map((session) => <option key={session.id} value={session.id}>{session.title || session.name}</option>)}
          </select>
          <span className="mt-1 block text-[10px] font-medium text-slate-400">Instructor and student see this topic in the same diploma and session they are assigned to.</span>
        </label>

        {showComposer && (
          <>
            <div>
              <div className="mb-1.5 flex items-center justify-between gap-2">
                <p className="text-xs font-bold text-slate-700">Group <span className="font-medium text-slate-400">(optional)</span></p>
                <button
                  type="button"
                  disabled={!formDiplomaId || submitting || creatingGroup || retiredGroup}
                  onClick={() => { setAddingGroup((open) => !open); setError('') }}
                  className="inline-flex items-center gap-1 text-[11px] font-bold text-teal-700 disabled:opacity-50"
                >
                  Add topic group <Plus size={13} />
                </button>
              </div>
              <select
                value={academicGroupId}
                disabled={submitting || !formDiplomaId || retiredGroup}
                onChange={(event) => setAcademicGroupId(event.target.value)}
                className="h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-slate-400 disabled:bg-slate-50"
              >
                <option value="">{selectableGroups.length ? 'Select group (optional)' : 'No groups for this diploma'}</option>
                {linkedAcademicGroup && !selectableGroups.some((group) => String(group.id) === String(linkedAcademicGroup.id)) && (
                  <option value={linkedAcademicGroup.id}>{groupName(linkedAcademicGroup)}</option>
                )}
                {selectableGroups.map((group) => <option key={group.id} value={group.id}>{groupName(group)}</option>)}
              </select>
              <p className="mt-1 text-[10px] font-medium text-slate-400">
                {linkedAcademicGroup
                  ? `Linked academic group: ${groupName(linkedAcademicGroup)}.`
                  : 'Optional. Pick an Academic Structure group for this diploma, or leave empty.'}
              </p>
              {addingGroup && (
                <div className="mt-2 flex gap-2">
                  <input
                    maxLength={25}
                    value={newGroupName}
                    onChange={(event) => setNewGroupName(event.target.value)}
                    placeholder="New group name"
                    className="h-10 min-w-0 flex-1 rounded-xl border border-slate-200 px-3 text-sm outline-none focus:border-slate-400"
                  />
                  <button type="button" disabled={creatingGroup} onClick={createStructureGroup} className="h-10 shrink-0 rounded-xl bg-ink-900 px-3 text-[11px] font-bold text-white disabled:opacity-50">
                    {creatingGroup ? 'Adding…' : 'Save group'}
                  </button>
                </div>
              )}
            </div>

            <div className="rounded-xl border border-slate-200 p-3">
              <label className="block text-xs font-bold text-slate-700">
                Group topic
                <input
                  maxLength={120}
                  value={groupTopicName}
                  onChange={(event) => setGroupTopicName(event.target.value)}
                  placeholder="Topic group name"
                  className="mt-1.5 h-10 w-full rounded-xl border border-slate-200 px-3 text-sm outline-none focus:border-slate-400"
                />
                <span className="mt-1 block text-[10px] font-medium text-slate-400">This name is the parent for the topics created inside it. {groupTopicName.length}/120</span>
              </label>
              <div className="mt-3">
                <div className="mb-1.5 flex items-center justify-between gap-2">
                  <p className="text-xs font-bold text-slate-700">Topics</p>
                  <button
                    type="button"
                    disabled={retiredGroup}
                    onClick={() => setTopicRows((current) => [...current, emptyTopicRow()])}
                    className="inline-flex items-center gap-1 text-[11px] font-bold text-teal-700 disabled:opacity-50"
                  >
                    Add topic <Plus size={13} />
                  </button>
                </div>
                <div className="space-y-2">
                  {topicRows.map((row, index) => (
                    <div key={row.id || `new-${index}`} className="flex gap-2">
                      <input
                        autoFocus={index === 0 && !isEditing}
                        maxLength={120}
                        value={row.name}
                        onChange={(event) => setTopicRows((current) => current.map((item, itemIndex) => itemIndex === index ? { ...item, name: event.target.value } : item))}
                        placeholder={`Topic ${String(index + 1).padStart(2, '0')} name`}
                        className="h-10 min-w-0 flex-1 rounded-xl border border-slate-200 px-3 text-sm outline-none focus:border-slate-400"
                      />
                      {!row.id && topicRows.length > 1 && (
                        <button type="button" onClick={() => setTopicRows((current) => current.filter((_, itemIndex) => itemIndex !== index))} className="grid h-10 w-10 shrink-0 place-items-center rounded-xl border border-slate-200 text-rose-600">
                          <Trash2 size={14} />
                        </button>
                      )}
                    </div>
                  ))}
                </div>
              </div>
            </div>
          </>
        )}

        {isEditingTopic && (
          <>
            <label className="block text-xs font-bold text-slate-700">
              Group topic
              <input disabled value={currentTaxonomyGroup?.name || 'Current group topic'} className="mt-1.5 h-10 w-full rounded-xl border border-slate-200 bg-slate-50 px-3 text-sm text-slate-500" />
            </label>
            <label className="block text-xs font-bold text-slate-700">
              Topics
              <input
                autoFocus
                maxLength={120}
                value={topicRows[0]?.name || ''}
                onChange={(event) => setTopicRows([{ ...topicRows[0], name: event.target.value }])}
                className="mt-1.5 h-10 w-full rounded-xl border border-slate-200 px-3 text-sm outline-none focus:border-slate-400"
              />
              <span className="mt-1 block text-[10px] font-medium text-slate-400">{(topicRows[0]?.name || '').length}/120 characters</span>
            </label>
          </>
        )}

        {error && <p className="text-xs font-semibold text-rose-600">{error}</p>}
        <div className="flex justify-end gap-2 pt-1">
          <button type="button" onClick={onClose} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-700">Cancel</button>
          <button type="submit" disabled={submitting} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60">{submitting ? 'Saving…' : 'Save'}</button>
        </div>
      </form>
    </Modal>
  )
}
