import { ROLE_IDS } from './roles'

export const CAPABILITY = {
  QUESTION_CREATE: 'question.create',
  QUESTION_UPDATE: 'question.update',
  QUESTION_SUBMIT: 'question.submit_review',
  QUESTION_APPROVE: 'question.approve',
  QUESTION_REJECT: 'question.reject',
  QUESTION_RETIRE: 'question.retire',
  QUESTION_DELETE: 'question.delete',
  QUESTION_REOPEN: 'question.reopen',
  MATERIAL_UPLOAD: 'material.upload',
  MATERIAL_UPDATE: 'material.update',
  MATERIAL_DELETE: 'material.delete',
  MATERIAL_REVIEW: 'material.review',
  STRUCTURE_CREATE: 'structure.create',
  STRUCTURE_UPDATE: 'structure.update',
  STRUCTURE_DELETE: 'structure.delete',
  PLACEMENT_MANAGE: 'placement.manage',
  ASSIGNMENT_CREATE: 'assignment.create',
  ASSESSMENT_CREATE: 'assessment.create',
  ASSESSMENT_UPDATE: 'assessment.update',
  ASSESSMENT_PUBLISH: 'assessment.publish',
  ASSESSMENT_ASSEMBLE: 'assessment.assemble',
  ASSESSMENT_RELEASE: 'assessment.release',
  TAXONOMY_MANAGE: 'taxonomy.manage',
  USER_MANAGE: 'user.manage',
  USER_IMPORT: 'user.import',
  USER_ASSIGN_ROLE: 'user.assign_role',
  GRADING_GRADE: 'grading.grade',
  GRADING_PROPOSE: 'grading.propose',
}

const ALIASES = {
  [CAPABILITY.QUESTION_CREATE]: ['questions.create', 'create questions', 'question.create', 'bank.create'],
  [CAPABILITY.QUESTION_UPDATE]: ['questions.update', 'update questions', 'question.update', 'bank.update'],
  [CAPABILITY.QUESTION_SUBMIT]: ['questions.submit', 'questions.submit-review', 'submit questions', 'question.submit_review'],
  [CAPABILITY.QUESTION_APPROVE]: ['questions.approve', 'questions.review', 'approve questions', 'review questions', 'question.approve'],
  [CAPABILITY.QUESTION_REJECT]: ['questions.reject', 'questions.review', 'reject questions', 'question.reject'],
  [CAPABILITY.QUESTION_RETIRE]: ['questions.retire', 'retire questions', 'question.retire'],
  [CAPABILITY.QUESTION_DELETE]: ['questions.delete', 'delete questions', 'archive questions', 'question.delete'],
  [CAPABILITY.QUESTION_REOPEN]: ['questions.reopen', 'reopen questions', 'question.reopen'],
  [CAPABILITY.MATERIAL_UPLOAD]: ['materials.create', 'materials.upload', 'upload materials', 'material.upload'],
  [CAPABILITY.MATERIAL_UPDATE]: ['materials.update', 'update materials', 'material.update'],
  [CAPABILITY.MATERIAL_DELETE]: ['materials.delete', 'delete materials', 'material.delete', 'request_deletion'],
  [CAPABILITY.MATERIAL_REVIEW]: ['materials.review', 'review materials', 'material.review', 'review_deletion'],
  [CAPABILITY.STRUCTURE_CREATE]: ['academic.structure.create', 'structure.create', 'create structure'],
  [CAPABILITY.STRUCTURE_UPDATE]: ['academic.structure.update', 'structure.update', 'update structure'],
  [CAPABILITY.STRUCTURE_DELETE]: ['academic.structure.delete', 'structure.delete', 'delete structure'],
  [CAPABILITY.PLACEMENT_MANAGE]: ['work-placements.manage', 'placements.manage', 'placement.manage'],
  [CAPABILITY.ASSIGNMENT_CREATE]: ['assignments.create', 'work-placements.create', 'create assignments', 'assignment.create'],
  [CAPABILITY.ASSESSMENT_CREATE]: ['assessments.create', 'create assessments', 'assessment.create'],
  [CAPABILITY.ASSESSMENT_UPDATE]: ['assessments.update', 'update assessments', 'assessment.update'],
  [CAPABILITY.ASSESSMENT_PUBLISH]: ['assessments.publish', 'publish assessments', 'assessment.publish'],
  [CAPABILITY.ASSESSMENT_ASSEMBLE]: ['assessments.assemble', 'assemble forms', 'assessment.assemble'],
  [CAPABILITY.ASSESSMENT_RELEASE]: ['assessments.release', 'release results', 'assessment.release'],
  [CAPABILITY.TAXONOMY_MANAGE]: ['topics.manage', 'taxonomy.manage', 'manage taxonomy'],
  [CAPABILITY.USER_MANAGE]: ['users.manage', 'manage users', 'user.manage'],
  [CAPABILITY.USER_IMPORT]: ['users.import', 'import users', 'user.import'],
  [CAPABILITY.USER_ASSIGN_ROLE]: ['users.assign-role', 'users.role', 'assign roles', 'user.assign_role'],
  [CAPABILITY.GRADING_GRADE]: ['grading.grade', 'grade attempts', 'instructor.grade'],
  [CAPABILITY.GRADING_PROPOSE]: ['grading.propose', 'grade proposals'],
}

