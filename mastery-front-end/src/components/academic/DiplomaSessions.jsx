import { ChevronDown, Pencil, Plus, Trash2, Users } from 'lucide-react'
import { useState } from 'react'
import { deleteAcademicGroup, deleteAcademicNode, reviewAcademicNodeDeletion, updateAcademicGroup } from '../../api/portal'
import { unwrapData } from '../../api/unwrap'
import { CAPABILITY, itemAllows } from '../../context/permissions'
import { useUser } from '../../context/UserContext'
import { EditAcademicNodeForm } from './EditAcademicNodeForm'

const actionBtn = 'inline-flex shrink-0 items-center gap-1 rounded-xl border border-slate-200 px-3 py-2 text-[11px] font-bold text-slate-700'

const groupLifecycle = (status) => {
  const value = String(status || '').toLowerCase()
  if (value === 'end' || value === 'completed' || value === 'cancelled') return 'end'
  if (value === 'upcoming' || value === 'start' || value === 'planned') return 'upcoming'
  return 'active'
}

const groupLifecycleClass = {
  upcoming: 'bg-amber-50 text-amber-700',
  active: 'bg-emerald-50 text-emerald-700',
  end: 'bg-slate-100 text-slate-500',
}

const groupLifecycleLabel = {
  upcoming: 'Upcoming',
  active: 'Active',
  end: 'End',
}

const mergeNodesById = (current = [], incoming = []) => {
  const incomingById = new Map(incoming.map((node) => [String(node.id), node]))
  const kept = current
    .filter((node) => incomingById.has(String(node.id)))
    .map((node) => {
      const next = incomingById.get(String(node.id))
      return {
        ...node,
        ...next,
        session_nodes: Array.isArray(next.session_nodes)
          ? mergeNodesById(node.session_nodes || [], next.session_nodes)
          : (node.session_nodes || []),
      }
    })
  const existingIds = new Set(current.map((node) => String(node.id)))
  return [...kept, ...incoming.filter((node) => !existingIds.has(String(node.id)))]
}

const formatGroupCreatedAt = (value) => {
  if (!value) return ''
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return ''
  return date.toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' })
}

