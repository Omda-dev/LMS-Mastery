import { describe, expect, it } from 'vitest'
import {
  ACTIVITY_TYPE,
  ITEM_STATUS,
  PRIORITY_LEVEL,
  STUDY_DAYS,
  activityTypeLabel,
  calculateCapacityProgress,
  priorityLabel,
  priorityTone,
  sortDailyPlanItems,
  validateShiftDate,
  validateSkipReason,
} from './dailyPlan'

describe('dailyPlan domain logic', () => {
  describe('priority labels and tones', () => {
    it('maps priority 0 to Urgent (Exam Soon) with rose tone', () => {
      expect(priorityLabel(0)).toBe('Urgent (Exam Soon)')
      expect(priorityTone(0)).toBe('rose')
      expect(priorityLabel('0')).toBe('Urgent (Exam Soon)')
      expect(priorityTone('0')).toBe('rose')
    })

    it('maps priority 1 to High Priority with amber tone', () => {
      expect(priorityLabel(1)).toBe('High Priority')
      expect(priorityTone(1)).toBe('amber')
      expect(priorityLabel('1')).toBe('High Priority')
      expect(priorityTone('1')).toBe('amber')
    })

    it('maps priority 2 to Medium Priority with blue tone', () => {
      expect(priorityLabel(2)).toBe('Medium Priority')
      expect(priorityTone(2)).toBe('blue')
      expect(priorityLabel('2')).toBe('Medium Priority')
      expect(priorityTone('2')).toBe('blue')
    })

    it('maps null or standard priority to Standard with slate tone', () => {
      expect(priorityLabel(null)).toBe('Standard')
      expect(priorityTone(null)).toBe('slate')
      expect(priorityLabel(undefined)).toBe('Standard')
      expect(priorityTone(undefined)).toBe('slate')
      expect(priorityLabel(99)).toBe('Standard')
    })
  })

  describe('activity type labels', () => {
    it('returns clean human-readable activity labels', () => {
      expect(activityTypeLabel('study_session')).toBe('Study Session')
      expect(activityTypeLabel('practice')).toBe('Practice')
      expect(activityTypeLabel('exam_prep')).toBe('Exam Prep')
      expect(activityTypeLabel('exam')).toBe('Exam Prep')
      expect(activityTypeLabel('revision')).toBe('Revision')
      expect(activityTypeLabel('unknown')).toBe('Activity')
    })
  })

  describe('calculateCapacityProgress', () => {
    it('computes percentage and status within normal study budget', () => {
      const result = calculateCapacityProgress(60, 120)
      expect(result.percentage).toBe(50)
      expect(result.isOverCapacity).toBe(false)
      expect(result.isNearCapacity).toBe(false)
      expect(result.planned).toBe(60)
      expect(result.capacity).toBe(120)
    })

    it('identifies near-capacity when planned time is >= 90%', () => {
      const result = calculateCapacityProgress(110, 120)
      expect(result.percentage).toBe(92)
      expect(result.isOverCapacity).toBe(false)
      expect(result.isNearCapacity).toBe(true)
    })

    it('identifies over-capacity and clamps percentage at 100', () => {
      const result = calculateCapacityProgress(150, 120)
      expect(result.percentage).toBe(100)
      expect(result.isOverCapacity).toBe(true)
      expect(result.isNearCapacity).toBe(false)
    })

    it('guards against negative or zero capacity', () => {
      const result = calculateCapacityProgress(30, 0)
      expect(result.capacity).toBe(15) // Clamped to minimum safe 15 mins
    })
  })

  describe('validateSkipReason', () => {
    it('rejects empty or whitespace reason', () => {
      expect(validateSkipReason('').valid).toBe(false)
      expect(validateSkipReason('   ').valid).toBe(false)
      expect(validateSkipReason(null).valid).toBe(false)
    })

    it('accepts meaningful skip reason', () => {
      const result = validateSkipReason('Doctor appointment in the afternoon')
      expect(result.valid).toBe(true)
      expect(result.error).toBeUndefined()
    })
  })

  describe('validateShiftDate', () => {
    const today = '2026-09-16'

    it('rejects missing or empty date', () => {
      expect(validateShiftDate('', today).valid).toBe(false)
      expect(validateShiftDate(null, today).valid).toBe(false)
    })

    it('rejects malformed date string', () => {
      expect(validateShiftDate('tomorrow', today).valid).toBe(false)
      expect(validateShiftDate('16/09/2026', today).valid).toBe(false)
    })

    it('rejects today or past date', () => {
      expect(validateShiftDate('2026-09-15', today).valid).toBe(false)
      expect(validateShiftDate('2026-09-16', today).valid).toBe(false)
    })

    it('accepts tomorrow or future date', () => {
      expect(validateShiftDate('2026-09-17', today).valid).toBe(true)
      expect(validateShiftDate('2026-09-25', today).valid).toBe(true)
    })
  })

  describe('sortDailyPlanItems', () => {
    it('sorts pending before completed and skipped', () => {
      const items = [
        { id: '1', status: ITEM_STATUS.COMPLETED, priority: 0 },
        { id: '2', status: ITEM_STATUS.PENDING, priority: 2 },
        { id: '3', status: ITEM_STATUS.SKIPPED, priority: 0 },
      ]

      const sorted = sortDailyPlanItems(items)
      expect(sorted[0].id).toBe('2')
      expect(sorted[1].id).toBe('1')
      expect(sorted[2].id).toBe('3')
    })

    it('prioritizes pinned items first within same status', () => {
      const items = [
        { id: '1', status: ITEM_STATUS.PENDING, priority: 1, is_pinned: false },
        { id: '2', status: ITEM_STATUS.PENDING, priority: 1, is_pinned: true },
      ]

      const sorted = sortDailyPlanItems(items)
      expect(sorted[0].id).toBe('2')
      expect(sorted[1].id).toBe('1')
    })

    it('sorts by deterministic priority level (0 -> 1 -> 2 -> null)', () => {
      const items = [
        { id: 'std', status: ITEM_STATUS.PENDING, priority: null },
        { id: 'med', status: ITEM_STATUS.PENDING, priority: 2 },
        { id: 'urg', status: ITEM_STATUS.PENDING, priority: 0 },
        { id: 'high', status: ITEM_STATUS.PENDING, priority: 1 },
      ]

      const sorted = sortDailyPlanItems(items)
      expect(sorted.map((i) => i.id)).toEqual(['urg', 'high', 'med', 'std'])
    })
  })
})
