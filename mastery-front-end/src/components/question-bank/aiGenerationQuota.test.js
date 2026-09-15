import { describe, expect, it } from 'vitest'
import {
  canRequestCount,
  formatCountdown,
  isGenerateDisabled,
  isOuterButtonDisabled,
  isQuotaExhausted,
  maxRequestable,
  normalizeQuota,
  outerButtonLabel,
  overQuotaValidationMessage,
  quotaFilledSegments,
  quotaStatusMessage,
  quotaUsedLabel,
} from './aiGenerationQuota'

const quota = (overrides = {}) => ({ limit: 5, used: 0, remaining: 5, reset_in_seconds: 0, ...overrides })

describe('normalizeQuota', () => {
  it('passes through a well-formed server payload', () => {
    expect(normalizeQuota({ limit: 5, used: 3, remaining: 2, reset_in_seconds: 38 }))
      .toEqual({ limit: 5, used: 3, remaining: 2, reset_in_seconds: 38 })
  })

  it('defaults to a fresh 0/5 quota for null/undefined/malformed input', () => {
    expect(normalizeQuota(null)).toEqual({ limit: 5, used: 0, remaining: 5, reset_in_seconds: 0 })
    expect(normalizeQuota(undefined)).toEqual({ limit: 5, used: 0, remaining: 5, reset_in_seconds: 0 })
    expect(normalizeQuota('nonsense')).toEqual({ limit: 5, used: 0, remaining: 5, reset_in_seconds: 0 })
  })

  it('derives remaining from limit/used when the server omits it', () => {
    expect(normalizeQuota({ limit: 5, used: 2 })).toEqual({ limit: 5, used: 2, remaining: 3, reset_in_seconds: 0 })
  })

  it('never lets negative numbers through', () => {
    expect(normalizeQuota({ limit: 5, used: -1, remaining: -1, reset_in_seconds: -10 }))
      .toEqual({ limit: 5, used: 0, remaining: 0, reset_in_seconds: 0 })
  })
})

// 1-3: quota display at 0/5, 3/5, 5/5
describe('quotaUsedLabel', () => {
  it('renders 0 / 5 questions used', () => {
    expect(quotaUsedLabel(quota({ used: 0, remaining: 5 }))).toBe('0 / 5 questions used')
  })

  it('renders 3 / 5 questions used', () => {
    expect(quotaUsedLabel(quota({ used: 3, remaining: 2 }))).toBe('3 / 5 questions used')
  })

  it('renders 5 / 5 questions used', () => {
    expect(quotaUsedLabel(quota({ used: 5, remaining: 0 }))).toBe('5 / 5 questions used')
  })
})

// 4: remaining calculation
describe('maxRequestable', () => {
  it('is exactly the server-reported remaining count', () => {
    expect(maxRequestable(quota({ used: 3, remaining: 2 }))).toBe(2)
    expect(maxRequestable(quota({ used: 0, remaining: 5 }))).toBe(5)
    expect(maxRequestable(quota({ used: 5, remaining: 0 }))).toBe(0)
  })
})

// 5-6: request total <= remaining allowed, > remaining blocked
describe('canRequestCount', () => {
  it('allows a request at or below what remains', () => {
    expect(canRequestCount(quota({ remaining: 2 }), 2)).toBe(true)
    expect(canRequestCount(quota({ remaining: 2 }), 1)).toBe(true)
  })

  it('blocks a request above what remains', () => {
    expect(canRequestCount(quota({ remaining: 2 }), 3)).toBe(false)
  })

  it('blocks a zero or negative request', () => {
    expect(canRequestCount(quota({ remaining: 5 }), 0)).toBe(false)
    expect(canRequestCount(quota({ remaining: 5 }), -1)).toBe(false)
  })
})

// 7: exhausted quota disables generate
describe('isGenerateDisabled', () => {
  it('is disabled once quota is exhausted, even with a valid form', () => {
    expect(isGenerateDisabled({ quota: quota({ remaining: 0 }), requestedTotal: 1, formValid: true })).toBe(true)
  })

  it('is disabled when the requested total exceeds remaining', () => {
    expect(isGenerateDisabled({ quota: quota({ remaining: 3 }), requestedTotal: 4, formValid: true })).toBe(true)
  })

  it('is enabled when requested total is within remaining and the form is valid', () => {
    expect(isGenerateDisabled({ quota: quota({ remaining: 3 }), requestedTotal: 3, formValid: true })).toBe(false)
  })

  it('is disabled while submitting, or when the form itself is invalid, or when total is 0', () => {
    expect(isGenerateDisabled({ quota: quota({ remaining: 5 }), requestedTotal: 2, submitting: true })).toBe(true)
    expect(isGenerateDisabled({ quota: quota({ remaining: 5 }), requestedTotal: 2, formValid: false })).toBe(true)
    expect(isGenerateDisabled({ quota: quota({ remaining: 5 }), requestedTotal: 0 })).toBe(true)
  })
})

