export const sessionOptions = (structures = []) => structures.flatMap((diploma) => (
  (diploma.session_nodes || []).map((session) => ({
    id: session.id,
    title: session.title || session.name,
    diplomaId: diploma.id,
    diplomaTitle: diploma.title || diploma.name,
  }))
))

export const groupOptions = (structures = [], extra = []) => {
  const nested = structures.flatMap((diploma) => (
    (diploma.groups || diploma.group_list || []).map((group) => ({
      id: group.id,
      name: group.name || group.title,
      diploma_node_id: group.diploma_node_id || group.diploma_id || diploma.id,
    }))
  ))
  const merged = [...nested, ...extra.map((group) => ({
    id: group.id,
    name: group.name || group.title,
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

// Course, session, and group titles stay English/latin: letters, digits,
// spaces, "-" and "_" only, with at least one letter so "123" is rejected.
// Keep in sync with AcademicStructureController::TITLE_PATTERN.
const TITLE_PATTERN = /^(?=.*[A-Za-z])[A-Za-z0-9 _-]+$/

export const TITLE_RULE_MESSAGE = 'Names must use English letters and numbers (spaces, - and _ allowed) and contain at least one letter.'

export const isValidAcademicTitle = (title) => TITLE_PATTERN.test(String(title || ''))

// Returns the first title that breaks the rule, or undefined when all pass.
export const firstInvalidTitle = (titles = []) => titles.find((title) => !isValidAcademicTitle(title))

export const instructorCanUploadMaterials = (activeRole, diplomas = []) => (
  activeRole !== 'instructor' || (Array.isArray(diplomas) && diplomas.length > 0)
)
