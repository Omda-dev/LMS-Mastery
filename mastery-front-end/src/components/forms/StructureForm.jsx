import { Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { createAcademicStructure, notifyAcademicStructureChanged } from '../../api/portal'
import { firstInvalidTitle, TITLE_RULE_MESSAGE } from '../../utils/academicOptions'
import { Modal } from '../ui'

// The label is what the academic sees; `value` is what we persist as the diploma
// title. The backend derives the AI `diploma_id` from this title with two
// different slug helpers (material ingestion: spaces → "_"; chat: Str::slug),
// so the stored value must slugify identically in both. "Full Stack" (space)
// becomes "full_stack" on both paths; "Full-Stack" (hyphen) would not.
const DIPLOMA_OPTIONS = [
  { label: 'AI', value: 'AI' },
  { label: 'Full-Stack', value: 'Full Stack' },
  { label: 'Testing', value: 'Testing' },
]

const COURSE_COUNT = 5
const SESSIONS_PER_COURSE = 2

const buildDefaultCourses = () => Array.from({ length: COURSE_COUNT }, (_, courseIndex) => ({
  title: `Course ${courseIndex + 1}`,
  sessions: Array.from({ length: SESSIONS_PER_COURSE }, (_, sessionIndex) => ({
    title: `Session ${sessionIndex + 1}`,
  })),
}))

const diplomaNameOf = (item) => String(item?.name || item?.title || '').trim()
const diplomaKey = (value) => String(value || '').trim().toLowerCase()
const diplomaAlreadyExists = (existingDiplomas, name) =>
  existingDiplomas.some((item) => diplomaKey(diplomaNameOf(item)) === diplomaKey(name))

export const allCatalogDiplomasCreated = (existingDiplomas = []) =>
  DIPLOMA_OPTIONS.every((option) => diplomaAlreadyExists(existingDiplomas, option.value))

export const StructureForm = ({ open, onClose, onCreated, existingDiplomas = [] }) => {
  const [diploma, setDiploma] = useState('')
  const [courses, setCourses] = useState([])
  const [error, setError] = useState('')
  const [submitting, setSubmitting] = useState(false)

  if (!open) return null

  const resetAndClose = () => {
    setDiploma('')
    setCourses([])
    setError('')
    setSubmitting(false)
    onClose()
  }

  const handleDiplomaChange = (event) => {
    const value = event.target.value
    setDiploma(value)
    setCourses(value ? buildDefaultCourses() : [])
    setError('')
  }

  const updateCourseTitle = (courseIndex, value) => {
    setCourses((current) => current.map((course, index) => (
      index === courseIndex ? { ...course, title: value } : course
    )))
  }

  const updateSessionTitle = (courseIndex, sessionIndex, value) => {
    setCourses((current) => current.map((course, index) => (
      index === courseIndex
        ? { ...course, sessions: course.sessions.map((session, sIndex) => sIndex === sessionIndex ? { title: value } : session) }
        : course
    )))
  }

  const addCourse = () => {
    setCourses((current) => [...current, { title: `Course ${current.length + 1}`, sessions: [{ title: '' }] }])
  }

  const removeCourse = (courseIndex) => {
    setCourses((current) => current.filter((_, index) => index !== courseIndex))
  }

  const addSession = (courseIndex) => {
    setCourses((current) => current.map((course, index) => (
      index === courseIndex ? { ...course, sessions: [...course.sessions, { title: '' }] } : course
    )))
  }

  const removeSession = (courseIndex, sessionIndex) => {
    setCourses((current) => current.map((course, index) => (
      index === courseIndex
        ? { ...course, sessions: course.sessions.filter((_, sIndex) => sIndex !== sessionIndex) }
        : course
    )))
  }

  const submit = async (event) => {
    event.preventDefault()
    const name = diploma.trim()
    if (!name) {
      setError('Choose a diploma.')
      return
    }
    if (diplomaAlreadyExists(existingDiplomas, name)) {
      setError('diploma already exists')
      return
    }

    const coursePayload = courses
      .map((course, courseIndex) => ({
        title: course.title.trim(),
        order: courseIndex + 1,
        sessions: course.sessions
          .map((session, sessionIndex) => ({ title: session.title.trim(), order: sessionIndex + 1 }))
          .filter((session) => session.title),
      }))
      .filter((course) => course.title)

    if (!coursePayload.length) {
      setError('Add at least one course.')
      return
    }
    if (coursePayload.some((course) => course.title.length > 25 || course.sessions.some((session) => session.title.length > 25))) {
      setError('Course and session names cannot exceed 25 characters.')
      return
    }
    const invalidTitle = firstInvalidTitle(
      coursePayload.flatMap((course) => [course.title, ...course.sessions.map((session) => session.title)]),
    )
    if (invalidTitle) {
      setError(`“${invalidTitle}” — ${TITLE_RULE_MESSAGE}`)
      return
    }
    if (coursePayload.some((course) => !course.sessions.length)) {
      setError('Each course needs at least one session.')
      return
    }
    const duplicateCourse = coursePayload.find((course, index) => (
      coursePayload.some((other, otherIndex) => otherIndex !== index && other.title.toLowerCase() === course.title.toLowerCase())
    ))
    if (duplicateCourse) {
      setError(`A course named “${duplicateCourse.title}” already exists. Course names must be unique in this diploma.`)
      return
    }
    const duplicateSession = coursePayload
      .map((course) => {
        const repeated = course.sessions.find((session, index) => (
          course.sessions.some((other, otherIndex) => otherIndex !== index && other.title.toLowerCase() === session.title.toLowerCase())
        ))
        return repeated ? { course: course.title, session: repeated.title } : null
      })
      .find(Boolean)
    if (duplicateSession) {
      setError(`A session named “${duplicateSession.session}” already exists in “${duplicateSession.course}”. Session names only need to be unique inside the same course.`)
      return
    }

    setSubmitting(true)
    setError('')
    const payload = {
      name,
      title: name,
      type: 'diploma',
      courses: coursePayload,
    }

    try {
      const response = await createAcademicStructure(payload)
      const created = response?.data?.data ?? response?.data
      if (created) onCreated(created)
      notifyAcademicStructureChanged()
      resetAndClose()
    } catch (requestError) {
      const message = requestError.message || 'Unable to create this diploma.'
      setError(/already exists/i.test(message) ? 'diploma already exists' : message)
      setSubmitting(false)
    }
  }

  return (
    <Modal title="Add diploma & sessions" onClose={resetAndClose}>
      <form onSubmit={submit} className="space-y-4 bg-white">
        <label className="block text-xs font-bold text-slate-700">
          Diploma name
          <select
            required
            value={diploma}
            onChange={handleDiplomaChange}
            className="mt-1.5 h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-slate-400"
          >
            <option value="" disabled>Select a diploma</option>
            {DIPLOMA_OPTIONS.map((option) => {
              const taken = diplomaAlreadyExists(existingDiplomas, option.value)
              return (
                <option key={option.value} value={option.value} disabled={taken}>
                  {taken ? `${option.label} (already exists)` : option.label}
                </option>
              )
            })}
          </select>
        </label>

        {!!courses.length && (
          <div className="space-y-3">
            <div className="flex items-center justify-between">
              <p className="text-xs font-bold text-slate-700">Courses & sessions</p>
              <button type="button" onClick={addCourse} className="inline-flex items-center gap-1 text-[11px] font-bold text-slate-700">
                <Plus size={13} /> Add course
              </button>
            </div>
            {courses.map((course, courseIndex) => (
              <div key={courseIndex} className="space-y-2 rounded-xl border border-slate-200 bg-slate-50/70 p-3">
                <div className="flex gap-2">
                  <input
                    maxLength={25}
                    value={course.title}
                    onChange={(event) => updateCourseTitle(courseIndex, event.target.value)}
                    placeholder={`Course ${courseIndex + 1} title`}
                    className="h-10 flex-1 rounded-xl border border-slate-200 bg-white px-3 text-sm font-bold outline-none focus:border-slate-400"
                  />
                  {courses.length > 1 && (
                    <button type="button" onClick={() => removeCourse(courseIndex)} className="grid h-10 w-10 place-items-center rounded-xl border border-slate-200 bg-white text-slate-400 hover:text-slate-700" aria-label="Remove course">
                      <Trash2 size={14} />
                    </button>
                  )}
                </div>
                <div className="space-y-2 pl-3">
                  {course.sessions.map((session, sessionIndex) => (
                    <div key={sessionIndex} className="flex gap-2">
                      <input
                        maxLength={25}
                        value={session.title}
                        onChange={(event) => updateSessionTitle(courseIndex, sessionIndex, event.target.value)}
                        placeholder={`Session ${sessionIndex + 1} title`}
                        className="h-10 flex-1 rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-slate-400"
                      />
                      {course.sessions.length > 1 && (
                        <button type="button" onClick={() => removeSession(courseIndex, sessionIndex)} className="grid h-10 w-10 place-items-center rounded-xl border border-slate-200 bg-white text-slate-400 hover:text-slate-700" aria-label="Remove session">
                          <Trash2 size={14} />
                        </button>
                      )}
                    </div>
                  ))}
                  <button type="button" onClick={() => addSession(courseIndex)} className="inline-flex items-center gap-1 text-[11px] font-bold text-slate-700">
                    <Plus size={13} /> Add session
                  </button>
                </div>
              </div>
            ))}
          </div>
        )}

        {error && <p className="text-xs font-semibold text-rose-600">{error}</p>}
        <div className="flex justify-end gap-2 pt-1">
          <button type="button" onClick={resetAndClose} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700">Cancel</button>
          <button type="submit" disabled={submitting} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60">{submitting ? 'Saving…' : 'Save diploma'}</button>
        </div>
      </form>
    </Modal>
  )
}