// 9-10: outer button disabled only at 5/5, stays enabled at any partial quota
describe('isOuterButtonDisabled', () => {
  it('is disabled only when remaining is exactly 0', () => {
    expect(isOuterButtonDisabled(quota({ used: 5, remaining: 0 }))).toBe(true)
  })

  it('stays enabled for any partial usage', () => {
    expect(isOuterButtonDisabled(quota({ used: 0, remaining: 5 }))).toBe(false)
    expect(isOuterButtonDisabled(quota({ used: 3, remaining: 2 }))).toBe(false)
    expect(isOuterButtonDisabled(quota({ used: 4, remaining: 1 }))).toBe(false)
  })
})

// 8: countdown formatting
describe('formatCountdown', () => {
  it('formats seconds as mm:ss', () => {
    expect(formatCountdown(59)).toBe('00:59')
    expect(formatCountdown(5)).toBe('00:05')
    expect(formatCountdown(0)).toBe('00:00')
    expect(formatCountdown(90)).toBe('01:30')
    expect(formatCountdown(3661)).toBe('61:01')
  })

  it('clamps negative/NaN input to 00:00', () => {
    expect(formatCountdown(-5)).toBe('00:00')
    expect(formatCountdown(NaN)).toBe('00:00')
    expect(formatCountdown(undefined)).toBe('00:00')
  })
})

describe('outerButtonLabel', () => {
  it('is the plain label when quota remains', () => {
    expect(outerButtonLabel(quota({ remaining: 3 }))).toBe('Generate with AI')
  })

  it('embeds a live countdown once exhausted', () => {
    expect(outerButtonLabel(quota({ remaining: 0, reset_in_seconds: 47 }))).toBe('Generate with AI (00:47)')
  })
})

describe('isQuotaExhausted', () => {
  it('is true only at remaining 0', () => {
    expect(isQuotaExhausted(quota({ remaining: 0 }))).toBe(true)
    expect(isQuotaExhausted(quota({ remaining: 1 }))).toBe(false)
  })
})

describe('quotaFilledSegments', () => {
  it('maps used/limit onto the requested number of segments', () => {
    expect(quotaFilledSegments(quota({ used: 0, limit: 5 }), 5)).toBe(0)
    expect(quotaFilledSegments(quota({ used: 3, limit: 5 }), 5)).toBe(3)
    expect(quotaFilledSegments(quota({ used: 5, limit: 5 }), 5)).toBe(5)
  })
})

describe('quotaStatusMessage', () => {
  it('describes a fresh quota', () => {
    expect(quotaStatusMessage(quota({ used: 0, remaining: 5 }))).toBe('You can generate up to 5 AI questions every 60 seconds.')
  })

  it('describes a partially used quota with a countdown', () => {
    expect(quotaStatusMessage(quota({ used: 3, remaining: 2, reset_in_seconds: 38 })))
      .toBe('2 questions remaining. Resets in 00:38.')
  })

  it('uses singular phrasing for exactly one remaining', () => {
    expect(quotaStatusMessage(quota({ used: 4, remaining: 1, reset_in_seconds: 10 })))
      .toBe('1 question remaining. Resets in 00:10.')
  })

  it('describes an exhausted quota with a countdown', () => {
    expect(quotaStatusMessage(quota({ used: 5, remaining: 0, reset_in_seconds: 27 })))
      .toBe("You've reached the AI generation limit for this minute. Available again in 00:27.")
  })
})

describe('overQuotaValidationMessage', () => {
  it('matches the product-spec inline validation copy', () => {
    expect(overQuotaValidationMessage(quota({ remaining: 2 }))).toBe('You have 2 AI questions remaining in the current limit.')
    expect(overQuotaValidationMessage(quota({ remaining: 1 }))).toBe('You have 1 AI question remaining in the current limit.')
    expect(overQuotaValidationMessage(quota({ remaining: 0 }))).toBe('You have 0 AI questions remaining in the current limit.')
  })
})
