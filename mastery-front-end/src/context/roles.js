export const ROLES = [
  { id: 'student', label: 'Student' },
  { id: 'instructor', label: 'Instructor' },
  { id: 'content_reviewer', label: 'Content reviewer' },
  { id: 'academic_administrator', label: 'Academic administrator' },
  { id: 'system_administrator', label: 'System administrator' },
]

export const ROLE_IDS = Object.freeze({
  STUDENT: 'student',
  INSTRUCTOR: 'instructor',
  CONTENT_REVIEWER: 'content_reviewer',
  ACADEMIC_ADMINISTRATOR: 'academic_administrator',
  SYSTEM_ADMINISTRATOR: 'system_administrator',
})

const QUESTION_APPROVERS = new Set([
  ROLE_IDS.CONTENT_REVIEWER,
  ROLE_IDS.ACADEMIC_ADMINISTRATOR,
])

const MFA_ROLES = new Set([
  ROLE_IDS.ACADEMIC_ADMINISTRATOR,
  ROLE_IDS.SYSTEM_ADMINISTRATOR,
])

export const canApproveQuestions = (roleId) => QUESTION_APPROVERS.has(normalizeRoleId(roleId))

export const requiresMfa = (roleId) => MFA_ROLES.has(normalizeRoleId(roleId))

const aliases = {
  students: 'student',
  student: 'student',
  instructor: 'instructor',
  'content reviewer': 'content_reviewer',
  content_reviewer: 'content_reviewer',
  'content-reviewer': 'content_reviewer',
  'academic administrator': 'academic_administrator',
  academic_administrator: 'academic_administrator',
  'academic-administrator': 'academic_administrator',
  'system administrator': 'system_administrator',
  system_administrator: 'system_administrator',
  'system-administrator': 'system_administrator',
  administrator: 'system_administrator',
  'system admin': 'system_administrator',
  admin: 'system_administrator',
}

const knownRoleIds = new Set(ROLES.map((role) => role.id))

export const normalizeRoleId = (value) => {
  if (value == null || value === '') return ''
  if (typeof value === 'object') {
    return normalizeRoleId(value.name || value.role || value.title || value.id || '')
  }
  const raw = String(value).trim().toLowerCase()
  const key = raw.replace(/[\s-]+/g, '_')
  const normalized = aliases[raw] || aliases[key] || key
  return knownRoleIds.has(normalized) ? normalized : aliases[normalized] || normalized
}

export const assignedRoleIds = (user) => {
  const names = []
  const visit = (item) => {
    if (!item) return
    if (Array.isArray(item)) {
      item.forEach(visit)
      return
    }
    if (typeof item === 'object' && Array.isArray(item.data)) {
      visit(item.data)
      return
    }
    const id = normalizeRoleId(item)
    if (id && knownRoleIds.has(id)) names.push(id)
  }
  visit(user?.role)
  visit(user?.roles)
  return [...new Set(names)]
}

export const roleLabel = (roleId) => ROLES.find((role) => role.id === roleId)?.label || 'Student'

export const resolveRole = (user) => {
  const assigned = assignedRoleIds(user)
  const preferred = [...ROLES].reverse().find((role) => assigned.includes(role.id))
  return preferred?.id || ROLE_IDS.STUDENT
}
