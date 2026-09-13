import { useEffect, useMemo, useState } from 'react'
import { listAcademicGroups, replaceMaterialFile, updateMaterial } from '../../api/portal'
import { groupOptions } from '../../utils/academicOptions'
import { Modal } from '../ui'

const fieldClass = 'mt-1.5 h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-slate-400'

// Must stay in step with UpdateLearningMaterialRequest
const ALLOWED_EXTENSIONS = [
  'pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx', 'csv', 'tsv',
  'json', 'yaml', 'yml', 'xml', 'ipynb', 'md', 'markdown', 'txt', 'rst',
  'py', 'java', 'cpp', 'c', 'cs', 'js', 'ts', 'jsx', 'tsx', 'go', 'rs',
  'sh', 'kt', 'swift', 'php', 'rb', 'sql', 'html', 'css',
]
const ACCEPTED = ALLOWED_EXTENSIONS.map((extension) => `.${extension}`).join(',')
const ALLOWED_EXTENSION_SET = new Set(ALLOWED_EXTENSIONS)
const MAX_MB = 50
const MAX_BYTES = MAX_MB * 1024 * 1024

export function EditMaterialForm({ material, diplomas = [], sessions = [], onClose, onUpdated }) {
  const [values, setValues] = useState({
    name: material.name || material.title || '',
    diploma: material.diploma_node_id || '',
    session: material.session_node_id || '',
    group: material.group_id || '',
  })
  const [file, setFile] = useState(null)
  const [error, setError] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [remoteGroups, setRemoteGroups] = useState([])

  useEffect(() => {
    let cancelled = false
    listAcademicGroups()
      .then((items) => { if (!cancelled) setRemoteGroups(Array.isArray(items) ? items : []) })
      .catch(() => { if (!cancelled) setRemoteGroups([]) })
    return () => { cancelled = true }
  }, [])

  const sessionChoices = useMemo(
    () => sessions.filter((item) => !values.diploma || String(item.diplomaId) === String(values.diploma)),
    [sessions, values.diploma],
  )
  const groupChoices = useMemo(
    () => groupOptions(diplomas, remoteGroups).filter((item) => !values.diploma || String(item.diploma_node_id) === String(values.diploma)),
    [diplomas, remoteGroups, values.diploma],
  )

  const change = (field) => (event) => {
    const value = event.target.value
    setValues((current) => (
      field === 'diploma'
        ? { ...current, diploma: value, session: '', group: '' }
        : { ...current, [field]: value }
    ))
  }

  const submit = async (event) => {
    event.preventDefault()
    const selectedDiploma = diplomas.find((item) => String(item.id) === String(values.diploma))
    const selectedSession = sessionChoices.find((item) => String(item.id) === String(values.session))
    const selectedGroup = groupChoices.find((item) => String(item.id) === String(values.group))
    if (!selectedDiploma?.id || !selectedSession?.id || !selectedGroup?.id) {
      setError('Diploma, session and group are required.')
      return
    }

    if (file) {
      const extension = file.name.includes('.') ? file.name.split('.').pop()?.toLowerCase() : ''
      if (!extension || !ALLOWED_EXTENSION_SET.has(extension)) {
        setError('Unsupported file format.')
        return
      }
      if (file.size > MAX_BYTES) {
        setError(`File is larger than ${MAX_MB} MB.`)
        return
      }
    }

    const fields = {
      name: values.name,
      diploma: selectedDiploma.name || selectedDiploma.title,
      session: selectedSession.title || selectedSession.name,
      group: selectedGroup.name || selectedGroup.title,
      diploma_node_id: selectedDiploma.id,
      session_node_id: selectedSession.id,
      group_id: selectedGroup.id,
    }

    setSubmitting(true)
    setError('')
    try {
      const payload = file
        ? await replaceMaterialFile(material.id, fields, file)
        : await updateMaterial(material.id, fields)
      onUpdated(payload?.data?.data ?? payload?.data)
      onClose()
    } catch (requestError) {
      setError(requestError.message || 'Unable to update this material.')
      setSubmitting(false)
    }
  }

  return (
    <Modal title="Edit learning material" onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <label className="block text-xs font-bold text-slate-700">
          Display name
          <input required maxLength={255} value={values.name} onChange={change('name')} className={fieldClass} />
        </label>
        <label className="block text-xs font-bold text-slate-700">
          Diploma
          <select required value={values.diploma} onChange={change('diploma')} className={fieldClass}>
            <option value="">Select diploma</option>
            {diplomas.map((item) => <option key={item.id || item.name} value={item.id}>{item.name || item.title}</option>)}
          </select>
        </label>
        <label className="block text-xs font-bold text-slate-700">
          Session
          <select required disabled={!values.diploma} value={values.session} onChange={change('session')} className={fieldClass}>
            <option value="">{values.diploma ? 'Select session' : 'Choose a diploma first'}</option>
            {sessionChoices.map((item) => <option key={item.id} value={item.id}>{item.title}</option>)}
          </select>
        </label>
        <label className="block text-xs font-bold text-slate-700">
          Group
          <select required disabled={!values.diploma} value={values.group} onChange={change('group')} className={fieldClass}>
            <option value="">{values.diploma ? 'Select group' : 'Choose a diploma first'}</option>
            {groupChoices.map((item) => <option key={item.id} value={item.id}>{item.name || item.title}</option>)}
          </select>
        </label>

        <div className="rounded-xl border border-dashed border-slate-300 bg-slate-50 p-3">
          <label className="block text-xs font-bold text-slate-700">
            Replace file <span className="font-medium text-slate-400">(optional)</span>
            <input
              type="file"
              accept={ACCEPTED}
              onChange={(event) => { setFile(event.target.files?.[0] || null); setError('') }}
              className="mt-1.5 w-full text-sm file:mr-3 file:rounded-lg file:border file:border-slate-200 file:bg-white file:px-3 file:py-2 file:text-xs file:font-bold file:text-slate-700"
            />
          </label>
          <p className="mt-1.5 text-[11px] leading-4 text-slate-500">
            Current file: <span className="font-semibold text-slate-600">{material.original_name || material.name}</span>
          </p>
          {file && (
            <p className="mt-1 text-[11px] font-semibold leading-4 text-amber-700">
              The old file is removed from the assistant index and the new one is re-indexed. Approval resets unless you can approve.
            </p>
          )}
        </div>

        {error && <p className="text-xs font-semibold text-rose-600">{error}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-700">Cancel</button>
          <button type="submit" disabled={submitting} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60">{submitting ? (file ? 'Uploading…' : 'Saving…') : 'Save changes'}</button>
        </div>
      </form>
    </Modal>
  )
}
