import { lazy } from 'react'

const lazyDefault = (loader) => lazy(loader)
const lazyNamed = (loader, name) => lazy(() => loader().then((module) => ({ default: module[name] })))

const AssessmentBuilder = lazyDefault(() => import('../pages/AssessmentBuilder'))
const Assessments = lazyDefault(() => import('../pages/Assessments'))
const Assignments = lazyDefault(() => import('../pages/Assignments'))
const Assistant = lazyDefault(() => import('../pages/Assistant'))
const Dashboard = lazyDefault(() => import('../pages/Dashboard'))
const ExamPlayer = lazyDefault(() => import('../pages/ExamPlayer'))
const FormAssembly = lazyDefault(() => import('../pages/FormAssembly'))
const Home = lazyDefault(() => import('../pages/Home'))
const Mastery = lazyDefault(() => import('../pages/Mastery'))
const MySmartGroups = lazyDefault(() => import('../pages/MySmartGroups'))
const AcademicSmartGroups = lazyDefault(() => import('../pages/AcademicSmartGroups'))
const LearningProfile = lazyDefault(() => import('../pages/LearningProfile'))
const MaterialManagement = lazyDefault(() => import('../pages/MaterialManagement'))
const MyLearning = lazyDefault(() => import('../pages/MyLearning'))
const Notifications = lazyDefault(() => import('../pages/Notifications'))
const PracticePlayer = lazyDefault(() => import('../pages/PracticePlayer'))
const Profile = lazyDefault(() => import('../pages/Profile'))
const QuestionBank = lazyDefault(() => import('../pages/QuestionBank'))
const QuestionReview = lazyDefault(() => import('../pages/QuestionReview'))
const Results = lazyDefault(() => import('../pages/Results'))
const Revision = lazyDefault(() => import('../pages/Revision'))
const SecurityAudit = lazyDefault(() => import('../pages/SecurityAudit'))
const InstructorScopes = lazyDefault(() => import('../pages/InstructorScopes'))
const SessionRelease = lazyDefault(() => import('../pages/SessionRelease'))
const TopicTaxonomy = lazyDefault(() => import('../pages/TopicTaxonomy'))
const UserCsvImport = lazyDefault(() => import('../pages/UserCsvImport'))
const WorkPlacement = lazyDefault(() => import('../pages/WorkPlacement'))
const GradeProposals = lazyDefault(() => import('../pages/GradeProposals'))
const GradingQueue = lazyDefault(() => import('../pages/GradingQueue'))
const Grading = lazyDefault(() => import('../pages/Grading'))
const SmartGroups = lazyDefault(() => import('../pages/SmartGroups'))
const WeaknessMap = lazyDefault(() => import('../pages/WeaknessMap'))
const AcademicOverview = lazyNamed(() => import('../pages/workspaces/AcademicWorkspace'), 'AcademicOverview')
const AcademicStructure = lazyNamed(() => import('../pages/workspaces/AcademicWorkspace'), 'AcademicStructure')
const AcademicUsers = lazyNamed(() => import('../pages/workspaces/AcademicWorkspace'), 'AcademicUsers')
const InstructorHome = lazyNamed(() => import('../pages/workspaces/InstructorWorkspace'), 'InstructorHome')
const InstructorScope = lazyNamed(() => import('../pages/workspaces/InstructorWorkspace'), 'InstructorScope')
const ReviewerGuidelines = lazyNamed(() => import('../pages/workspaces/ReviewerWorkspace'), 'ReviewerGuidelines')
const ReviewerMaterials = lazyNamed(() => import('../pages/workspaces/ReviewerWorkspace'), 'ReviewerMaterials')
const ReviewerQueue = lazyNamed(() => import('../pages/workspaces/ReviewerWorkspace'), 'ReviewerQueue')
const SystemHealth = lazyNamed(() => import('../pages/workspaces/SystemWorkspace'), 'SystemHealth')
const SystemOverview = lazyNamed(() => import('../pages/workspaces/SystemWorkspace'), 'SystemOverview')
const SystemSettings = lazyNamed(() => import('../pages/workspaces/SystemWorkspace'), 'SystemSettings')
const SystemUsers = lazyNamed(() => import('../pages/workspaces/SystemWorkspace'), 'SystemUsers')

export const DEFAULT_PAGE = 'home'

export const PAGE_REGISTRY = {
  home: Home,
  'my-learning': MyLearning,
  dashboard: Dashboard,
  revision: Revision,
  mastery: Mastery,
  practice: PracticePlayer,
  exam: ExamPlayer,
  assessments: Assessments,
  assignments: Assignments,
  assistant: Assistant,
  results: Results,
  notifications: Notifications,
  profile: Profile,
  'learning-profile': LearningProfile,
  'student-smart-groups': MySmartGroups,
  'question-bank': QuestionBank,
  'question-review': QuestionReview,
  'assessment-builder': AssessmentBuilder,
  'form-assembly': FormAssembly,
  'work-placement': WorkPlacement,
  'system-security': SecurityAudit,
  'topic-taxonomy': TopicTaxonomy,
  'instructor-home': InstructorHome,
  'instructor-scope': InstructorScope,
  'instructor-materials': MaterialManagement,
  'instructor-grading': Grading,
  'instructor-proposals': Grading,
  'instructor-mastery': WeaknessMap,
  'instructor-groups': SmartGroups,
  'instructor-session-release': SessionRelease,
  'academic-materials': MaterialManagement,
  'system-materials': MaterialManagement,
  'reviewer-queue': ReviewerQueue,
  'reviewer-materials': ReviewerMaterials,
  'reviewer-guidelines': ReviewerGuidelines,
  'academic-overview': AcademicOverview,
  'academic-structure': AcademicStructure,
  'academic-users': AcademicUsers,
  'instructor-scopes': InstructorScopes,
  'user-import': UserCsvImport,
  'academic-smart-groups': AcademicSmartGroups,
  'system-overview': SystemOverview,
  'system-users': SystemUsers,
  'system-structure': AcademicStructure,
  'system-health': SystemHealth,
  'system-settings': SystemSettings,
}

export function getPageComponent(pageId) {
  return PAGE_REGISTRY[pageId] || PAGE_REGISTRY[DEFAULT_PAGE]
}
