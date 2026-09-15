// Pure display/validation logic for the "AI Generation Limit" quota box in
// GenerateWithAiModal and the "Generate with AI" button in QuestionBank.jsx.
// The server (AiGenerationQuotaService / DirectQuestionGenerationController)
// is the sole source of truth for the actual numbers — this file only
// formats/derives what the UI shows from whatever snapshot it was last given
// (GET /api/questions/ai-generation-quota, or the `quota` field on a
// generate response). No timer, no localStorage — a frontend countdown here
// is display-only, ticking down from the server's own reset_in_seconds.

export const DEFAULT_QUOTA = Object.freeze({ limit: 5, used: 0, remaining: 5, reset_in_seconds: 0 })

const numberOr = (value, fallback) => {
  const numeric = Number(value)
  return Number.isFinite(numeric) ? numeric : fallback
}

// Defensive against a missing/partial/malformed server payload — never lets
// a bad response make the Generate button silently un-disable.
export function normalizeQuota(raw) {
  if (!raw || typeof raw !== 'object') return { ...DEFAULT_QUOTA }

  const limit = Math.max(0, numberOr(raw.limit, DEFAULT_QUOTA.limit))
  const used = Math.max(0, numberOr(raw.used, 0))
  const remaining = Math.max(0, numberOr(raw.remaining, limit - used))
  const resetInSeconds = Math.max(0, Math.floor(numberOr(raw.reset_in_seconds, 0)))

  return { limit, used, remaining, reset_in_seconds: resetInSeconds }
}

export function isQuotaExhausted(quota) {
  return normalizeQuota(quota).remaining <= 0
}

// The single cap a Generate request's derived total must respect —
// min(limit, remaining) collapses to remaining alone (remaining is already
// clamped within [0, limit]), matching the product spec's "max per request".
export function maxRequestable(quota) {
  return normalizeQuota(quota).remaining
}

export function canRequestCount(quota, requestedTotal) {
  const total = numberOr(requestedTotal, 0)
  return total > 0 && total <= maxRequestable(quota)
}

/** Everything the Generate button inside the modal needs to decide disabled/enabled. */
export function isGenerateDisabled({ quota, requestedTotal, formValid = true, submitting = false }) {
  if (submitting || !formValid) return true
  return !canRequestCount(quota, requestedTotal)
}

// Only the outer Question Bank button — enabled at any remaining > 0,
// including a partially-used quota (product spec section 9/10).
export function isOuterButtonDisabled(quota) {
  return isQuotaExhausted(quota)
}

// 59 -> "00:59", 5 -> "00:05", 0 -> "00:00", negative/NaN -> "00:00".
export function formatCountdown(seconds) {
  const total = Math.max(0, Math.floor(numberOr(seconds, 0)))
  const mm = String(Math.floor(total / 60)).padStart(2, '0')
  const ss = String(total % 60).padStart(2, '0')
  return `${mm}:${ss}`
}

export function outerButtonLabel(quota) {
  const q = normalizeQuota(quota)
  return isQuotaExhausted(q) ? `Generate with AI (${formatCountdown(q.reset_in_seconds)})` : 'Generate with AI'
}

export function quotaUsedLabel(quota) {
  const q = normalizeQuota(quota)
  return `${q.used} / ${q.limit} questions used`
}

// How many of `segments` small progress blocks should render filled —
// proportional to used/limit, rounded to the nearest whole segment.
export function quotaFilledSegments(quota, segments = 5) {
  const q = normalizeQuota(quota)
  if (q.limit <= 0) return 0
  return Math.min(segments, Math.round((q.used / q.limit) * segments))
}

// The quota box's own footer copy — three states (fresh / partial / exhausted).
export function quotaStatusMessage(quota) {
  const q = normalizeQuota(quota)
  if (q.remaining <= 0) {
    return `You've reached the AI generation limit for this minute. Available again in ${formatCountdown(q.reset_in_seconds)}.`
  }
  if (q.used === 0) {
    return `You can generate up to ${q.limit} AI questions every 60 seconds.`
  }
  const plural = q.remaining === 1 ? '' : 's'
  return `${q.remaining} question${plural} remaining. Resets in ${formatCountdown(q.reset_in_seconds)}.`
}

// Inline form-validation copy (product spec section 7) — distinct from the
// quota box's own status message above, shown next to the type/topic totals
// only when the configured request itself exceeds what remains.
export function overQuotaValidationMessage(quota) {
  const q = normalizeQuota(quota)
  const plural = q.remaining === 1 ? '' : 's'
  return `You have ${q.remaining} AI question${plural} remaining in the current limit.`
}