const ROLE_FALLBACKS = {
  [ROLE_IDS.STUDENT]: [],
  [ROLE_IDS.INSTRUCTOR]: [
    CAPABILITY.QUESTION_CREATE,
    CAPABILITY.QUESTION_UPDATE,
    CAPABILITY.QUESTION_SUBMIT,
    CAPABILITY.MATERIAL_UPLOAD,
    CAPABILITY.MATERIAL_UPDATE,
    CAPABILITY.PLACEMENT_MANAGE,
    CAPABILITY.ASSIGNMENT_CREATE,
    CAPABILITY.ASSESSMENT_CREATE,
    CAPABILITY.ASSESSMENT_UPDATE,
    CAPABILITY.GRADING_GRADE,
    CAPABILITY.GRADING_PROPOSE,
  ],
  [ROLE_IDS.CONTENT_REVIEWER]: [
    CAPABILITY.QUESTION_APPROVE,
    CAPABILITY.QUESTION_REJECT,
    // Phase QB-UX-1/2, product decision 2: Retire is Academic Administrator
    // only. This fallback previously granted it to Content Reviewer too,
    // mirroring the same bug QB-UX-0 found already seeded on the backend —
    // fixed on both sides together, since this local fallback would keep
    // showing retire controls even after the backend permission was revoked.
    CAPABILITY.QUESTION_UPDATE,
    CAPABILITY.QUESTION_DELETE,
    CAPABILITY.QUESTION_REOPEN,
    CAPABILITY.MATERIAL_REVIEW,
    CAPABILITY.MATERIAL_DELETE,
  ],
  [ROLE_IDS.ACADEMIC_ADMINISTRATOR]: [
    CAPABILITY.QUESTION_CREATE,
    CAPABILITY.QUESTION_UPDATE,
    CAPABILITY.QUESTION_SUBMIT,
    CAPABILITY.QUESTION_APPROVE,
    CAPABILITY.QUESTION_REJECT,
    CAPABILITY.QUESTION_RETIRE,
    CAPABILITY.QUESTION_DELETE,
    CAPABILITY.QUESTION_REOPEN,
    CAPABILITY.MATERIAL_UPLOAD,
    CAPABILITY.MATERIAL_UPDATE,
    CAPABILITY.MATERIAL_DELETE,
    CAPABILITY.MATERIAL_REVIEW,
    CAPABILITY.STRUCTURE_CREATE,
    CAPABILITY.STRUCTURE_UPDATE,
    CAPABILITY.STRUCTURE_DELETE,
    CAPABILITY.PLACEMENT_MANAGE,
    CAPABILITY.ASSIGNMENT_CREATE,
    CAPABILITY.ASSESSMENT_CREATE,
    CAPABILITY.ASSESSMENT_UPDATE,
    CAPABILITY.ASSESSMENT_PUBLISH,
    CAPABILITY.ASSESSMENT_ASSEMBLE,
    CAPABILITY.ASSESSMENT_RELEASE,
    CAPABILITY.TAXONOMY_MANAGE,
    CAPABILITY.USER_IMPORT,
  ],
  [ROLE_IDS.SYSTEM_ADMINISTRATOR]: [
    CAPABILITY.USER_MANAGE,
    CAPABILITY.USER_IMPORT,
    CAPABILITY.USER_ASSIGN_ROLE,
  ],
}

const normalize = (value) => String(value || '').trim().toLowerCase().replace(/[:\s]+/g, '.').replace(/_/g, '-')

const permissionSet = (permissions) => new Set(
  (Array.isArray(permissions) ? permissions : [])
    .flatMap((item) => [item, item?.name, item?.permission])
    .filter(Boolean)
    .map(normalize),
)

export const hasPermission = (permissions, capability, roleId) => {
  const granted = permissionSet(permissions)
  if (granted.has(normalize(capability))) return true
  if ((ALIASES[capability] || []).some((alias) => granted.has(normalize(alias)))) return true
  return (ROLE_FALLBACKS[roleId] || []).includes(capability)
}

export const itemAllows = (itemFlag, capability, can) => {
  if (itemFlag === true) return true
  if (itemFlag === false) return false
  return Boolean(can?.(capability))
}
