import { apiRequest } from './http'
import { unwrapData, unwrapRecord } from './unwrap'

/**
 * Fetch the daily plan for a given date (defaults to today on backend).
 * @param {string} [date] - YYYY-MM-DD
 * @returns {Promise<Object>}
 */
export async function getDailyPlan(date) {
  const query = date ? `?date=${encodeURIComponent(date)}` : ''
  const response = await apiRequest(`/api/student/daily-plan${query}`)
  return unwrapData(response)
}

/**
 * Force generate or regenerate the daily plan for a given date.
 * @param {string} [date] - YYYY-MM-DD
 * @returns {Promise<Object>}
 */
export async function generateDailyPlan(date) {
  const body = date ? { date } : {}
  const response = await apiRequest('/api/student/daily-plan/generate', {
    method: 'POST',
    body,
  })
  return unwrapData(response)
}

/**
 * Get student's study availability settings.
 * @returns {Promise<{ available_minutes_per_day: number, available_study_days: string[] }>}
 */
export async function getStudyAvailability() {
  const response = await apiRequest('/api/student/daily-plan/availability')
  return unwrapData(response)
}

/**
 * Update student's study availability settings.
 * @param {{ available_minutes_per_day?: number, available_study_days?: string[] }} payload
 * @returns {Promise<{ available_minutes_per_day: number, available_study_days: string[] }>}
 */
export async function updateStudyAvailability(payload) {
  const response = await apiRequest('/api/student/daily-plan/availability', {
    method: 'PUT',
    body: payload,
  })
  return unwrapData(response)
}

/**
 * Mark a daily plan item as completed (done).
 * @param {string} itemId
 * @returns {Promise<Object>}
 */
export async function markPlanItemDone(itemId) {
  const response = await apiRequest(`/api/student/daily-plan/items/${itemId}/done`, {
    method: 'PATCH',
  })
  return unwrapRecord(response)
}

/**
 * Skip a daily plan item with a mandatory reason.
 * @param {string} itemId
 * @param {string} reason
 * @returns {Promise<Object>}
 */
export async function skipPlanItem(itemId, reason) {
  const response = await apiRequest(`/api/student/daily-plan/items/${itemId}/skip`, {
    method: 'PATCH',
    body: { reason },
  })
  return unwrapRecord(response)
}

/**
 * Shift a daily plan item to a future date.
 * @param {string} itemId
 * @param {string} targetDate - YYYY-MM-DD (must be tomorrow or later)
 * @returns {Promise<Object>}
 */
export async function shiftPlanItem(itemId, targetDate) {
  const response = await apiRequest(`/api/student/daily-plan/items/${itemId}/shift`, {
    method: 'PATCH',
    body: { target_date: targetDate },
  })
  return unwrapRecord(response)
}

/**
 * Delete a non-pinned daily plan item.
 * @param {string} itemId
 * @returns {Promise<Object>}
 */
export async function deletePlanItem(itemId) {
  return apiRequest(`/api/student/daily-plan/items/${itemId}`, {
    method: 'DELETE',
  })
}
