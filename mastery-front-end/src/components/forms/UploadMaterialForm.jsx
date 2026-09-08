import { useEffect, useMemo, useState } from 'react'
import { listAcademicGroups, uploadMaterial } from '../../api/portal'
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
  const [mode, setMode] = useState('single') // 'single' | 'folder'
  const [diploma, setDiploma] = useState('')
  const [session, setSession] = useState('')
  const [group, setGroup] = useState('')
  const [file, setFile] = useState(null)
  const [folderFiles, setFolderFiles] = useState([])
  const [error, setError] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [remoteGroups, setRemoteGroups] = useState([])

  useEffect(() => {
    if (!open) return undefined
    let cancelled = false
    listAcademicGroups()
      .then((items) => { if (!cancelled) setRemoteGroups(Array.isArray(items) ? items : []) })
      .catch(() => { if (!cancelled) setRemoteGroups([]) })
    return () => { cancelled = true }
  }, [open])

  const sessionChoices = useMemo(
    () => sessions.filter((item) => !diploma || String(item.diplomaId) === String(diploma)),
    [diploma, sessions],
  )
  const groupChoices = useMemo(
    () => groupOptions(diplomas, remoteGroups).filter((item) => !diploma || String(item.diploma_node_id) === String(diploma)),
    [diploma, diplomas, remoteGroups],
  )

  if (!open) return null

  const resetAndClose = () => {
    setMode('single')
    setDiploma('')
    setSession('')
    setGroup('')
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
    const selectedSession = sessionChoices.find((item) => String(item.id) === String(session))
    const selectedGroup = groupChoices.find((item) => String(item.id) === String(group))

    if (!selectedDiploma?.id) {
      setError('Choose a diploma.')
      return
    }
    if (mode === 'single' && !selectedSession?.id) {
      setError('Choose a session.')
      return
    }
    if (!selectedGroup?.id) {
      setError('Choose a group.')
      return
    }

    const formData = new FormData()
    formData.append('diploma', selectedDiploma.name || selectedDiploma.title || '')
    formData.append('group', selectedGroup.name || selectedGroup.title || '')
    formData.append('diploma_node_id', String(selectedDiploma.id))
    formData.append('group_id', String(selectedGroup.id))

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

  const canSubmit = Boolean(
    diploma && group && (mode === 'single' ? (session && file) : folderFiles.length > 0)
  ) && !submitting

  return (
    <Modal title="Upload Learning Material & AI Ingestion" onClose={resetAndClose}>
      <form onSubmit={submit} className="space-y-4 bg-white">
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
          <select required value={diploma} onChange={(event) => { setDiploma(event.target.value); setSession(''); setGroup('') }} className={fieldClass}>
            <option value="">Select diploma</option>
            {diplomas.map((item) => <option key={item.id || item.name} value={item.id}>{item.name || item.title}</option>)}
          </select>
        </label>

        {mode === 'single' ? (
          <label className="block text-xs font-bold text-slate-700">
            Session
            <select required disabled={!diploma} value={session} onChange={(event) => setSession(event.target.value)} className={fieldClass}>
              <option value="">{diploma ? 'Select session' : 'Choose a diploma first'}</option>
              {sessionChoices.map((item) => <option key={item.id} value={item.id}>{item.title}</option>)}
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

        <label className="block text-xs font-bold text-slate-700">
          Group
          <select required name="group_id" disabled={!diploma} value={group} onChange={(event) => setGroup(event.target.value)} className={fieldClass}>
            <option value="">{diploma ? 'Select group' : 'Choose a diploma first'}</option>
            {groupChoices.map((item) => <option key={item.id} value={item.id}>{item.name || item.title}</option>)}
          </select>
        </label>
        {diploma && !groupChoices.length && <p className="text-[11px] font-semibold text-amber-700">This diploma has no groups yet. Create a group first, then upload.</p>}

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
          <button type="button" onClick={resetAndClose} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700">Cancel</button>
          <button type="submit" disabled={!canSubmit} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60">
            {submitting ? 'Uploading & Ingesting AI…' : 'Upload & Process AI'}
          </button>
        </div>
      </form>
    </Modal>
  )
}
