import { useEffect, useMemo, useState } from 'react'
import { listAcademicGroups, replaceMaterialFile, updateMaterial } from '../../api/portal'
import { groupOptions } from '../../utils/academicOptions'
import {
  SUPPORTED_MATERIAL_ACCEPT,
  SUPPORTED_MATERIAL_FORMATS,
  UNSUPPORTED_MATERIAL_FORMAT_MESSAGE,
  isSupportedMaterialFile,
} from '../../domain/materialFormats'
import { Modal } from '../ui'

const fieldClass = 'mt-1.5 h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-slate-400'
const disabledFieldClass = 'mt-1.5 h-10 w-full rounded-xl border border-slate-200 bg-slate-100 px-3 text-sm text-slate-500 outline-none'
const MAX_MB = 50
const MAX_BYTES = MAX_MB * 1024 * 1024
const SUPPORTED_FORMATS_LABEL = SUPPORTED_MATERIAL_FORMATS.map(({ label, extension }) => `${label} (.${extension})`).join(', ')

const diplomaOf = (diplomas, diplomaId) => diplomas.find((item) => String(item.id) === String(diplomaId))
const courseIdForSession = (diploma, sessionId) => {
  const courses = diploma?.course_nodes || []
  const match = courses.find((course) => (course.session_nodes || []).some((session) => String(session.id) === String(sessionId)))
  return match?.id ? String(match.id) : ''
}

export function EditMaterialForm({ material, diplomas = [], sessions = [], onClose, onUpdated }) {
  const displayName = material.name || material.title || material.original_name || ''
  const initialDiplomaId = String(material.diploma_node_id || '')
  const initialSessionId = String(material.session_node_id || '')
  const [values, setValues] = useState({
    diploma: initialDiplomaId,
    course: courseIdForSession(diplomaOf(diplomas, initialDiplomaId), initialSessionId),
    session: initialSessionId,
    group: material.group_id ? String(material.group_id) : '',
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

  const selectedDiploma = diplomaOf(diplomas, values.diploma)
  const courseChoices = selectedDiploma?.course_nodes || []
  const selectedCourse = courseChoices.find((item) => String(item.id) === String(values.course))
  const sessionChoices = useMemo(() => {
    if (courseChoices.length) {
      if (!values.course) return []
      return selectedCourse?.session_nodes || []
    }
    return sessions.filter((item) => !values.diploma || String(item.diplomaId) === String(values.diploma))
  }, [courseChoices.length, selectedCourse, sessions, values.course, values.diploma])
  const groupChoices = useMemo(
    () => groupOptions(diplomas, remoteGroups).filter((item) => !values.diploma || String(item.diploma_node_id) === String(values.diploma)),
    [diplomas, remoteGroups, values.diploma],
  )

  const change = (field) => (event) => {
    const value = event.target.value
    setValues((current) => {
      if (field === 'diploma') return { diploma: value, course: '', session: '', group: '' }
      if (field === 'course') return { ...current, course: value, session: '' }
      return { ...current, [field]: value }
    })
  }

  const submit = async (event) => {
    event.preventDefault()
    const selectedSession = sessionChoices.find((item) => String(item.id) === String(values.session))
    const selectedGroup = groupChoices.find((item) => String(item.id) === String(values.group))
    if (!selectedDiploma?.id) return setError('Select a diploma.')
    if (courseChoices.length && !selectedCourse?.id) return setError('Select a course.')
    if (!selectedSession?.id) return setError('Select a session.')
    if (!selectedGroup?.id) return setError('Select a group.')

    if (file) {
      if (!isSupportedMaterialFile(file)) {
        setError(UNSUPPORTED_MATERIAL_FORMAT_MESSAGE)
        return
      }
      if (file.size > MAX_BYTES) {
        setError(`File is larger than ${MAX_MB} MB.`)
        return
      }
    }

    const fields = {
      diploma: selectedDiploma.name || selectedDiploma.title,
      session: selectedSession.title || selectedSession.name,
      group: selectedGroup.name || selectedGroup.title,
      diploma_node_id: selectedDiploma.id,
      session_node_id: selectedSession.id,
      group_id: selectedGroup.id,
      ...(selectedCourse?.id ? { course_node_id: selectedCourse.id } : {}),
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
          <input disabled value={file?.name || displayName} className={disabledFieldClass} />
        </label>
        <label className="block text-xs font-bold text-slate-700">
          Diploma
          <select required value={values.diploma} onChange={change('diploma')} className={fieldClass}>
            <option value="">Select diploma</option>
            {diplomas.map((item) => <option key={item.id || item.name} value={item.id}>{item.name || item.title}</option>)}
          </select>
        </label>
        {!!courseChoices.length && (
          <label className="block text-xs font-bold text-slate-700">
            Course
            <select required disabled={!values.diploma} value={values.course} onChange={change('course')} className={fieldClass}>
              <option value="">{values.diploma ? 'Select course' : 'Choose a diploma first'}</option>
              {courseChoices.map((item) => <option key={item.id} value={item.id}>{item.title || item.name}</option>)}
            </select>
          </label>
        )}
        <label className="block text-xs font-bold text-slate-700">
          Session
          <select required disabled={courseChoices.length ? !values.course : !values.diploma} value={values.session} onChange={change('session')} className={fieldClass}>
            <option value="">{courseChoices.length ? (values.course ? 'Select session' : 'Choose a course first') : (values.diploma ? 'Select session' : 'Choose a diploma first')}</option>
            {sessionChoices.map((item) => <option key={item.id} value={item.id}>{item.title || item.name}</option>)}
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
              accept={SUPPORTED_MATERIAL_ACCEPT}
              onChange={(event) => { setFile(event.target.files?.[0] || null); setError('') }}
              className="mt-1.5 w-full text-sm file:mr-3 file:rounded-lg file:border file:border-slate-200 file:bg-white file:px-3 file:py-2 file:text-xs file:font-bold file:text-slate-700"
            />
          </label>
          <p className="mt-1.5 text-[11px] leading-4 text-slate-500">
            Current file: <span className="font-semibold text-slate-600">{file?.name || material.original_name || material.name}</span>
          </p>
          <p className="mt-1 text-[10px] leading-4 text-slate-400">Supported formats: {SUPPORTED_FORMATS_LABEL}.</p>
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
