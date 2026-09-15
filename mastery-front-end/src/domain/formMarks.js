// Pure, testable helpers for Manual Override of AI-Allocated Question Marks
// (Form Assembly is the chosen editing surface — see the completed audit).
// Cents-safe arithmetic throughout, mirroring the backend's own integer-cents
// comparison in AssessmentAssemblyController::updateMarks() — never raw
// float equality (the documented 14.99-vs-15.00 / 0.1+0.2 rounding risk).
// Nothing here touches the DOM or fires a network request; FormAssembly.jsx
// calls into these for the edit-mode running-total/validity display and the
// Save-button gate.

/** A single value, rounded to the nearest cent — the one place float
 * imprecision is ever allowed to enter, and only ever by ±0.5 cents. */
export function toCents(value) {
  const number = Number(value)
  return Number.isFinite(number) ? Math.round(number * 100) : 0
}

export function fromCents(cents) {
  return (Number(cents) || 0) / 100
}

/**
 * Sums a list of marks in integer cents — each value is rounded to cents
 * BEFORE being added, so accumulated float drift (0.1 + 0.2 !== 0.3 in raw
 * JS floats) never has a chance to build up across many items.
 *
 * @param {Array<{points?: number|string}|number|string>} items
 */
export function sumPointsCents(items) {
  return (Array.isArray(items) ? items : []).reduce(
    (total, item) => total + toCents(item && typeof item === 'object' ? item.points : item),
    0,
  )
}

/**
 * Whether a single value has at most 2 decimal places — mirrors
 * UpdateFormMarksRequest's own cents-based precision check exactly, so the
 * frontend rejects the same inputs the backend would.
 */
export function hasValidPrecision(value) {
  const number = Number(value)
  if (!Number.isFinite(number)) return false
  return Math.abs(Math.round(number * 100) - number * 100) < 0.001
}

/**
 * The single source of truth for the form-level "Allocated: X / Y" display
 * and the Save-button gate. `totalMarks` is the assessment's own blueprint
 * total; `items` is the currently-EDITED set of {points} for this form.
 *
 * @param {Array<{points?: number|string}>} items
 * @param {number|string} totalMarks
 */
export function describeFormMarksTotal(items, totalMarks) {
  const proposedCents = sumPointsCents(items)
  const requiredCents = toCents(totalMarks)

  return {
    proposedCents,
    requiredCents,
    proposed: fromCents(proposedCents),
    required: fromCents(requiredCents),
    valid: proposedCents === requiredCents,
  }
}

/** Convenience boolean-only form of describeFormMarksTotal(), for a quick gate check. */
export function isTotalValid(items, totalMarks) {
  return describeFormMarksTotal(items, totalMarks).valid
}

/** Display formatting — always exactly 2 decimal places, derived from the
 * same cents value the validity check itself uses (never a second,
 * independently-rounded computation). */
export function formatMarks(value) {
  return fromCents(toCents(value)).toFixed(2)
}
