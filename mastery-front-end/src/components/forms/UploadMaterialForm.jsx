import { useEffect, useMemo, useState } from 'react'
import { listAcademicGroups, uploadMaterial } from '../../api/portal'
import { useUser } from '../../context/UserContext'
import { groupOptions } from '../../utils/academicOptions'
import { Modal } from '../ui'

const ALL_EXTENSIONS = [
  'pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx', 'csv', 'tsv',
  'json', 'yaml', 'yml', 'xml', 'ipynb', 'md', 'markdown', 'txt', 'rst',
  'py', 'java', 'cpp', 'c', 'cs', 'js', 'ts', 'jsx', 'tsx', 'go', 'rs',
  'sh', 'kt', 'swift', 'php', 'rb', 'sql', 'html', 'css'
]
const ACCEPTED = ALL_EXTENSIONS.map((ext) => `.${ext}`).join(',')
const MAX_BYTES = 50 * 1024 * 1024
const ALLOWED_EXTENSIONS = new Set(ALL_EXTENSIONS)
const fieldClass = 'mt-1.5 h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm text-ink-950 outline-none focus:border-slate-400'
const disabledFieldClass = 'mt-1.5 h-10 w-full rounded-xl border border-slate-200 bg-slate-100 px-3 text-sm text-slate-500 outline-none cursor-not-allowed'

