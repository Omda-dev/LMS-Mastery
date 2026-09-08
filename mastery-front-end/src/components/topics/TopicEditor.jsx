import { useEffect, useState } from 'react'
import { Modal } from '../ui'

export function TopicEditor({ editor, groups, onClose, onSave }) {
  const [name, setName] = useState('')
  const [parentId, setParentId] = useState('')
  const [error, setError] = useState('')
  const [submitting, setSubmitting] = useState(false)

  useEffect(() => {
    setName(editor?.item?.name || '')
    setParentId(editor?.parentId || editor?.item?.parent_topic_id || '')
    setError('')
    setSubmitting(false)
  }, [editor])

  if (!editor) return null

  const isTopic = editor.kind === 'topic'
  const isEditing = Boolean(editor.item)

  const submit = async (event) => {
    event.preventDefault()
    const cleanName = name.trim()
    if (!cleanName) return setError('Enter a name.')
    if (cleanName.length > 120) return setError('The name cannot exceed 120 characters.')
    if (isTopic && !parentId) return setError('Select a topic group.')

    setSubmitting(true)
    setError('')
    try {
      await onSave({ name: cleanName, parent_topic_id: isTopic ? parentId : undefined })
      onClose()
    } catch (requestError) {
      setError(requestError.message || 'Unable to save this item.')
      setSubmitting(false)
    }
  }

  return (
    <Modal title={`${isEditing ? 'Edit' : 'Add'} ${isTopic ? 'topic' : 'topic group'}`} onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <label className="block text-xs font-bold text-slate-700">
          Name
          <input autoFocus maxLength={120} value={name} onChange={(event) => setName(event.target.value)} className="mt-1.5 h-10 w-full rounded-xl border border-slate-200 px-3 text-sm outline-none focus:border-slate-400" />
          <span className="mt-1 block text-[10px] font-medium text-slate-400">{name.length}/120 characters</span>
        </label>
        {isTopic && (
          <label className="block text-xs font-bold text-slate-700">
            Topic group
            <select value={parentId} onChange={(event) => setParentId(event.target.value)} className="mt-1.5 h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-slate-400">
              <option value="">Select group</option>
              {groups.filter((group) => group.status === 'active').map((group) => <option key={group.id} value={group.id}>{group.name}</option>)}
            </select>
          </label>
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
