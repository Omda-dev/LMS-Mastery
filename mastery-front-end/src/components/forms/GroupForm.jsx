import { Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { createAcademicGroup, notifyAcademicStructureChanged } from '../../api/portal'
import { unwrapData } from '../../api/unwrap'
import { firstInvalidTitle, TITLE_RULE_MESSAGE } from '../../utils/academicOptions'
import { Modal } from '../ui'

const trimmedNames = (values) => values.map((item) => item.trim()).filter(Boolean)

const duplicateName = (values) => {
  const seen = new Set()
  return trimmedNames(values).find((item) => {
    const key = item.toLowerCase()
    if (seen.has(key)) return true
    seen.add(key)
    return false
  })
}

export const GroupForm = ({ open, onClose, onCreated, diplomas = [] }) => {
  const [diplomaId, setDiplomaId] = useState('')
  const [names, setNames] = useState([''])
  const [error, setError] = useState('')
  const [submitting, setSubmitting] = useState(false)

  if (!open) return null

  const resetAndClose = () => {
    setDiplomaId('')
    setNames([''])
    setError('')
    setSubmitting(false)
    onClose()
  }

  const submit = async (event) => {
    event.preventDefault()
    const groupNames = trimmedNames(names)
    const diploma = diplomas.find((item) => item.id === diplomaId)
    const existingNames = (diploma?.groups || diploma?.group_list || []).map((item) => String(item.name || item.title || '').trim().toLowerCase()).filter(Boolean)
    const repeated = duplicateName(names)
    const taken = groupNames.find((name) => existingNames.includes(name.toLowerCase()))
    if (!diplomaId) {
      setError('Choose the diploma these groups belong to.')
      return
    }
    if (!groupNames.length) {
      setError('Enter at least one group name.')
      return
    }
    if (groupNames.some((name) => name.length > 25)) {
      setError('Group names cannot exceed 25 characters.')
      return
    }
    const invalidTitle = firstInvalidTitle(groupNames)
    if (invalidTitle) {
      setError(`“${invalidTitle}” — ${TITLE_RULE_MESSAGE}`)
      return
    }
    if (repeated) {
      setError(`“${repeated}” is listed more than once. Each group name must be unique.`)
      return
    }
    if (taken) {
      setError(`A group named “${taken}” already exists for this diploma.`)
      return
    }

    setSubmitting(true)
    setError('')
    try {
      const created = unwrapData(await createAcademicGroup({
        names: groupNames,
        name: groupNames[0],
        diploma_id: diplomaId,
        diploma_node_id: diplomaId,
      }))
      const createdGroups = Array.isArray(created)
        ? created
        : (Array.isArray(created?.items) ? created.items : created ? [created] : [])
      createdGroups.forEach((group) => onCreated(group))
      notifyAcademicStructureChanged()
      resetAndClose()
    } catch (requestError) {
      setError(requestError.message || 'Unable to create these groups.')
      setSubmitting(false)
    }
  }

  return (
    <Modal title="Add groups" onClose={resetAndClose}>
      <form onSubmit={submit} className="space-y-4 bg-white">
        <label className="block text-xs font-bold text-slate-700">
          Diploma
          <select
            required
            value={diplomaId}
            onChange={(event) => setDiplomaId(event.target.value)}
            className="mt-1.5 h-11 w-full appearance-none rounded-xl border border-slate-200 bg-white px-3 pr-9 text-sm font-semibold text-ink-950 outline-none transition focus:border-mint-400 focus:ring-4 focus:ring-teal-500/5"
          >
            <option value="">{diplomas.length ? 'Choose diploma' : 'No diplomas yet'}</option>
            {diplomas.map((diploma) => (
              <option key={diploma.id} value={diploma.id}>{diploma.name || diploma.title}</option>
            ))}
          </select>
        </label>
        <div className="space-y-2">
          <div className="mb-1 flex items-center justify-between">
            <p className="text-xs font-bold text-slate-700">Group names</p>
            <button type="button" onClick={() => setNames((current) => [...current, ''])} className="inline-flex items-center gap-1 text-[11px] font-bold text-slate-700">
              <Plus size={13} /> Add group
            </button>
          </div>
          {names.map((name, index) => (
            <div key={index} className="flex gap-2">
              <input
                maxLength={25}
                value={name}
                onChange={(event) => setNames((current) => current.map((item, itemIndex) => itemIndex === index ? event.target.value : item))}
                placeholder={`Group ${String(index + 1).padStart(2, '0')} name`}
                className="h-10 flex-1 rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-slate-400"
              />
              {names.length > 1 && (
                <button type="button" onClick={() => setNames((current) => current.filter((_, itemIndex) => itemIndex !== index))} className="grid h-10 w-10 place-items-center rounded-xl border border-slate-200 bg-white text-slate-400 hover:text-slate-700" aria-label="Remove group">
                  <Trash2 size={14} />
                </button>
              )}
            </div>
          ))}
          <p className="text-[10px] font-medium text-slate-400">Each name is limited to 25 characters. Names must be unique on the selected diploma.</p>
        </div>
        {!diplomas.length && <p className="text-xs font-semibold text-amber-700">Create a diploma first, then you can attach groups to it.</p>}
        {error && <p className="text-xs font-semibold text-rose-600">{error}</p>}
        <div className="flex justify-end gap-2 pt-1">
          <button type="button" onClick={resetAndClose} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700">Cancel</button>
          <button type="submit" disabled={submitting || !diplomas.length} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60">{submitting ? 'Saving…' : names.filter((item) => item.trim()).length > 1 ? 'Save groups' : 'Save group'}</button>
        </div>
      </form>
    </Modal>
  )
}
