import { File, FileCode, FileSpreadsheet, FileText, FileType, Presentation } from 'lucide-react'
import { useEffect, useMemo, useState } from 'react'
import { listAcademicGroups, uploadMaterial } from '../../api/portal'
import { useUser } from '../../context/UserContext'
import { groupOptions } from '../../utils/academicOptions'
import {
  SUPPORTED_MATERIAL_ACCEPT,
  SUPPORTED_MATERIAL_FORMATS,
  UNSUPPORTED_MATERIAL_FORMAT_MESSAGE,
  describeFolderSelection,
  folderSessionCountMismatchMessage,
  extensionOf,
  isSupportedMaterialFile,
  sortFolderFilesForSessions,
} from '../../domain/materialFormats'
import { Modal } from '../ui'

const MAX_BYTES = 50 * 1024 * 1024
const fieldClass = 'mt-1.5 h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm text-ink-950 outline-none focus:border-slate-400'
const disabledFieldClass = 'mt-1.5 h-10 w-full rounded-xl border border-slate-200 bg-slate-100 px-3 text-sm text-slate-500 outline-none cursor-not-allowed'
const cancelButtonClass = 'rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 disabled:cursor-not-allowed disabled:opacity-50'
const primaryButtonClass = 'rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60'
const groupIsActive = (item) => String(item?.status || '').toLowerCase() === 'active'
const NO_ACTIVE_GROUP_MESSAGE = 'Materials can only be uploaded to an Active group. The group needs 1 instructor and 2 students first.'

const FORMAT_ICONS = { pdf: FileText, docx: FileType, pptx: Presentation, xlsx: FileSpreadsheet, txt: File, md: FileCode }