export function DiplomaSessions({ item, canManage = false, siblingDiplomaNames = [], onChanged, onDeleted }) {
  const { can } = useUser()
  const [open, setOpen] = useState(false)
  const [groupsOpen, setGroupsOpen] = useState(false)
  const [editing, setEditing] = useState(null)
  const [busyId, setBusyId] = useState(null)
  const [error, setError] = useState('')
  const sessionNodes = item.session_nodes || (item.session_list || []).map((title, index) => ({ id: `${item.id}-session-${index}`, title, permissions: item.permissions || {} }))
  const courseNodes = item.course_nodes || []
  const groups = item.groups || item.group_list || []
  const canEdit = canManage || itemAllows(item.permissions?.update, CAPABILITY.STRUCTURE_UPDATE, can)
  const canDelete = canManage || itemAllows(item.permissions?.delete, CAPABILITY.STRUCTURE_DELETE, can)
  const canReviewDeletion = item.deletion_status === 'requested' && (canManage || item.permissions?.review_deletion)
  const handleUpdated = (result) => {
    if (!result) return
    if (editing?.intent === 'add-groups') {
      const created = Array.isArray(result.groups) ? result.groups : []
      onChanged?.({
        ...item,
        groups: [...groups, ...created.filter((group) => !groups.some((entry) => entry.id && entry.id === group.id))],
      })
      return
    }
    if (editing?.intent === 'add-sessions') {
      onChanged?.({
        ...item,
        ...result,
        name: item.name,
        title: item.title,
        groups,
        course_nodes: Array.isArray(result.course_nodes)
          ? mergeNodesById(courseNodes, result.course_nodes)
          : item.course_nodes,
        session_nodes: result.session_nodes || item.session_nodes,
        session_list: result.session_list || item.session_list,
      })
      return
    }
    if (editing?.intent === 'add-courses' || editing?.intent === 'add-course-and-session') {
      onChanged?.({
        ...item,
        ...result,
        name: item.name,
        title: item.title,
        groups,
        course_nodes: mergeNodesById(courseNodes, result.course_nodes || []),
        session_nodes: result.session_nodes || item.session_nodes,
        session_list: result.session_list || item.session_list,
      })
      return
    }
    if (editing?.intent === 'rename-course') {
      const updatedCourse = (result.course_nodes || []).find((course) => String(course.id) === String(editing.node.id))
      const nextTitle = updatedCourse?.title || updatedCourse?.name || result.title || result.name || editing.node.title
      onChanged?.({
        ...item,
        course_nodes: courseNodes.map((course) => (
          String(course.id) === String(editing.node.id)
            ? { ...course, ...updatedCourse, title: nextTitle, name: nextTitle }
            : course
        )),
      })
      return
    }
    if (editing?.intent === 'rename-session') {
      const nextTitle = result.title || result.name || editing.node.title
      onChanged?.({
        ...item,
        course_nodes: courseNodes.map((course) => ({
          ...course,
          session_nodes: (course.session_nodes || []).map((session) => (
            String(session.id) === String(editing.node.id)
              ? { ...session, title: nextTitle, name: nextTitle }
              : session
          )),
        })),
        session_nodes: (item.session_nodes || []).map((session) => (
          String(session.id) === String(editing.node.id)
            ? { ...session, title: nextTitle, name: nextTitle }
            : session
        )),
        session_list: (item.session_list || []).map((title, index) => (
          String((item.session_nodes || [])[index]?.id) === String(editing.node.id) ? nextTitle : title
        )),
      })
      return
    }
    if (editing?.level === 'group' || (result?.id && groups.some((group) => group.id === result.id))) {
      onChanged?.({
        ...item,
        groups: groups.map((group) => (
          group.id === result.id
            ? { ...group, ...result, name: result.name || result.title || group.name }
            : group
        )),
      })
      return
    }
    onChanged?.({
      ...item,
      ...result,
      name: result.name || result.title || item.name,
      title: result.title || result.name || item.title,
      groups: result.groups || item.groups,
      course_nodes: Array.isArray(result.course_nodes)
        ? mergeNodesById(courseNodes, result.course_nodes)
        : item.course_nodes,
      session_nodes: result.session_nodes || item.session_nodes,
      session_list: result.session_list || item.session_list,
    })
  }

  const applyGroupChange = (result) => {
    if (!result?.id) return
    onChanged?.({
      ...item,
      groups: groups.map((group) => (
        group.id === result.id
          ? { ...group, ...result, name: result.name || result.title || group.name }
          : group
      )),
    })
  }

  const setGroupStatus = async (group, status) => {
    if (!group.id || busyId === group.id || String(group.status) === status) return
    if (status === 'active' && group.can_activate === false) {
      setError('This group can only be Active when it has at least 1 instructor and 2 students.')
      return
    }
    if ((group.can_activate === true || groupLifecycle(group.status) === 'active') && status !== 'end') {
      setError('Once this group is Active, the only allowed status is End.')
      return
    }
    if (groupLifecycle(group.status) === 'end' && status !== 'end') {
      setError('An ended group cannot be changed back to Upcoming or Active.')
      return
    }
    setBusyId(group.id)
    setError('')
    try {
      applyGroupChange(unwrapData(await updateAcademicGroup(group.id, { status })))
    } catch (requestError) {
      setError(requestError.message || 'Unable to update this group status.')
    } finally {
      setBusyId(null)
    }
  }

  const removeGroup = async (group) => {
    if (!group.id || !window.confirm(`Delete group “${group.name || group.title}”? This cannot be undone.`)) return
    setBusyId(group.id)
    setError('')
    try {
      await deleteAcademicGroup(group.id)
      onChanged?.({
        ...item,
        groups: groups.filter((entry) => entry.id !== group.id),
      })
    } catch (requestError) {
      setError(requestError.message || 'Unable to delete this group.')
    } finally {
      setBusyId(null)
    }
  }

  const remove = async (node, level) => {
    const message = level === 'diploma'
      ? `Delete “${item.name || item.title}” and everything under it? This cannot be undone.`
      : `Delete ${level} “${node.title || node.name}”? This cannot be undone.`
    if (!window.confirm(message)) return

    setBusyId(node.id)
    setError('')
    try {
      const payload = await deleteAcademicNode(node.id)
      const result = payload?.data?.data ?? payload?.data
      if (level === 'diploma' && result?.deleted) onDeleted?.(node.id)
      else if (result) {
        onChanged?.({
          ...item,
          ...result,
          course_nodes: Array.isArray(result.course_nodes)
            ? mergeNodesById(courseNodes, result.course_nodes)
            : item.course_nodes,
        })
      }
    } catch (requestError) {
      setError(requestError.message || `Unable to delete this ${level}.`)
    } finally {
      setBusyId(null)
    }
  }

  const review = async (node, level, decision) => {
    setBusyId(node.id)
    setError('')
    try {
      const payload = await reviewAcademicNodeDeletion(node.id, decision)
      const result = payload?.data?.data ?? payload?.data
      if (level === 'diploma' && result?.deleted) onDeleted?.(node.id)
      else if (result) {
        onChanged?.({
          ...item,
          ...result,
          course_nodes: Array.isArray(result.course_nodes)
            ? mergeNodesById(courseNodes, result.course_nodes)
            : item.course_nodes,
        })
      }
    } catch (requestError) {
      setError(requestError.message || 'Unable to review this deletion request.')
    } finally {
      setBusyId(null)
    }
  }

  const renderSessionRow = (session, displayIndex, keyPrefix = '') => {
    const sessionEdit = canManage || itemAllows(session.permissions?.update, CAPABILITY.STRUCTURE_UPDATE, can)
    const sessionDelete = canManage || itemAllows(session.permissions?.delete, CAPABILITY.STRUCTURE_DELETE, can)
    const sessionReview = session.deletion_status === 'requested' && (canManage || session.permissions?.review_deletion)
    return (
      <li key={`${keyPrefix}${session.id || `${session.title}-${displayIndex}`}`} className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700">
        <span>Session {String(displayIndex + 1).padStart(2, '0')} — {session.title || session.name}</span>
        <span className="flex flex-wrap gap-2">
          {sessionEdit && <button type="button" onClick={() => setEditing({ node: session, level: 'session', intent: 'rename-session' })} className="inline-flex shrink-0 items-center gap-1 text-[11px] font-bold text-slate-600"><Pencil size={12} /> Edit</button>}
          {sessionReview ? (
            <>
              <button type="button" disabled={busyId === session.id} onClick={() => review(session, 'session', 'approve')} className="text-[11px] font-bold text-rose-700">Approve</button>
              <button type="button" disabled={busyId === session.id} onClick={() => review(session, 'session', 'reject')} className="text-[11px] font-bold text-slate-600">Reject</button>
            </>
          ) : session.deletion_status === 'requested' ? (
            <span className="text-[11px] font-bold text-amber-700">Pending</span>
          ) : sessionDelete && (
            <button type="button" disabled={busyId === session.id} onClick={() => remove(session, 'session')} className="inline-flex shrink-0 items-center gap-1 text-[11px] font-bold text-rose-700"><Trash2 size={12} /> Delete</button>
          )}
        </span>
      </li>
    )
  }

  return (
    <div className="rounded-xl border border-slate-200 bg-white px-4 py-3">
      <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div className="min-w-0">
          <p className="text-sm font-bold text-ink-950">{item.name || item.title}</p>
          <p className="mt-1 text-xs text-slate-500">
            {courseNodes.length ? `${courseNodes.length} courses · ` : ''}
            {sessionNodes.length ? `${sessionNodes.length} sessions` : 'No sessions'}
            {' · '}
            {groups.length ? `${groups.length} groups` : 'No groups'}
          </p>
        </div>
        <div className="flex flex-wrap justify-end gap-2">
          {canReviewDeletion ? (
            <>
              <button type="button" disabled={busyId === item.id} onClick={() => review(item, 'diploma', 'approve')} className="inline-flex shrink-0 items-center rounded-xl bg-rose-700 px-3 py-2 text-[11px] font-bold text-white">Approve delete</button>
              <button type="button" disabled={busyId === item.id} onClick={() => review(item, 'diploma', 'reject')} className={actionBtn}>Reject</button>
            </>
          ) : item.deletion_status === 'requested' ? (
            <span className="inline-flex shrink-0 items-center rounded-xl bg-amber-50 px-3 py-2 text-[11px] font-bold text-amber-700">Deletion pending</span>
          ) : canDelete && (
            <button type="button" disabled={busyId === item.id} onClick={() => remove(item, 'diploma')} className="inline-flex shrink-0 items-center gap-1 rounded-xl border border-rose-200 px-3 py-2 text-[11px] font-bold text-rose-700"><Trash2 size={13} /> Delete</button>
          )}
          <button type="button" onClick={() => setOpen((value) => !value)} className={actionBtn}>
            <ChevronDown size={14} className={open ? 'rotate-180' : ''} />
            {open ? 'Hide sessions' : 'Show sessions'}
          </button>
          <button type="button" onClick={() => setGroupsOpen((value) => !value)} className={actionBtn}>
            <Users size={13} />
            {groupsOpen ? 'Hide groups' : 'Show groups'}
          </button>
        </div>
      </div>
      {error && <p className="mt-3 rounded-lg bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">{error}</p>}
      {open && courseNodes.length > 0 && (
        <div className="mt-3 space-y-3 border-t border-slate-200 pt-3">
          {canEdit && (
            <div className="flex justify-end">
              <button type="button" onClick={() => { setOpen(true); setEditing({ node: item, level: 'diploma', intent: 'add-courses' }) }} className="inline-flex items-center gap-1 text-[11px] font-bold text-teal-700">
                <Plus size={12} /> Add course
              </button>
            </div>
          )}
          {courseNodes.map((course, courseIndex) => {
            const courseEdit = canManage || itemAllows(course.permissions?.update, CAPABILITY.STRUCTURE_UPDATE, can)
            const courseDelete = canManage || itemAllows(course.permissions?.delete, CAPABILITY.STRUCTURE_DELETE, can)
            const courseSessions = course.session_nodes || []
            return (
              <div key={course.id || `course-${courseIndex}`} className="rounded-xl border border-slate-200 bg-slate-50/60 px-3 py-2.5">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <p className="text-xs font-bold text-ink-950">Course {String(courseIndex + 1).padStart(2, '0')} — {course.title || course.name}</p>
                  <span className="flex flex-wrap gap-2">
                    {courseEdit && <button type="button" onClick={() => setEditing({ node: course, level: 'course', intent: 'rename-course' })} className="inline-flex shrink-0 items-center gap-1 text-[11px] font-bold text-slate-600"><Pencil size={12} /> Edit</button>}
                    {courseEdit && <button type="button" onClick={() => setEditing({ node: course, level: 'course', intent: 'add-sessions' })} className="inline-flex shrink-0 items-center gap-1 text-[11px] font-bold text-teal-700"><Plus size={12} /> Add session</button>}
                    {course.deletion_status === 'requested' ? (
                      <span className="text-[11px] font-bold text-amber-700">Deletion pending</span>
                    ) : courseDelete && (
                      <button type="button" disabled={busyId === course.id} onClick={() => remove(course, 'course')} className="inline-flex shrink-0 items-center gap-1 text-[11px] font-bold text-rose-700"><Trash2 size={12} /> Delete</button>
                    )}
                  </span>
                </div>
                <ul className="mt-2 space-y-2">
                  {courseSessions.length
                    ? courseSessions.map((session, sessionIndex) => renderSessionRow(session, sessionIndex, `${course.id}-`))
                    : <li className="text-xs text-slate-500">No sessions in this course yet.</li>}
                </ul>
              </div>
            )
          })}
        </div>
      )}
      {open && courseNodes.length === 0 && sessionNodes.length === 0 && (
        <div className="mt-3 space-y-3 border-t border-slate-200 pt-3">
          <p className="text-xs text-slate-500">No courses or sessions in this diploma yet.</p>
          {canEdit && (
            <div className="flex justify-end">
              <button type="button" onClick={() => { setOpen(true); setEditing({ node: item, level: 'diploma', intent: 'add-course-and-session' }) }} className="inline-flex items-center gap-1 text-[11px] font-bold text-teal-700">
                <Plus size={12} /> Add course and session
              </button>
            </div>
          )}
        </div>
      )}
      {open && courseNodes.length === 0 && sessionNodes.length > 0 && (
        <ul className="mt-3 space-y-2 border-t border-slate-200 pt-3">
          {canEdit && (
            <li className="flex justify-end">
              <button type="button" onClick={() => { setOpen(true); setEditing({ node: item, level: 'diploma', intent: 'add-sessions' }) }} className="inline-flex items-center gap-1 text-[11px] font-bold text-teal-700">
                <Plus size={12} /> Add session
              </button>
            </li>
          )}
          {sessionNodes.map((session, index) => renderSessionRow(session, index))}
        </ul>
      )}
      {groupsOpen && (
        <ul className="mt-3 space-y-2 border-t border-slate-200 pt-3">
          {canEdit && (
            <li className="flex justify-end">
              <button type="button" onClick={() => { setGroupsOpen(true); setEditing({ node: item, level: 'diploma', intent: 'add-groups' }) }} className="inline-flex items-center gap-1 text-[11px] font-bold text-teal-700">
                <Plus size={12} /> Add group
              </button>
            </li>
          )}
          {groups.length ? groups.map((group) => {
            const status = groupLifecycle(group.status)
            const staffed = group.can_activate === true || status === 'active'
            const lockToEnd = staffed || status === 'end'
            return (
            <li key={group.id || group.name} className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-semibold text-slate-700">
              <span className="min-w-0">
                <span className="inline-flex items-center gap-2"><Users size={13} className="text-slate-400" />{group.name || group.title}</span>
                {formatGroupCreatedAt(group.created_at) && (
                  <span className="mt-1 block text-[10px] font-medium text-slate-400">Created {formatGroupCreatedAt(group.created_at)}</span>
                )}
                {status !== 'end' && group.can_activate === false && (
                  <span className="mt-1 block text-[10px] font-medium text-amber-600">Needs 1 instructor and 2 students to become Active.</span>
                )}
              </span>
              <span className="flex flex-wrap items-center gap-2">
                {canEdit && <button type="button" onClick={() => setEditing({ node: group, level: 'group', intent: 'rename-group' })} className="inline-flex shrink-0 items-center gap-1 text-[11px] font-bold text-slate-600"><Pencil size={12} /> Edit</button>}
                {canEdit && lockToEnd ? (
                  <>
                    <span className={`rounded-full px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide ${groupLifecycleClass[status]}`}>
                      {groupLifecycleLabel[status]}
                    </span>
                    {status !== 'end' && (
                      <select
                        disabled={busyId === group.id}
                        value=""
                        onChange={(event) => setGroupStatus(group, event.target.value)}
                        className="h-8 rounded-full border-0 bg-slate-100 px-2.5 text-[10px] font-bold uppercase tracking-wide text-slate-600 outline-none disabled:opacity-50"
                        aria-label={`Change status for ${group.name || group.title}`}
                      >
                        <option value="" disabled>Change</option>
                        <option value="end">End</option>
                      </select>
                    )}
                  </>
                ) : canEdit ? (
                  <select
                    disabled={busyId === group.id}
                    value={status}
                    onChange={(event) => setGroupStatus(group, event.target.value)}
                    className={`h-8 rounded-full border-0 px-2.5 text-[10px] font-bold uppercase tracking-wide outline-none disabled:opacity-50 ${groupLifecycleClass[status]}`}
                    aria-label={`Status for ${group.name || group.title}`}
                  >
                    <option value="upcoming">Upcoming</option>
                    <option value="end">End</option>
                  </select>
                ) : (
                  <span className={`rounded-full px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide ${groupLifecycleClass[status]}`}>
                    {groupLifecycleLabel[status]}
                  </span>
                )}
                {canDelete && (
                  <button type="button" disabled={busyId === group.id} onClick={() => removeGroup(group)} className="inline-flex shrink-0 items-center gap-1 text-[11px] font-bold text-rose-700 disabled:opacity-50"><Trash2 size={12} /> Delete</button>
                )}
              </span>
            </li>
            )
          }) : <li className="text-xs text-slate-500">No groups added yet.</li>}
        </ul>
      )}
      {editing && (
        <EditAcademicNodeForm
          node={editing.node}
          level={editing.level}
          intent={editing.intent || 'rename'}
          existingNames={
            editing.level === 'group'
              ? groups.map((group) => group.name || group.title || '').filter(Boolean)
              : editing.level === 'diploma'
                ? siblingDiplomaNames
                : editing.level === 'course'
                  ? courseNodes.map((course) => course.title || course.name || '').filter(Boolean)
                  : editing.level === 'session'
                    ? (
                      courseNodes.find((course) => (course.session_nodes || []).some((session) => session.id === editing.node.id))?.session_nodes
                      || sessionNodes.filter((session) => !courseNodes.some((course) => (course.session_nodes || []).some((courseSession) => courseSession.id === session.id)))
                    ).map((session) => session.title || session.name || '').filter(Boolean)
                    : []
          }
          existingSessionNames={
            editing.intent === 'add-sessions' && editing.level === 'course'
              ? (editing.node.session_nodes || []).map((session) => session.title || session.name || '').filter(Boolean)
              : sessionNodes
                .filter((session) => !courseNodes.some((course) => (course.session_nodes || []).some((courseSession) => courseSession.id === session.id)))
                .map((session) => session.title || session.name || '').filter(Boolean)
          }
          existingGroupNames={groups.map((group) => group.name || group.title || '').filter(Boolean)}
          existingCourseNames={courseNodes.map((course) => course.title || course.name || '').filter(Boolean)}
          onClose={() => setEditing(null)}
          onUpdated={handleUpdated}
        />
      )}
    </div>
  )
}
