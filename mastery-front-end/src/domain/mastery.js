// Mastery band + confidence presentation. Mirrors App\Enums\Enums\MasteryBandEnum
// on the backend; keep the values in sync.

export const MASTERY_BAND = Object.freeze({
  STRONG: 'strong',
  DEVELOPING: 'developing',
  WEAK: 'weak',
  INSUFFICIENT_DATA: 'insufficient_data',
  NOT_STARTED: 'not_started',
})

const BAND_META = Object.freeze({
  [MASTERY_BAND.STRONG]: { label: 'Strong', tone: 'mint', bar: 'bg-emerald-500', stroke: 'stroke-emerald-500' },
  [MASTERY_BAND.DEVELOPING]: { label: 'Developing', tone: 'amber', bar: 'bg-amber-500', stroke: 'stroke-amber-500' },
  [MASTERY_BAND.WEAK]: { label: 'Weak', tone: 'rose', bar: 'bg-rose-500', stroke: 'stroke-rose-500' },
  [MASTERY_BAND.INSUFFICIENT_DATA]: { label: 'Insufficient data', tone: 'slate', bar: 'bg-slate-400', stroke: 'stroke-slate-400' },
  [MASTERY_BAND.NOT_STARTED]: { label: 'Not started', tone: 'slate', bar: 'bg-slate-400', stroke: 'stroke-slate-400' },
})

const FALLBACK_META = { label: 'Insufficient data', tone: 'slate', bar: 'bg-slate-400', stroke: 'stroke-slate-400' }

// Resolve band metadata from an enum value ("weak"), a legacy label ("Weak"),
// or "Insufficient Data" style text. Returns { label, tone, bar }.
export function masteryBand(value) {
  const key = String(value ?? '').trim().toLowerCase().replace(/\s+/g, '_')
  return BAND_META[key] || FALLBACK_META
}

// Derive a band enum value from a numeric score when the API sent none.
export function bandFromScore(score) {
  const n = Number(score) || 0
  if (n >= 80) return MASTERY_BAND.STRONG
  if (n >= 60) return MASTERY_BAND.DEVELOPING
  if (n > 0) return MASTERY_BAND.WEAK
  return MASTERY_BAND.INSUFFICIENT_DATA
}

// Confidence is stored as 0..1 (evidence volume, capped). Present it in words.
export function confidenceLabel(value) {
  const n = Number(value)
  if (!Number.isFinite(n) || n <= 0) return 'No data'
  if (n < 0.4) return 'Low'
  if (n < 0.8) return 'Medium'
  return 'High'
}

// Filter chips for the mastery list.
export const BAND_FILTERS = Object.freeze([
  { id: 'all', label: 'All' },
  { id: MASTERY_BAND.WEAK, label: 'Weak' },
  { id: MASTERY_BAND.DEVELOPING, label: 'Developing' },
  { id: MASTERY_BAND.STRONG, label: 'Strong' },
])

export function sortByWeakest(topics = []) {
  return [...topics].sort((a, b) => (Number(a.score) || 0) - (Number(b.score) || 0))
}

// Short "when was this last calculated" label, e.g. "today", "3 days ago", "4 Jun".
export function formatRelativeDay(value) {
  if (!value) return ''
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return ''
  const days = Math.floor((Date.now() - date.getTime()) / 86400000)
  if (days <= 0) return 'today'
  if (days === 1) return 'yesterday'
  if (days < 7) return `${days} days ago`
  return date.toLocaleDateString(undefined, { day: 'numeric', month: 'short' })
}
