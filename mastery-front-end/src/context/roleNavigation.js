export const STUDENT_PAGES = [
  'home',
  'my-learning',
  'dashboard',
  'revision',
  'mastery',
  'practice',
  'exam',
  'assessments',
  'assignments',
  'results',
  'assistant',
  'learning-profile',
  'student-smart-groups',
]

export const SHARED_PAGES = ['notifications', 'profile']

export const ROLE_HOME = {
  student: 'home',
  instructor: 'instructor-home',
  content_reviewer: 'reviewer-queue',
  academic_administrator: 'academic-overview',
  system_administrator: 'system-overview',
}

export const ROLE_MENUS = {
  instructor: [
    { id: 'instructor-home', label: 'Home' },
    { id: 'instructor-scope', label: 'Your Scope' },
    { id: 'instructor-materials', label: 'Materials' },
    { id: 'instructor-grading', label: 'Grading' },
    { id: 'instructor-mastery', label: 'Weakness map' },
    { id: 'instructor-groups', label: 'Smart Group' },
    { id: 'instructor-session-release', label: 'Session release' },
    { id: 'question-bank', label: 'Question Bank' },
    { id: 'question-review', label: 'Question review' },
    { id: 'assessment-builder', label: 'Assessment Builder' },
    { id: 'work-placement', label: 'Quiz & Assignments' },
  ],
  content_reviewer: [
    { id: 'reviewer-queue', label: 'Review queue' },
    { id: 'question-review', label: 'Question review' },
    { id: 'reviewer-materials', label: 'Materials to review' },
    { id: 'reviewer-guidelines', label: 'Guidelines' },
  ],
  academic_administrator: [
    { id: 'academic-overview', label: 'Overview' },
    { id: 'academic-structure', label: 'Academic Structure' },
    { id: 'topic-taxonomy', label: 'Topic Taxonomy' },
    { id: 'academic-materials', label: 'Materials' },
    { id: 'academic-users', label: 'User Assign' },
    { id: 'instructor-scopes', label: 'Teaching Scope' },
    { id: 'user-import', label: 'CSV Import' },
    { id: 'academic-smart-groups', label: 'Smart Group' },
    { id: 'question-bank', label: 'Question Bank' },
    { id: 'question-review', label: 'Question review' },
    { id: 'assessment-builder', label: 'Assessment Builder' },
    { id: 'form-assembly', label: 'Form Assembly' },
    { id: 'work-placement', label: 'Quiz & Assignments' },
  ],
  system_administrator: [
    { id: 'system-overview', label: 'Overview' },
    { id: 'topic-taxonomy', label: 'Topic Taxonomy' },
    { id: 'system-users', label: 'User Management' },
    { id: 'instructor-scopes', label: 'Teaching Scope' },
    { id: 'user-import', label: 'CSV Import' },
    { id: 'system-health', label: 'System Health' },
    { id: 'system-security', label: 'Security & Audit' },
    { id: 'system-settings', label: 'Platform settings' },
  ],
}

export const pagesForRole = (roleId) => {
  if (roleId === 'student') return [...STUDENT_PAGES, ...SHARED_PAGES]
  const menu = ROLE_MENUS[roleId] || []
  return [...menu.map((item) => item.id), ...SHARED_PAGES]
}

export const studentHasAcademicPlacement = (target) => {
  if (!target || typeof target !== 'object') return false
  const hasDiploma = Boolean(
    target.diplomaId
    || target.diploma_id
    || target.diploma
    || target.track
    || target.academic_scope?.diploma_node_id
    || target.academic_scope?.diploma
    || target.academic_scopes?.[0]?.diploma_node_id
    || target.academic_scopes?.[0]?.diploma,
  )
  const hasGroup = Boolean(
    target.groupId
    || target.group_id
    || target.group
    || target.cohort
    || target.academic_scope?.group_id
    || target.academic_scope?.group
    || target.academic_scopes?.[0]?.group_id
    || target.academic_scopes?.[0]?.group,
  )
  return hasDiploma && hasGroup
}

export const canUseAssistant = (roleId, profile) => (
  roleId === 'student' && studentHasAcademicPlacement(profile)
)

export const isPageAllowed = (roleId, pageId) => {
  if (pageId === 'assistant') return roleId === 'student'
  return pagesForRole(roleId).includes(pageId)
}

export const homePageForRole = (roleId) => ROLE_HOME[roleId] || ROLE_HOME.student
