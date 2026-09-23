export const sessionOptions = (structures = []) => structures.flatMap((diploma) => (
  (diploma.session_nodes || []).map((session) => ({
    id: session.id,
    title: session.title || session.name,
    diplomaId: diploma.id,
    diplomaTitle: diploma.title || diploma.name,
  }))
))

// The two steps of the Work Placement cascading academic placement selector
// (Course, then optionally Session) — built from an already-scoped
// /api/academic/structure (or /api/instructor/scope) response, so whatever
// the backend already filtered out for the caller (e.g. an Instructor's
// academicScopeAssignments()) stays filtered out here too. There is no
// Diploma step: the Instructor's Diploma(s) are implicit scope context, not
// a selectable value, so Course is the first pick. No separate scope logic
// lives in these helpers.

// Step "Course": every Course across every scoped Diploma, labeled with its
// own Diploma so two same-named courses in different diplomas stay
// distinguishable, and so an Academic Administrator (whose structures span
// every Diploma) still sees which Diploma each Course belongs to.
export const courseOptions = (structures = []) => structures.flatMap((diploma) => {
  const diplomaTitle = diploma.title || diploma.name
  return (diploma.course_nodes || []).map((course) => ({
    id: course.id,
    title: course.title || course.name,
    diplomaId: diploma.id,
    path: `${diplomaTitle} / ${course.title || course.name}`,
  }))
})

// Step "Session": only the Sessions that belong to the given Course — never
// a diploma's other sessions. Reads course_nodes[].session_nodes directly
// rather than the diploma-level session_nodes list, which flattens direct-
// diploma and course-nested sessions together and loses course membership.
export const sessionOptionsForCourse = (structures = [], courseId) => {
  if (!courseId) return []

  for (const diploma of structures) {
    const course = (diploma.course_nodes || []).find((item) => String(item.id) === String(courseId))
    if (course) {
      return (course.session_nodes || []).map((session) => ({
        id: session.id,
        title: session.title || session.name,
      }))
    }
  }

  return []
}

export const groupOptions = (structures = [], extra = []) => {
  const nested = structures.flatMap((diploma) => (
    (diploma.groups || diploma.group_list || []).map((group) => ({
      id: group.id,
      name: group.name || group.title,
      status: group.status || '',
      diploma_node_id: group.diploma_node_id || group.diploma_id || diploma.id,
    }))
  ))
  const merged = [...nested, ...extra.map((group) => ({
    id: group.id,
    name: group.name || group.title,
    status: group.status || group.diploma?.status || '',
    diploma_node_id: group.diploma_node_id || group.diploma_id || group.diploma?.id,
  }))]
  const seen = new Set()
  return merged.filter((group) => {
    const id = group.id ? String(group.id) : ''
    if (!id || seen.has(id)) return false
    seen.add(id)
    return true
  })
}

const TITLE_PATTERN = /^(?=.*[A-Za-z])[A-Za-z0-9 _-]+$/

export const TITLE_RULE_MESSAGE = 'Names must use English letters and numbers (spaces, - and _ allowed) and contain at least one letter.'

export const isValidAcademicTitle = (title) => TITLE_PATTERN.test(String(title || ''))

export const firstInvalidTitle = (titles = []) => titles.find((title) => !isValidAcademicTitle(title))

export const instructorCanUploadMaterials = (activeRole, diplomas = []) => (
  activeRole !== 'instructor' || (Array.isArray(diplomas) && diplomas.length > 0)
)