export const UploadMaterialForm = ({ open, onClose, onCreated, diplomas = [], sessions = [] }) => {
  const { user, activeRole } = useUser()
  const [mode, setMode] = useState('single') // 'single' | 'folder'
  const [diploma, setDiploma] = useState('')
  const [course, setCourse] = useState('')
  const [session, setSession] = useState('')
  const [group, setGroup] = useState('')
  const [groupIds, setGroupIds] = useState([])
  const [file, setFile] = useState(null)
  const [folderFiles, setFolderFiles] = useState([])
  const [error, setError] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [remoteGroups, setRemoteGroups] = useState([])

  const isAcademic = activeRole === 'academic_administrator'
  const isInstructor = activeRole === 'instructor'

  // Academic uploads a single file by drilling Diploma → Course → Session.
  const useCourseScope = isAcademic && mode === 'single'

  // A scoped instructor's diploma is fixed to their assignment; an instructor
  // with no scope picks a diploma freely (still pending academic review).
  const scopeDiplomaIds = useMemo(() => {
    if (!isInstructor) return []
    const scopes = Array.isArray(user?.academic_scopes) ? user.academic_scopes : []
    return [...new Set(scopes.map((scope) => String(scope.diploma_node_id)).filter(Boolean))]
  }, [isInstructor, user])
  const lockedDiplomaId = scopeDiplomaIds.length === 1 ? scopeDiplomaIds[0] : ''
  const diplomaLocked = Boolean(lockedDiplomaId)

  // An instructor targets one or more groups when uploading a single file.
  const instructorMultiGroup = isInstructor && mode === 'single'
  const myScopeGroups = useMemo(() => {
    if (!isInstructor || !diploma) return []
    const scopes = Array.isArray(user?.academic_scopes) ? user.academic_scopes : []
    const seen = new Set()
    return scopes
      .filter((scope) => scope.group_id && String(scope.diploma_node_id) === String(diploma))
      .filter((scope) => {
        const key = String(scope.group_id)
        if (seen.has(key)) return false
        seen.add(key)
        return true
      })
      .map((scope) => ({ id: String(scope.group_id), name: scope.group || 'Group' }))
  }, [isInstructor, diploma, user])

  useEffect(() => {
    if (open && diplomaLocked) setDiploma(lockedDiplomaId)
  }, [open, diplomaLocked, lockedDiplomaId])

  useEffect(() => {
    if (!open) return undefined
    let cancelled = false
    listAcademicGroups()
      .then((items) => { if (!cancelled) setRemoteGroups(Array.isArray(items) ? items : []) })
      .catch(() => { if (!cancelled) setRemoteGroups([]) })
    return () => { cancelled = true }
  }, [open])

  const courseChoices = useMemo(() => {
    if (!useCourseScope || !diploma) return []
    const selected = diplomas.find((item) => String(item.id) === String(diploma))
    return selected?.course_nodes || []
  }, [useCourseScope, diploma, diplomas])

  const sessionChoices = useMemo(() => {
    if (useCourseScope) {
      if (!course) return []
      const selected = courseChoices.find((item) => String(item.id) === String(course))
      return selected?.session_nodes || []
    }
    return sessions.filter((item) => !diploma || String(item.diplomaId) === String(diploma))
  }, [useCourseScope, course, courseChoices, diploma, sessions])

  const diplomaGroupOptions = useMemo(
    () => groupOptions(diplomas, remoteGroups).filter((item) => !diploma || String(item.diploma_node_id) === String(diploma)),
    [diplomas, remoteGroups, diploma],
  )
  const instructorGroupOptions = instructorMultiGroup
    ? (myScopeGroups.length ? myScopeGroups : diplomaGroupOptions)
    : []
  const instructorAutoGroup = instructorMultiGroup && instructorGroupOptions.length === 1 ? instructorGroupOptions[0] : null
  const showInstructorGroups = instructorMultiGroup && instructorGroupOptions.length > 1
  const showSingleGroupSelect = !isAcademic && !instructorMultiGroup

  const selectedGroupIds = isAcademic
    ? []
    : instructorMultiGroup
      ? (showInstructorGroups ? groupIds : (instructorAutoGroup ? [instructorAutoGroup.id] : []))
      : (group ? [group] : [])

  if (!open) return null

  const toggleGroupId = (id) => setGroupIds((current) => (
    current.includes(id) ? current.filter((entry) => entry !== id) : [...current, id]
  ))

  const resetAndClose = () => {
    setMode('single')
    setDiploma('')
    setCourse('')
    setSession('')
    setGroup('')
    setGroupIds([])
    setFile(null)
    setFolderFiles([])
    setError('')
    setSubmitting(false)
    onClose()
  }

  const handleFolderChange = (event) => {
    const rawFiles = Array.from(event.target.files || [])
    if (!rawFiles.length) {
      setFolderFiles([])
      return
    }

    const validFiles = rawFiles.filter((f) => {
      const ext = f.name.split('.').pop()?.toLowerCase()
      return ext && ALLOWED_EXTENSIONS.has(ext) && !f.name.startsWith('.')
    })

    if (!validFiles.length) {
      setError('No valid documents, slides, notebooks, code, or data files found in selected folder.')
      setFolderFiles([])
      return
    }

    setError('')
    setFolderFiles(validFiles)
  }

  const submit = async (event) => {
    event.preventDefault()
    const selectedDiploma = diplomas.find((item) => String(item.id) === String(diploma))
    const selectedCourse = courseChoices.find((item) => String(item.id) === String(course))
    const selectedSession = sessionChoices.find((item) => String(item.id) === String(session))

    if (!selectedDiploma?.id) {
      setError('Choose a diploma.')
      return
    }
    if (useCourseScope && !selectedCourse?.id) {
      setError('Choose a course.')
      return
    }
    if (mode === 'single' && !selectedSession?.id) {
      setError('Choose a session.')
      return
    }
    if (showInstructorGroups && !groupIds.length) {
      setError('Choose at least one group.')
      return
    }
    if (showSingleGroupSelect && !group) {
      setError('Choose a group.')
      return
    }

    const formData = new FormData()
    formData.append('diploma', selectedDiploma.name || selectedDiploma.title || '')
    formData.append('diploma_node_id', String(selectedDiploma.id))

    selectedGroupIds.forEach((id) => formData.append('group_ids[]', String(id)))

    if (selectedCourse?.id) {
      formData.append('course_node_id', String(selectedCourse.id))
    }

    if (selectedSession?.id) {
      formData.append('session', selectedSession.title || selectedSession.name || '')
      formData.append('session_node_id', String(selectedSession.id))
    }

    if (mode === 'single') {
      if (!file) {
        setError('Choose a learning file first.')
        return
      }
      const extension = file.name.split('.').pop()?.toLowerCase()
      if (!extension || !ALLOWED_EXTENSIONS.has(extension)) {
        setError('Unsupported file format.')
        return
      }
      if (file.size > MAX_BYTES) {
        setError('File is larger than 50 MB.')
        return
      }
      formData.append('file', file)
      formData.append('relative_paths[]', file.name)
    } else {
      if (!folderFiles.length) {
        setError('Select a valid course folder containing Module >> Session files.')
        return
      }
      folderFiles.forEach((f) => {
        formData.append('files[]', f)
        const relPath = f.webkitRelativePath || f.name
        formData.append('relative_paths[]', relPath)
      })
    }

    setSubmitting(true)
    setError('')

    try {
      const payload = await uploadMaterial(formData)
      const created = payload?.data?.data ?? payload?.data
      if (created) onCreated?.(created)
      resetAndClose()
    } catch (uploadError) {
      const fieldErrors = uploadError.errors && typeof uploadError.errors === 'object'
        ? Object.values(uploadError.errors).flat().filter(Boolean).join(' ')
        : ''
      setError(fieldErrors || uploadError.message || 'Upload failed. Please try again.')
      setSubmitting(false)
    }
  }

  const groupSatisfied = showInstructorGroups
    ? groupIds.length > 0
    : showSingleGroupSelect
      ? Boolean(group)
      : true
  const canSubmit = Boolean(
    diploma
    && groupSatisfied
    && (!useCourseScope || course)
    && (mode === 'single' ? (session && file) : folderFiles.length > 0)
  ) && !submitting

  // An upload in flight must not be interrupted. The request is already on its
  // way to the server and there is nothing to call back, so closing the modal
  // would leave the student's material half-ingested with nobody watching.
  const requestClose = () => { if (!submitting) resetAndClose() }

  return (
    <Modal title="Upload Learning Material & AI Ingestion" onClose={requestClose}>
      <form onSubmit={submit} className="space-y-4 bg-white">
        {/* Everything inside is locked while the upload runs: no changing the
            target, no swapping the file, no second submission. `contents` keeps
            the fieldset out of the layout so spacing is unchanged. */}
        <fieldset disabled={submitting} className="contents">
        {/* Upload Mode Selector */}
        <div className="flex rounded-xl border border-slate-200 p-1 bg-slate-50">
          <button
            type="button"
            onClick={() => { setMode('single'); setError('') }}
            className={`flex-1 py-1.5 text-xs font-bold rounded-lg transition-colors ${
              mode === 'single' ? 'bg-white text-ink-950 shadow-sm' : 'text-slate-500 hover:text-slate-900'
            }`}
          >
            Single File Upload
          </button>
          <button
            type="button"
            onClick={() => { setMode('folder'); setError('') }}
            className={`flex-1 py-1.5 text-xs font-bold rounded-lg transition-colors ${
              mode === 'folder' ? 'bg-white text-ink-950 shadow-sm' : 'text-slate-500 hover:text-slate-900'
            }`}
          >
            📁 Course Folder Upload (Module &gt;&gt; Sessions)
          </button>
        </div>

        <label className="block text-xs font-bold text-slate-700">
          Diploma
          {diplomaLocked ? (
            <input
              disabled
              value={diplomas.find((item) => String(item.id) === String(lockedDiplomaId))?.name
                || diplomas.find((item) => String(item.id) === String(lockedDiplomaId))?.title
                || user?.academic_scopes?.find((scope) => String(scope.diploma_node_id) === String(lockedDiplomaId))?.diploma
                || 'Your assigned diploma'}
              className={disabledFieldClass}
            />
          ) : (
            <select required value={diploma} onChange={(event) => { setDiploma(event.target.value); setCourse(''); setSession(''); setGroup(''); setGroupIds([]) }} className={fieldClass}>
              <option value="">Select diploma</option>
              {diplomas.map((item) => <option key={item.id || item.name} value={item.id}>{item.name || item.title}</option>)}
            </select>
          )}
        </label>

        {useCourseScope && (
          <label className="block text-xs font-bold text-slate-700">
            Course
            <select required disabled={!diploma} value={course} onChange={(event) => { setCourse(event.target.value); setSession('') }} className={fieldClass}>
              <option value="">{diploma ? 'Select course' : 'Choose a diploma first'}</option>
              {courseChoices.map((item) => <option key={item.id} value={item.id}>{item.title || item.name}</option>)}
            </select>
            {diploma && !courseChoices.length && <span className="mt-1 block text-[11px] font-semibold text-amber-700">This diploma has no courses yet. Add courses in Academic Structure.</span>}
          </label>
        )}

        {mode === 'single' ? (
          <label className="block text-xs font-bold text-slate-700">
            Session
            <select required disabled={useCourseScope ? !course : !diploma} value={session} onChange={(event) => setSession(event.target.value)} className={fieldClass}>
              <option value="">{useCourseScope ? (course ? 'Select session' : 'Choose a course first') : (diploma ? 'Select session' : 'Choose a diploma first')}</option>
              {sessionChoices.map((item) => <option key={item.id} value={item.id}>{item.title || item.name}</option>)}
            </select>
          </label>
        ) : (
          <label className="block text-xs font-bold text-slate-400">
            Session <span className="font-normal text-slate-400">(Auto-detected from course subfolders)</span>
            <select disabled value="" className={disabledFieldClass}>
              <option value="">✨ Auto-detected from subfolders (e.g. Session 1, Session 2)</option>
            </select>
          </label>
        )}

        {showSingleGroupSelect && (
          <label className="block text-xs font-bold text-slate-700">
            Group
            <select required name="group_id" disabled={!diploma} value={group} onChange={(event) => setGroup(event.target.value)} className={fieldClass}>
              <option value="">{diploma ? 'Select group' : 'Choose a diploma first'}</option>
              {diplomaGroupOptions.map((item) => <option key={item.id} value={item.id}>{item.name || item.title}</option>)}
            </select>
          </label>
        )}
        {showInstructorGroups && (
          <div className="block text-xs font-bold text-slate-700">
            Groups
            <div className="mt-1.5 space-y-1.5 rounded-xl border border-slate-200 bg-white p-3">
              {instructorGroupOptions.map((item) => (
                <label key={item.id} className="flex items-center gap-2 text-xs font-semibold text-slate-700">
                  <input type="checkbox" checked={groupIds.includes(item.id)} onChange={() => toggleGroupId(item.id)} />
                  {item.name || item.title}
                </label>
              ))}
            </div>
            <span className="mt-1 block text-[10px] font-medium text-slate-400">The file is uploaded to each selected group.</span>
          </div>
        )}
        {showSingleGroupSelect && diploma && !diplomaGroupOptions.length && <p className="text-[11px] font-semibold text-amber-700">This diploma has no groups yet. Create a group first, then upload.</p>}
        {instructorMultiGroup && instructorAutoGroup && <p className="text-[11px] font-semibold text-slate-500">Uploading to your group: <span className="text-ink-950">{instructorAutoGroup.name}</span></p>}
        {instructorMultiGroup && diploma && !instructorGroupOptions.length && <p className="text-[11px] font-semibold text-amber-700">No groups available on this diploma — the material will be uploaded without a group.</p>}
        {isAcademic && diploma && <p className="text-[11px] font-semibold text-slate-500">This material will be available to every group in the diploma.</p>}

        {mode === 'single' ? (
          <label className="block text-xs font-bold text-slate-700">
            Select File
            <input required type="file" accept={ACCEPTED} onChange={(event) => { setFile(event.target.files?.[0] || null); setError('') }} className="mt-1.5 w-full text-sm file:mr-3 file:rounded-lg file:border file:border-slate-200 file:bg-white file:px-3 file:py-2 file:text-xs file:font-bold file:text-slate-700" />
          </label>
        ) : (
          <label className="block text-xs font-bold text-slate-700">
            Select Course Directory (Module &gt;&gt; Session &gt;&gt; Files)
            <input
              required
              type="file"
              webkitdirectory="true"
              directory="true"
              multiple
              onChange={handleFolderChange}
              className="mt-1.5 w-full text-sm file:mr-3 file:rounded-lg file:border file:border-slate-200 file:bg-white file:px-3 file:py-2 file:text-xs file:font-bold file:text-slate-700"
            />
            {folderFiles.length > 0 && (
              <p className="mt-1 text-[11px] font-bold text-emerald-700">
                ✅ Selected {folderFiles.length} valid course file(s) for AI ingestion.
              </p>
            )}
          </label>
        )}

        <p className="text-[11px] text-slate-500">
          Supported Formats: PDF, Word (DOC/DOCX), PowerPoint (PPT/PPTX), Excel (XLS/XLSX), CSV/TSV, JSON/YAML/XML, Jupyter Notebooks (.ipynb), Markdown (.md), Plain Text & Source Code files.
        </p>

        {error && <p className="text-xs font-semibold text-rose-600">{error}</p>}
        <div className="flex justify-end gap-2 pt-1">
          <button
            type="button"
            disabled={submitting}
            onClick={requestClose}
            className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 disabled:cursor-not-allowed disabled:opacity-50"
          >
            Cancel
          </button>
          <button type="submit" disabled={!canSubmit} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60">
            {submitting ? 'Uploading & Ingesting AI…' : 'Upload & Process AI'}
          </button>
        </div>
        </fieldset>
      </form>
    </Modal>
  )
}
