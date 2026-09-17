export const PRIORITY_LEVEL = Object.freeze({
  URGENT: 0,
  HIGH: 1,
  MEDIUM: 2,
  STANDARD: null,
})

export const ITEM_STATUS = Object.freeze({
  PENDING: 'pending',
  COMPLETED: 'completed',
  SKIPPED: 'skipped',
  SHIFTED: 'shifted',
})

export const ACTIVITY_TYPE = Object.freeze({
  STUDY_SESSION: 'study_session',
  PRACTICE: 'practice',
  EXAM_PREP: 'exam_prep',
  REVISION: 'revision',
})

export const STUDY_DAYS = Object.freeze([
  'monday',
  'tuesday',
  'wednesday',
  'thursday',
  'friday',
  'saturday',
  'sunday',
])

export function priorityLabel(priority) {
  if (priority === 0 || priority === '0') return 'Urgent (Exam Soon)'
  if (priority === 1 || priority === '1') return 'High Priority'
  if (priority === 2 || priority === '2') return 'Medium Priority'
  return 'Standard'
}

export function priorityTone(priority) {
  if (priority === 0 || priority === '0') return 'rose'
  if (priority === 1 || priority === '1') return 'amber'
  if (priority === 2 || priority === '2') return 'blue'
  return 'slate'
}

export function activityTypeLabel(type) {
  switch (type) {
    case 'study_session':
      return 'Study Session'
    case 'practice':
      return 'Practice'
    case 'exam_prep':
    case 'exam':
      return 'Exam Prep'
    case 'revision':
      return 'Revision'
    default:
      return 'Activity'
  }
}

export function calculateCapacityProgress(plannedMinutes = 0, capacityMinutes = 120) {
  const numCap = Number(capacityMinutes)
  const safeCapacity = Math.max(15, Number.isFinite(numCap) && numCap > 0 ? numCap : 15)
  const safePlanned = Math.max(0, Number(plannedMinutes) || 0)
  const percentage = Math.min(100, Math.round((safePlanned / safeCapacity) * 100))
  const isOverCapacity = safePlanned > safeCapacity
  const isNearCapacity = safePlanned >= safeCapacity * 0.9 && !isOverCapacity

  return {
    percentage,
    isOverCapacity,
    isNearCapacity,
    planned: safePlanned,
    capacity: safeCapacity,
  }
}

export function validateSkipReason(reason) {
  if (typeof reason !== 'string' || !reason.trim()) {
    return {
      valid: false,
      error: 'Please provide a reason for skipping this study item.',
    }
  }
  return { valid: true }
}

export function validateShiftDate(targetDate, todayStr = new Date().toISOString().slice(0, 10)) {
  if (!targetDate || typeof targetDate !== 'string') {
    return {
      valid: false,
      error: 'Please select a future target date.',
    }
  }

  // Format check YYYY-MM-DD
  if (!/^\d{4}-\d{2}-\d{2}$/.test(targetDate)) {
    return {
      valid: false,
      error: 'Invalid date format. Expected YYYY-MM-DD.',
    }
  }

  if (targetDate <= todayStr) {
    return {
      valid: false,
      error: 'Rescheduled date must be tomorrow or later.',
    }
  }

  return { valid: true }
}

export function sortDailyPlanItems(items = []) {
  if (!Array.isArray(items)) return []

  const priorityScore = (item) => {
    if (item.priority === 0 || item.priority === '0') return 0
    if (item.priority === 1 || item.priority === '1') return 1
    if (item.priority === 2 || item.priority === '2') return 2
    return 3
  }

  const statusScore = (status) => {
    if (status === ITEM_STATUS.PENDING) return 0
    if (status === ITEM_STATUS.COMPLETED) return 1
    if (status === ITEM_STATUS.SHIFTED) return 2
    if (status === ITEM_STATUS.SKIPPED) return 3
    return 4
  }

  return [...items].sort((a, b) => {
    // 1. Pending items before finished/skipped/shifted items
    const statusA = statusScore(a.status)
    const statusB = statusScore(b.status)
    if (statusA !== statusB) return statusA - statusB

    // 2. Pinned items first within same status
    if (Boolean(b.is_pinned) !== Boolean(a.is_pinned)) {
      return a.is_pinned ? -1 : 1
    }

    // 3. Priority order: 0 (Urgent) -> 1 (High) -> 2 (Medium) -> null (Standard)
    const prioA = priorityScore(a)
    const prioB = priorityScore(b)
    if (prioA !== prioB) return prioA - prioB

    // 4. Default order by session title or id
    return String(a.id || '').localeCompare(String(b.id || ''))
  })
}
