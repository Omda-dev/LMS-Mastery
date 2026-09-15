import { describe, expect, it } from 'vitest'
import {
  describeFormMarksTotal,
  formatMarks,
  fromCents,
  hasValidPrecision,
  isTotalValid,
  sumPointsCents,
  toCents,
} from './formMarks'

describe('toCents / fromCents', () => {
  it('converts a plain decimal mark to integer cents', () => {
    expect(toCents(2.5)).toBe(250)
    expect(toCents(10)).toBe(1000)
    expect(toCents('7.25')).toBe(725)
  })

  it('treats a non-numeric value as 0 cents rather than throwing/NaN', () => {
    expect(toCents('not a number')).toBe(0)
    expect(toCents(undefined)).toBe(0)
    expect(toCents(null)).toBe(0)
  })

  it('round-trips cleanly', () => {
    expect(fromCents(toCents(1.25))).toBe(1.25)
  })
})

describe('sumPointsCents — the exact case this feature exists to fix', () => {
  it('the product example: 1 + 2 + 7 = 10, exactly', () => {
    const cents = sumPointsCents([{ points: 1 }, { points: 2 }, { points: 7 }])
    expect(cents).toBe(1000)
    expect(fromCents(cents)).toBe(10)
  })

  it('handles 0.1 + 0.2 safely in cents (raw JS float addition would not equal 0.3)', () => {
    // Sanity check that this is a genuine float trap being guarded against.
    expect(0.1 + 0.2).not.toBe(0.3)

    const cents = sumPointsCents([{ points: 0.1 }, { points: 0.2 }])
    expect(cents).toBe(30)
    expect(fromCents(cents)).toBe(0.3)
  })

  it('accepts a plain array of numbers, not only {points} objects', () => {
    expect(sumPointsCents([1, 2, 7])).toBe(1000)
  })

  it('treats an empty/missing list as zero', () => {
    expect(sumPointsCents([])).toBe(0)
    expect(sumPointsCents(null)).toBe(0)
  })
})

describe('hasValidPrecision', () => {
  it('accepts whole numbers and up-to-2-decimal values', () => {
    expect(hasValidPrecision(5)).toBe(true)
    expect(hasValidPrecision(0)).toBe(true)
    expect(hasValidPrecision(2.5)).toBe(true)
    expect(hasValidPrecision(1.25)).toBe(true)
  })

  it('rejects more than 2 decimal places', () => {
    expect(hasValidPrecision(1.111)).toBe(false)
    expect(hasValidPrecision(0.001)).toBe(false)
  })
})

describe('describeFormMarksTotal / isTotalValid', () => {
  it('is valid when the edited items sum exactly to the assessment total', () => {
    const state = describeFormMarksTotal([{ points: 1 }, { points: 2 }, { points: 7 }], 10)
    expect(state.valid).toBe(true)
    expect(state.proposed).toBe(10)
    expect(state.required).toBe(10)
    expect(isTotalValid([{ points: 1 }, { points: 2 }, { points: 7 }], 10)).toBe(true)
  })

  it('is invalid when the sum is under the total', () => {
    const state = describeFormMarksTotal([{ points: 1 }, { points: 2 }, { points: 3 }], 10)
    expect(state.valid).toBe(false)
    expect(state.proposed).toBe(6)
  })

  it('is invalid when the sum is over the total', () => {
    const state = describeFormMarksTotal([{ points: 1 }, { points: 2 }, { points: 9 }], 10)
    expect(state.valid).toBe(false)
    expect(state.proposed).toBe(12)
  })

  it('accepts a valid decimal total (1.25 + 2.75 + 6.00 = 10.00)', () => {
    expect(isTotalValid([{ points: 1.25 }, { points: 2.75 }, { points: 6 }], 10)).toBe(true)
  })
})

describe('formatMarks', () => {
  it('always renders exactly 2 decimal places', () => {
    expect(formatMarks(4)).toBe('4.00')
    expect(formatMarks(1.5)).toBe('1.50')
    expect(formatMarks(2.75)).toBe('2.75')
  })
})