const formatFileSize = (bytes) => {
  if (!Number.isFinite(bytes)) return ''
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`
}

// Compact "Diploma › Course › Session" breadcrumb used on the confirmation step.
const contextBreadcrumb = (selectedDiploma, selectedCourse, selectedSession) => (
  [selectedDiploma?.name || selectedDiploma?.title, selectedCourse?.title || selectedCourse?.name, selectedSession?.title || selectedSession?.name]
    .filter(Boolean)
    .join(' › ')
)

const SupportedFormatsGrid = () => (
  <div>
    <p className="text-xs font-bold text-slate-700">Supported learning material formats</p>
    <div className="mt-1.5 grid grid-cols-2 gap-1.5">
      {SUPPORTED_MATERIAL_FORMATS.map(({ label, extension }) => {
        const Icon = FORMAT_ICONS[extension]
        return (
          <div key={extension} className="flex items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1.5">
            <Icon size={14} className="shrink-0 text-slate-400" />
            <span className="text-[11px] font-bold text-slate-700">{label}</span>
            <span className="ml-auto text-[10px] font-semibold text-slate-400">.{extension}</span>
          </div>
        )
      })}
    </div>
    <p className="mt-1.5 text-[11px] text-slate-500">
      Only the formats above can be uploaded. Supported files are stored and then processed for AI search and retrieval.
    </p>
  </div>
)

const ProcessingExplainer = ({ needsApproval }) => (
  <div className="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5">
    <p className="text-[11px] font-bold text-slate-700">What happens after you upload</p>
    <ol className="mt-1 space-y-0.5 text-[11px] text-slate-500">
      <li>1. The file is stored in the material library.</li>
      {needsApproval ? (
        <li>2. Academic or Content Review must approve it before it is indexed for AI.</li>
      ) : (
        <li>2. It is indexed for AI immediately — no separate approval step.</li>
      )}
    </ol>
    {needsApproval ? (
      <p className="mt-1 text-[10px] text-slate-400">Students and the assistant cannot use the file until it is approved.</p>
    ) : (
      <p className="mt-1 text-[10px] text-slate-400">AI ingestion can occasionally fail — the material's status reflects that if it happens.</p>
    )}
  </div>
)

const materialFileKey = (value) => String(value || '').trim().toLowerCase()
const materialAlreadyStored = (existingMaterials, fileName) => {
  const key = materialFileKey(fileName)
  if (!key) return false
  return existingMaterials.some((item) => (
    materialFileKey(item?.original_name) === key
    || materialFileKey(item?.name) === key
    || materialFileKey(item?.title) === key
  ))
}

export const UploadMaterialForm = ({
  open,
  onClose,
  onCreated,
  diplomas = [],
  sessions = [],
  existingMaterials = [],
  taxonomyMode = false,
  fixedDiplomaId = '',
  topicGroups = [],
}) => {
  const { user, activeRole } = useUser()
  const [step, setStep] = useState('form') // 'form' | 'confirm'
  const [mode, setMode] = useState('single') // 'single' | 'folder'
  const [diploma, setDiploma] = useState('')
  const [course, setCourse] = useState('')
  const [session, setSession] = useState('')
  const [group, setGroup] = useState('')
  const [groupIds, setGroupIds] = useState([])
  const [file, setFile] = useState(null)
  const [folderFiles, setFolderFiles] = useState([])
  const [folderSkipped, setFolderSkipped] = useState([])
  const [topicId, setTopicId] = useState('')
  const [error, setError] = useState('')
  const [ingestionWarning, setIngestionWarning] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [remoteGroups, setRemoteGroups] = useState([])

  const isAcademic = activeRole === 'academic_administrator'
  const isInstructor = activeRole === 'instructor'

  // Both roles pick a course first so sessions are only that course's sessions.
  // Folder files then map one-to-one onto those sessions.
  const needsCourse = !taxonomyMode
  const useCourseScope = !taxonomyMode && mode === 'single'

  // A scoped instructor's diploma is fixed to their assignment. Upload is
  // unavailable until Academic Administration assigns at least one diploma.
  const scopeDiplomaIds = useMemo(() => {
    if (!isInstructor) return []
    const scopes = Array.isArray(user?.academic_scopes) ? user.academic_scopes : []
    return [...new Set(scopes.map((scope) => String(scope.diploma_node_id)).filter(Boolean))]
  }, [isInstructor, user])
  const lockedDiplomaId = taxonomyMode
    ? String(fixedDiplomaId || '')
    : (scopeDiplomaIds.length === 1 ? scopeDiplomaIds[0] : '')
  const diplomaLocked = Boolean(lockedDiplomaId)
  const taxonomyTopics = useMemo(
    () => topicGroups.flatMap((group) => (
      String(group.status || '').toLowerCase() === 'retired'
        ? []
        : (group.children || [])
          .filter((topic) => String(topic.status || 'active').toLowerCase() !== 'retired')
          .map((topic) => ({
            id: String(topic.id),
            name: topic.name,
            groupName: group.name,
          }))
    )),
    [topicGroups],
  )
  const selectedTopic = useMemo(
    () => taxonomyTopics.find((topic) => topic.id === String(topicId)),
    [taxonomyTopics, topicId],
  )

  // An instructor targets one or more assigned groups on a single-file upload.
  // Academic chooses one or more diploma groups so the file appears only there.
  const instructorMultiGroup = isInstructor && mode === 'single' && !taxonomyMode
  const academicMultiGroup = isAcademic && !taxonomyMode
  const myScopeGroups = useMemo(() => {
    if (!isInstructor || !diploma) return []
    const scopes = Array.isArray(user?.academic_scopes) ? user.academic_scopes : []
    const known = groupOptions(diplomas, remoteGroups)
    const seen = new Set()
    return scopes
      .filter((scope) => scope.group_id && String(scope.diploma_node_id) === String(diploma))
      .filter((scope) => {
        const key = String(scope.group_id)
        if (seen.has(key)) return false
        seen.add(key)
        return true
      })
      .map((scope) => {
        const match = known.find((item) => String(item.id) === String(scope.group_id))
        return { id: String(scope.group_id), name: scope.group || match?.name || 'Group', status: match?.status || scope.status || '' }
      })
  }, [isInstructor, diploma, user, diplomas, remoteGroups])

  useEffect(() => {
    if (open && diplomaLocked) setDiploma(lockedDiplomaId)
    if (open && taxonomyMode) {
      setMode('single')
      setTopicId('')
    }
  }, [open, diplomaLocked, lockedDiplomaId, taxonomyMode])

  useEffect(() => {
    if (open && isInstructor && diplomas.length === 0 && scopeDiplomaIds.length === 0) onClose()
  }, [open, isInstructor, diplomas.length, scopeDiplomaIds.length, onClose])

  useEffect(() => {
    if (!open || taxonomyMode) return undefined
    let cancelled = false
    listAcademicGroups()
      .then((items) => { if (!cancelled) setRemoteGroups(Array.isArray(items) ? items : []) })
      .catch(() => { if (!cancelled) setRemoteGroups([]) })
    return () => { cancelled = true }
  }, [open, taxonomyMode])

  const courseChoices = useMemo(() => {
    if (!needsCourse || !diploma) return []
    const selected = diplomas.find((item) => String(item.id) === String(diploma))
    return selected?.course_nodes || []
  }, [needsCourse, diploma, diplomas])

  const sessionChoices = useMemo(() => {
    if (needsCourse) {
      if (!course) return []
      const selected = courseChoices.find((item) => String(item.id) === String(course))
      return [...(selected?.session_nodes || [])].sort((left, right) => {
        const created = String(left.created_at || '').localeCompare(String(right.created_at || ''))
        if (created !== 0) return created
        return String(left.title || left.name || '').localeCompare(String(right.title || right.name || ''), undefined, { numeric: true, sensitivity: 'base' })
      })
    }
    return sessions.filter((item) => !diploma || String(item.diplomaId) === String(diploma))
  }, [needsCourse, course, courseChoices, diploma, sessions])

  const diplomaGroupOptions = useMemo(
    () => groupOptions(diplomas, remoteGroups)
      .filter((item) => !diploma || String(item.diploma_node_id) === String(diploma))
      .filter(groupIsActive),
    [diplomas, remoteGroups, diploma],
  )
  const instructorGroupOptions = instructorMultiGroup
    ? (myScopeGroups.length ? myScopeGroups.filter(groupIsActive) : diplomaGroupOptions)
    : []
  const academicGroupOptions = academicMultiGroup ? diplomaGroupOptions : []
  const instructorAutoGroup = instructorMultiGroup && instructorGroupOptions.length === 1 ? instructorGroupOptions[0] : null
  const academicAutoGroup = academicMultiGroup && academicGroupOptions.length === 1 ? academicGroupOptions[0] : null
  const showInstructorGroups = instructorMultiGroup && instructorGroupOptions.length > 1
  const showAcademicGroups = academicMultiGroup && academicGroupOptions.length > 1
  const showSingleGroupSelect = !taxonomyMode && !isAcademic && !instructorMultiGroup

  const selectedGroupIds = taxonomyMode
    ? []
    : academicMultiGroup
      ? (showAcademicGroups ? groupIds : (academicAutoGroup ? [academicAutoGroup.id] : []))
      : instructorMultiGroup
        ? (showInstructorGroups ? groupIds : (instructorAutoGroup ? [instructorAutoGroup.id] : []))
        : (group ? [group] : [])
  const selectedGroupLabels = selectedGroupIds
    .map((id) => [...academicGroupOptions, ...instructorGroupOptions, ...diplomaGroupOptions].find((item) => String(item.id) === String(id)))
    .filter(Boolean)
    .map((item) => item.name || item.title)
    .filter(Boolean)

  const selectedDiploma = useMemo(() => diplomas.find((item) => String(item.id) === String(diploma)), [diplomas, diploma])
  const selectedCourse = useMemo(() => courseChoices.find((item) => String(item.id) === String(course)), [courseChoices, course])
  const selectedSession = useMemo(() => sessionChoices.find((item) => String(item.id) === String(session)), [sessionChoices, session])

  if (!open || (isInstructor && diplomas.length === 0 && scopeDiplomaIds.length === 0)) return null

  const toggleGroupId = (id) => setGroupIds((current) => (
    current.includes(id) ? current.filter((entry) => entry !== id) : [...current, id]
  ))

  const resetAndClose = () => {
    setStep('form')
    setMode('single')
    setDiploma('')
    setCourse('')
    setSession('')
    setGroup('')
    setGroupIds([])
    setTopicId('')
    setFile(null)
    setFolderFiles([])
    setFolderSkipped([])
    setError('')
    setIngestionWarning('')
    setSubmitting(false)
    onClose()
  }

  const handleFolderChange = (event) => {
    const rawFiles = Array.from(event.target.files || [])
    if (!rawFiles.length) {
      setFolderFiles([])
      setFolderSkipped([])
      return
    }

    const { supported, skipped } = describeFolderSelection(rawFiles)
    const ordered = sortFolderFilesForSessions(supported)

    if (!ordered.length) {
      setError('No supported learning-material files were found in this folder.')
      setFolderFiles([])
      setFolderSkipped(skipped)
      return
    }

    setFolderFiles(ordered)
    setFolderSkipped(skipped)
    setError('')
  }

  // Validates the current selection and, if it's all valid, moves to the
  // in-modal confirmation step — no network request happens yet.
  const proceedToConfirm = (event) => {
    event.preventDefault()

    if (!selectedDiploma?.id) {
      setError('Choose a diploma.')
      return
    }
    if (taxonomyMode && !selectedTopic?.id) {
      setError('Choose the topic this material belongs to.')
      return
    }
    if (needsCourse && !selectedCourse?.id) {
      setError('Choose a course.')
      return
    }
    if (!taxonomyMode && mode === 'single' && !selectedSession?.id) {
      setError('Choose a session.')
      return
    }
    if (!taxonomyMode && !selectedGroupIds.length) {
      setError(NO_ACTIVE_GROUP_MESSAGE)
      return
    }
    if ((showInstructorGroups || showAcademicGroups) && !groupIds.length) {
      setError('Choose at least one group.')
      return
    }
    if (academicMultiGroup && !selectedGroupIds.length) {
      setError('Choose at least one group. The material will appear only in the selected groups.')
      return
    }
    if (showSingleGroupSelect && !group) {
      setError('Choose a group.')
      return
    }

    if (mode === 'single') {
      if (!file) {
        setError('Choose a learning file first.')
        return
      }
      if (!isSupportedMaterialFile(file)) {
        setError(UNSUPPORTED_MATERIAL_FORMAT_MESSAGE)
        return
      }
      if (file.size > MAX_BYTES) {
        setError('File is larger than 50 MB.')
        return
      }
      if (materialAlreadyStored(existingMaterials, file.name)) {
        setError('already exists')
        return
      }
    } else if (!folderFiles.length) {
      setError('No supported learning-material files were found in this folder.')
      return
    } else if (!sessionChoices.length) {
      setError('This course has no sessions. Add sessions in Academic Structure first.')
      return
    } else if (folderFiles.length !== sessionChoices.length) {
      setError(folderSessionCountMismatchMessage(folderFiles.length, sessionChoices.length))
      return
    } else {
      const duplicateInFolder = folderFiles.find((item, index) => folderFiles.some((other, otherIndex) => otherIndex !== index && materialFileKey(other.name) === materialFileKey(item.name)))
      const alreadyStored = folderFiles.find((item) => materialAlreadyStored(existingMaterials, item.name))
      if (duplicateInFolder || alreadyStored) {
        setError('already exists')
        return
      }
    }

    setError('')
    setStep('confirm')
  }

  const performUpload = async () => {
    const formData = new FormData()
    formData.append('diploma', selectedDiploma.name || selectedDiploma.title || '')
    formData.append('diploma_node_id', String(selectedDiploma.id))

    if (!taxonomyMode) {
      selectedGroupIds.forEach((id) => formData.append('group_ids[]', String(id)))
    }

    if (selectedCourse?.id) {
      formData.append('course_node_id', String(selectedCourse.id))
    }

    if (mode !== 'folder' && selectedSession?.id) {
      formData.append('session', selectedSession.title || selectedSession.name || '')
      formData.append('session_node_id', String(selectedSession.id))
    }

    if (selectedTopic?.id) {
      formData.append('topic_id', selectedTopic.id)
    }

    if (mode === 'single') {
      formData.append('file', file)
      formData.append('relative_paths[]', file.name)
    } else {
      folderFiles.forEach((f, index) => {
        formData.append('files[]', f)
        const relPath = f.webkitRelativePath || f.name
        formData.append('relative_paths[]', relPath)
        if (sessionChoices[index]?.id) {
          formData.append('session_node_ids[]', String(sessionChoices[index].id))
        }
      })
    }

    setSubmitting(true)
    setError('')

    try {
      const payload = await uploadMaterial(formData)
      const created = payload?.data?.data ?? payload?.data
      if (created) onCreated?.(created)

      // The material row is created either way (stored on disk, visible in
      // the library), but AI ingestion is a separate step that can fail
      // independently — status reflects the real outcome per material, so a
      // failed/skipped ingestion must not be reported to the user as a plain
      // success (see the AI ingestion failure-visibility requirement).
      const createdList = Array.isArray(created) ? created : (created ? [created] : [])
      const flagged = createdList.filter((m) => ['failed', 'skipped'].includes(String(m?.status || '').toLowerCase()))

      if (flagged.length > 0) {
        setSubmitting(false)
        setIngestionWarning(
          flagged.length === createdList.length
            ? 'The file was stored, but AI processing did not finish successfully. You can check its status from the material list.'
            : `${flagged.length} of ${createdList.length} stored file(s) did not finish AI processing successfully. You can check status from the material list.`
        )
        return
      }

      resetAndClose()
    } catch (uploadError) {
      const fieldErrors = uploadError.errors && typeof uploadError.errors === 'object'
        ? Object.values(uploadError.errors).flat().filter(Boolean).join(' ')
        : ''
      const message = fieldErrors || uploadError.message || 'Upload failed. Please try again.'
      setError(/already exists/i.test(message) ? 'already exists' : message)
      setSubmitting(false)
    }
  }

  const groupSatisfied = showInstructorGroups || showAcademicGroups
    ? groupIds.length > 0
    : academicMultiGroup
      ? Boolean(academicAutoGroup)
      : showSingleGroupSelect
        ? Boolean(group)
        : true
  const canProceed = Boolean(
    diploma
    && groupSatisfied
    && (!taxonomyMode || topicId)
    && (!needsCourse || course)
    && (mode === 'single' ? ((taxonomyMode || session) && file) : (folderFiles.length > 0 && folderFiles.length === sessionChoices.length))
  )

  // An upload in flight must not be interrupted. The request is already on its
  // way to the server and there is nothing to call back, so closing the modal
  // would leave the student's material half-ingested with nobody watching.
  // While reviewing the confirmation step, closing (X / Escape / backdrop)
  // steps back to the form instead of discarding the whole selection — the
  // same modal instance is reused for both steps rather than stacking a
  // second Modal on top (see the modal-stacking fix applied to Exam Lock
  // Mode's logout flow — two independent <Modal> instances would each own an
  // Escape-key listener and both would fire, closing more than intended).
  const handleModalClose = () => {
    if (submitting) return
    // Once the upload has actually gone through (whether or not ingestion
    // fully succeeded), there is no "form" left to step back to — close for
    // good, the same as the explicit Close button.
    if (step === 'confirm' && !ingestionWarning) { setStep('form'); return }
    resetAndClose()
  }

  const backToForm = () => { if (!submitting) setStep('form') }

  const folderContextLabel = folderSkipped.length > 0 && folderSkipped.length <= 5
    ? folderSkipped.map((f) => f.name).join(', ')
    : ''

  return (
    <Modal title={step === 'confirm' ? (mode === 'single' ? 'Confirm material upload' : 'Confirm folder upload') : (taxonomyMode ? 'Upload topic material' : 'Upload Learning Material')} onClose={handleModalClose}>
      {step === 'form' ? (
        <form onSubmit={proceedToConfirm} className="space-y-4 bg-white">
          <p className="text-[11px] leading-4 text-slate-500">
            {taxonomyMode
              ? 'Choose an existing topic in this diploma, then upload a file onto it. This does not use the Learning materials session upload.'
              : 'Upload course content to store it in the material library and process it for AI-powered search and retrieval.'}
          </p>
          <fieldset disabled={submitting} className="contents">
          {!taxonomyMode && (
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
          )}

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

          {taxonomyMode && (
            <div className="block text-xs font-bold text-slate-700">
              Topic
              <div className="mt-1.5 max-h-56 space-y-3 overflow-y-auto rounded-xl border border-slate-200 bg-white p-3">
                {topicGroups.filter((group) => String(group.status || '').toLowerCase() !== 'retired').map((group) => {
                  const leafTopics = (group.children || []).filter((topic) => String(topic.status || 'active').toLowerCase() !== 'retired')
                  if (!leafTopics.length) return null
                  return (
                    <div key={group.id}>
                      <p className="mb-1.5 text-[10px] font-bold uppercase tracking-wider text-slate-400">{group.name}</p>
                      <div className="space-y-1.5">
                        {leafTopics.map((topic) => (
                          <label key={topic.id} className="flex items-center gap-2 text-xs font-semibold text-slate-700">
                            <input type="radio" name="taxonomy_topic" checked={topicId === String(topic.id)} onChange={() => setTopicId(String(topic.id))} />
                            {topic.name}
                          </label>
                        ))}
                      </div>
                    </div>
                  )
                })}
              </div>
              {!taxonomyTopics.length && <p className="mt-1.5 text-[11px] font-semibold text-amber-700">Add a topic in this diploma before uploading material.</p>}
              {selectedTopic && <p className="mt-1.5 text-[11px] font-semibold text-slate-500">This file will be tagged to <span className="text-ink-950">{selectedTopic.groupName} · {selectedTopic.name}</span>.</p>}
            </div>
          )}

          {needsCourse && (
            <label className="block text-xs font-bold text-slate-700">
              Course
              <select required disabled={!diploma} value={course} onChange={(event) => { setCourse(event.target.value); setSession('') }} className={fieldClass}>
                <option value="">{diploma ? 'Select course' : 'Choose a diploma first'}</option>
                {courseChoices.map((item) => <option key={item.id} value={item.id}>{item.title || item.name}</option>)}
              </select>
              {diploma && !courseChoices.length && <span className="mt-1 block text-[11px] font-semibold text-amber-700">This diploma has no courses yet. Add courses in Academic Structure.</span>}
            </label>
          )}

          {!taxonomyMode && (mode === 'single' ? (
            <label className="block text-xs font-bold text-slate-700">
              Session
              <select required disabled={useCourseScope ? !course : !diploma} value={session} onChange={(event) => setSession(event.target.value)} className={fieldClass}>
                <option value="">{useCourseScope ? (course ? 'Select session' : 'Choose a course first') : (diploma ? 'Select session' : 'Choose a diploma first')}</option>
                {sessionChoices.map((item) => <option key={item.id} value={item.id}>{item.title || item.name}</option>)}
              </select>
            </label>
          ) : (
            <div>
              <p className="text-xs font-bold text-slate-700">Sessions</p>
              <p className="mt-1 text-[11px] font-medium text-slate-500">
                {course
                  ? `${sessionChoices.length} session${sessionChoices.length === 1 ? '' : 's'} in this course. Upload exactly that many supported files: file 1 → session 1, file 2 → session 2.`
                  : 'Choose a course first. Files are mapped one-to-one with that course’s sessions.'}
              </p>
              {folderFiles.length > 0 && course && folderFiles.length !== sessionChoices.length && (
                <p className="mt-1.5 text-[11px] font-semibold text-rose-600">
                  {folderSessionCountMismatchMessage(folderFiles.length, sessionChoices.length)}
                </p>
              )}
              {folderFiles.length > 0 && course && folderFiles.length === sessionChoices.length && (
                <ul className="mt-1.5 max-h-40 space-y-1 overflow-y-auto rounded-xl border border-slate-200 bg-slate-50 p-2">
                  {folderFiles.map((item, index) => (
                    <li key={`${item.name}-${index}`} className="text-[11px] font-semibold text-slate-600">
                      File {index + 1}: {item.name}
                      <span className="font-medium text-slate-400"> → </span>
                      {sessionChoices[index]?.title || sessionChoices[index]?.name || `Session ${index + 1}`}
                    </li>
                  ))}
                </ul>
              )}
            </div>
          ))}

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
          {showAcademicGroups && (
            <div className="block text-xs font-bold text-slate-700">
              Groups
              <div className="mt-1.5 space-y-1.5 rounded-xl border border-slate-200 bg-white p-3">
                {academicGroupOptions.map((item) => (
                  <label key={item.id} className="flex items-center gap-2 text-xs font-semibold text-slate-700">
                    <input type="checkbox" checked={groupIds.includes(item.id)} onChange={() => toggleGroupId(item.id)} />
                    {item.name || item.title}
                  </label>
                ))}
              </div>
              <span className="mt-1 block text-[10px] font-medium text-slate-400">The material appears in each selected group. Choose one group or several.</span>
            </div>
          )}
          {showSingleGroupSelect && diploma && !diplomaGroupOptions.length && <p className="text-[11px] font-semibold text-amber-700">{NO_ACTIVE_GROUP_MESSAGE}</p>}
          {instructorMultiGroup && instructorAutoGroup && <p className="text-[11px] font-semibold text-slate-500">Uploading to your group: <span className="text-ink-950">{instructorAutoGroup.name}</span></p>}
          {instructorMultiGroup && diploma && !instructorGroupOptions.length && <p className="text-[11px] font-semibold text-amber-700">{NO_ACTIVE_GROUP_MESSAGE}</p>}
          {academicMultiGroup && academicAutoGroup && <p className="text-[11px] font-semibold text-slate-500">This material will appear in: <span className="text-ink-950">{academicAutoGroup.name}</span></p>}
          {academicMultiGroup && diploma && !academicGroupOptions.length && <p className="text-[11px] font-semibold text-amber-700">{NO_ACTIVE_GROUP_MESSAGE}</p>}

          {mode === 'single' ? (
            <label className="block text-xs font-bold text-slate-700">
              Select File
              <input required type="file" accept={SUPPORTED_MATERIAL_ACCEPT} onChange={(event) => { setFile(event.target.files?.[0] || null); setError('') }} className="mt-1.5 w-full text-sm file:mr-3 file:rounded-lg file:border file:border-slate-200 file:bg-white file:px-3 file:py-2 file:text-xs file:font-bold file:text-slate-700" />
              {file && (
                <p className="mt-1.5 text-[11px] font-semibold text-slate-600">
                  Selected: <span className="text-ink-950">{file.name}</span> · {extensionOf(file.name).toUpperCase()} · {formatFileSize(file.size)}
                </p>
              )}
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
                <p className={`mt-1 text-[11px] font-bold ${course && folderFiles.length !== sessionChoices.length ? 'text-rose-700' : 'text-emerald-700'}`}>
                  {folderFiles.length} supported file{folderFiles.length === 1 ? '' : 's'} selected
                  {course ? ` · ${sessionChoices.length} session${sessionChoices.length === 1 ? '' : 's'} in this course` : ''}
                  {folderSkipped.length > 0 ? ` • ${folderSkipped.length} unsupported file${folderSkipped.length === 1 ? '' : 's'} skipped` : ''}
                </p>
              )}
              {folderContextLabel && (
                <details className="mt-1">
                  <summary className="cursor-pointer text-[10px] font-semibold text-slate-400">Show skipped file names</summary>
                  <p className="mt-0.5 text-[10px] text-slate-400">{folderContextLabel}</p>
                </details>
              )}
            </label>
          )}

          <SupportedFormatsGrid />
          <ProcessingExplainer needsApproval={activeRole !== 'academic_administrator'} />

          {error && <p className="text-xs font-semibold text-rose-600">{error}</p>}
          <div className="flex justify-end gap-2 pt-1">
            <button
              type="button"
              disabled={submitting}
              onClick={handleModalClose}
              className={cancelButtonClass}
            >
              Cancel
            </button>
            <button type="submit" disabled={!canProceed} className={primaryButtonClass}>
              Upload & Process AI
            </button>
          </div>
          </fieldset>
        </form>
      ) : (
        <div className="space-y-4">
          {mode === 'single' ? (
            <div className="rounded-xl border border-slate-200 bg-slate-50 px-3 py-3">
              <p className="text-sm font-bold text-ink-950">{file?.name}</p>
              <p className="mt-1 text-xs leading-5 text-slate-600">{extensionOf(file?.name).toUpperCase()} · {formatFileSize(file?.size)}</p>
              {selectedTopic && (
                <p className="mt-2 text-xs leading-5 text-slate-600">{selectedDiploma?.name || selectedDiploma?.title} · {selectedTopic.groupName} · {selectedTopic.name}</p>
              )}
              {!selectedTopic && contextBreadcrumb(selectedDiploma, selectedCourse, selectedSession) && (
                <p className="mt-2 text-xs leading-5 text-slate-600">{contextBreadcrumb(selectedDiploma, selectedCourse, selectedSession)}</p>
              )}
              {selectedGroupLabels.length > 0 && (
                <p className="mt-1 text-xs leading-5 text-slate-600">Groups: {selectedGroupLabels.join(', ')}</p>
              )}
            </div>
          ) : (
            <div className="rounded-xl border border-slate-200 bg-slate-50 px-3 py-3">
              <p className="text-sm font-bold text-ink-950">{folderFiles.length} files for {sessionChoices.length} sessions</p>
              {selectedDiploma && selectedCourse && (
                <p className="mt-1 text-xs leading-5 text-slate-600">{selectedDiploma.name || selectedDiploma.title} › {selectedCourse.title || selectedCourse.name}</p>
              )}
              {selectedGroupLabels.length > 0 && (
                <p className="mt-1 text-xs leading-5 text-slate-600">Groups: {selectedGroupLabels.join(', ')}</p>
              )}
              <ul className="mt-2 space-y-1">
                {folderFiles.map((item, index) => (
                  <li key={`${item.name}-${index}`} className="text-[11px] font-semibold text-slate-600">
                    {item.name} → {sessionChoices[index]?.title || sessionChoices[index]?.name || `Session ${index + 1}`}
                  </li>
                ))}
              </ul>
              {folderSkipped.length > 0 && (
                <p className="mt-2 text-xs leading-5 text-amber-700">{folderSkipped.length} unsupported file{folderSkipped.length === 1 ? '' : 's'} will be skipped.</p>
              )}
            </div>
          )}

          {!ingestionWarning && (
            <p className="text-xs leading-5 text-slate-600">
              {mode === 'single'
                ? 'You are about to upload this learning material and send it for AI processing. The file will be stored in the material library and submitted for AI ingestion.'
                : 'Each supported file is stored against one session in this course, in order, then submitted for AI ingestion.'}
            </p>
          )}

          {ingestionWarning && <p className="text-xs font-semibold text-amber-700">{ingestionWarning}</p>}
          {error && <p className="text-xs font-semibold text-rose-600">{error}</p>}

          <div className="flex justify-end gap-2 pt-1">
            {ingestionWarning ? (
              <button type="button" onClick={resetAndClose} className={primaryButtonClass}>
                Close
              </button>
            ) : (
              <>
                <button type="button" disabled={submitting} onClick={backToForm} className={cancelButtonClass}>
                  Cancel
                </button>
                <button type="button" disabled={submitting} onClick={performUpload} className={primaryButtonClass}>
                  {submitting ? 'Uploading…' : 'Upload & Process'}
                </button>
              </>
            )}
          </div>
        </div>
      )}
    </Modal>
  )
}
