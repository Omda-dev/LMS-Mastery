import { Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { createAcademicGroup, notifyAcademicStructureChanged, updateAcademicGroup, updateAcademicNode } from '../../api/portal'
import { unwrapData } from '../../api/unwrap'
import { firstInvalidTitle, TITLE_RULE_MESSAGE } from '../../utils/academicOptions'
import { Modal } from '../ui'

const trimmed = (values) => values.map((item) => item.trim()).filter(Boolean)

const firstDuplicate = (values) => {
  const seen = new Set()
  return trimmed(values).find((item) => {
    const key = item.toLowerCase()
    if (seen.has(key)) return true
    seen.add(key)
    return false
  })
}

const titles = {
  'rename-diploma': 'Edit diploma name',
  'rename-session': 'Edit session name',
  'rename-group': 'Edit group name',
  'add-sessions': 'Add sessions',
  'add-groups': 'Add groups',
  'add-courses': 'Add courses',
}

export function EditAcademicNodeForm({
  node,
  level,
  intent = 'rename',
  existingNames = [],
  existingSessionNames = [],
  existingGroupNames = [],
  existingCourseNames = [],
  onClose,
  onUpdated,
}) {
  const [title, setTitle] = useState(node.title || node.name || '')
  const [entries, setEntries] = useState([''])
  const [error, setError] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const addingSessions = intent === 'add-sessions'
  const addingGroups = intent === 'add-groups'
  const addingCourses = intent === 'add-courses'
  const adding = addingSessions || addingGroups || addingCourses
  const currentName = String(node.title || node.name || '').trim().toLowerCase()
  const fieldLabel = addingSessions ? 'session' : addingGroups ? 'group' : addingCourses ? 'course' : level
  const takenNames = addingSessions ? existingSessionNames : addingGroups ? existingGroupNames : addingCourses ? existingCourseNames : existingNames

  const submit = async (event) => {
    event.preventDefault()
    const value = title.trim()
    const names = adding ? trimmed(entries) : [value]

    if (adding && !names.length) {
      setError(`Enter at least one ${fieldLabel} name.`)
      return
    }
    if (!adding && !value) {
      setError(`Enter the ${level} name.`)
      return
    }
    if (names.some((name) => name.length > 25)) {
      setError('Names cannot exceed 25 characters.')
      return
    }
    // Only course and session titles reach the AI service, so the charset rule
    // applies to those; groups and diplomas keep their existing freedom.
    const invalidTitle = ['session', 'course', 'group'].includes(fieldLabel) ? firstInvalidTitle(names) : null
    if (invalidTitle) {
      setError(`“${invalidTitle}” — ${TITLE_RULE_MESSAGE}`)
      return
    }
    const repeated = adding ? firstDuplicate(entries) : null
    if (repeated) {
      setError(`“${repeated}” is listed more than once. Each ${fieldLabel} name must be unique.`)
      return
    }
    const taken = adding
      ? names.find((name) => takenNames.some((item) => item.toLowerCase() === name.toLowerCase()))
      : takenNames.some((name) => name.toLowerCase() === value.toLowerCase() && name.toLowerCase() !== currentName)
    if (taken) {
      setError(level === 'diploma'
        ? 'diploma already exists'
        : (typeof taken === 'string'
          ? `A ${fieldLabel} named “${taken}” already exists${addingSessions && level === 'course' ? ' in this course' : addingCourses || level === 'course' ? ' in this diploma' : ''}.`
          : `A ${level} named “${value}” already exists.`))
      return
    }

    setSubmitting(true)
    setError('')
    try {
      if (addingSessions) {
        const saved = unwrapData(await updateAcademicNode(node.id, {
          title: node.title || node.name,
          name: node.title || node.name,
          sessions: names.map((sessionTitle, index) => ({ title: sessionTitle, order: index + 1 })),
        }))
        onUpdated({
          ...saved,
          session_nodes: saved?.session_nodes,
          session_list: saved?.session_list,
          groups: node.groups || saved?.groups,
        })
      } else if (addingGroups) {
        const created = unwrapData(await createAcademicGroup({
          names,
          name: names[0],
          diploma_id: node.id,
          diploma_node_id: node.id,
        }))
        const createdGroups = Array.isArray(created)
          ? created
          : (Array.isArray(created?.items) ? created.items : created ? [created] : [])
        onUpdated({ groups: createdGroups })
      } else if (addingCourses) {
        const saved = unwrapData(await updateAcademicNode(node.id, {
          title: node.title || node.name,
          name: node.title || node.name,
          courses: names.map((courseTitle, index) => ({ title: courseTitle, order: index + 1 })),
        }))
        onUpdated(saved)
      } else if (level === 'group') {
        onUpdated(unwrapData(await updateAcademicGroup(node.id, value)))
      } else {
        onUpdated(unwrapData(await updateAcademicNode(node.id, value)))
      }
      notifyAcademicStructureChanged()
      onClose()
    } catch (requestError) {
      const message = requestError.message || `Unable to save this ${fieldLabel}.`
      setError(level === 'diploma' && /already exists/i.test(message) ? 'diploma already exists' : message)
      setSubmitting(false)
    }
  }

  return (
    <Modal title={titles[intent] || `Edit ${level} name`} onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        {adding ? (
          <div className="space-y-2">
            <div className="mb-1 flex items-center justify-between">
              <p className="text-xs font-bold capitalize text-slate-700">{fieldLabel} names</p>
              <button type="button" onClick={() => setEntries((current) => [...current, ''])} className="inline-flex items-center gap-1 text-[11px] font-bold text-slate-700">
                <Plus size={13} /> Add {fieldLabel}
              </button>
            </div>
            {entries.map((entry, index) => (
              <div key={`${fieldLabel}-${index}`} className="flex gap-2">
                <input
                  autoFocus={index === 0}
                  maxLength={25}
                  value={entry}
                  onChange={(event) => setEntries((current) => current.map((item, itemIndex) => itemIndex === index ? event.target.value : item))}
                  placeholder={`New ${fieldLabel} ${String(index + 1).padStart(2, '0')} name`}
                  className="h-10 flex-1 rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-slate-400"
                />
                {entries.length > 1 && (
                  <button type="button" onClick={() => setEntries((current) => current.filter((_, itemIndex) => itemIndex !== index))} className="grid h-10 w-10 place-items-center rounded-xl border border-slate-200 bg-white text-slate-400 hover:text-slate-700" aria-label={`Remove ${fieldLabel}`}>
                    <Trash2 size={14} />
                  </button>
                )}
              </div>
            ))}
            <p className="text-[10px] font-medium text-slate-400">
              {addingSessions && level === 'course'
                ? 'Session names only need to be unique inside this course. Other courses can reuse the same session names.'
                : addingCourses
                  ? 'Course names must be unique in this diploma.'
                  : `These names are saved only under ${addingSessions ? 'sessions' : addingCourses ? 'courses' : 'groups'} for this diploma.`}
            </p>
          </div>
        ) : (
          <label className="block text-xs font-bold capitalize text-slate-700">
            {level} name
            <input required autoFocus maxLength={25} value={title} onChange={(event) => setTitle(event.target.value)} className="mt-1.5 h-10 w-full rounded-xl border border-slate-200 px-3 text-sm outline-none focus:border-slate-400" />
            <span className="mt-1 block text-[10px] font-medium text-slate-400">{title.length}/25 characters</span>
          </label>
        )}
        {error && <p className="text-xs font-semibold text-rose-600">{error}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-700">Cancel</button>
          <button type="submit" disabled={submitting} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60">{submitting ? 'Saving…' : adding ? `Save ${fieldLabel}s` : 'Save changes'}</button>
        </div>
      </form>
    </Modal>
  )
}
