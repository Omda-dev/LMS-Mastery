// UX-2F: reusable Laravel-422 <-> inline-field-error mapping, shared by the
// New/Edit Assessment and Blueprint editing workflows (and available to any
// future form) so every screen shows the same "red helper text under the
// field" pattern instead of a generic toast for validation failures.
//
// Laravel's standard 422 body is { message, errors: { field: [msg, ...] } }.
// api/http.js's apiRequest already copies that verbatim onto the thrown
// Error as `failure.errors` — nested/indexed keys Laravel writes itself
// (e.g. "rows.0.topic_id", "rows.0.session_ids.1") come through unchanged,
// which is exactly what lets a blueprint row error map back to its row.

export function isValidationFailure(failure) {
  return failure?.status === 422 && failure?.errors && typeof failure.errors === 'object'
}

// Flattens Laravel's { field: [msg, ...] } into { field: msg } (first message
// only — enough for a one-line inline helper).
export function fieldErrorsFromFailure(failure) {
  if (!isValidationFailure(failure)) return {}
  const flat = {}
  for (const [key, messages] of Object.entries(failure.errors)) {
    flat[key] = Array.isArray(messages) ? messages[0] : String(messages)
  }
  return flat
}

// Generic version of the same lookup, for any nested-array form (blueprint
// rows, AI-generation topics, ...): errors can arrive scoped to the whole
// field ("academic_context.topics.0.session_ids") or index-scoped into it
// ("academic_context.topics.0.session_ids.1") depending on which check
// fired. Callers only need "is this row's field wrong at all", so this
// returns the first matching message regardless of a trailing index.
// `arrayField` is the dotted path to the array itself (e.g. "rows" or
// "academic_context.topics").
export function nestedFieldError(errors, arrayField, index, field) {
  const prefix = `${arrayField}.${index}.${field}`
  if (errors[prefix]) return errors[prefix]
  const indexedKey = Object.keys(errors).find((key) => key.startsWith(`${prefix}.`))
  return indexedKey ? errors[indexedKey] : undefined
}

// Phase UX-2F's original blueprint-row-only helper — kept as a thin wrapper
// so every existing caller (AssessmentBuilder.jsx) is untouched.
export function rowFieldError(errors, index, field) {
  return nestedFieldError(errors, 'rows', index, field)
}

export function typeCountFieldError(errors, index, field) {
  return errors[`type_counts.${index}.${field}`]
}

// Scrolls to and focuses the first invalid field, identified by the
// `field-<name>` id convention every inline-validated input uses (nested
// Laravel keys like "rows.0.easy_count" are used verbatim — dots are legal
// in an HTML id and getElementById matches them as a literal string, no
// escaping needed).
//
// A nested *indexed* key such as "rows.0.session_ids.1" (one failing entry
// inside a row's session_ids array) has no DOM element of its own — only the
// row-level control "rows.0.session_ids" does. So when the exact id isn't
// found, progressively strip trailing ".<segment>" pieces and retry, landing
// on the nearest ancestor field/row that IS rendered. This is generic (not
// blueprint-specific) so it keeps working for any future nested form.
export function focusFirstError(errors) {
  const firstKey = Object.keys(errors)[0]
  if (!firstKey) return
  requestAnimationFrame(() => {
    let key = firstKey
    let el = document.getElementById(`field-${key}`)
    while (!el) {
      const lastDot = key.lastIndexOf('.')
      if (lastDot === -1) break
      key = key.slice(0, lastDot)
      el = document.getElementById(`field-${key}`)
    }
    if (!el) return
    el.scrollIntoView({ block: 'center', behavior: 'smooth' })
    el.focus?.()
  })
}

// Appended to an input's base className when that field currently has an
// error, so every screen uses the same "invalid" visual treatment.
export const errorRingClass = (hasError) =>
  hasError ? ' border-rose-400 focus:border-rose-500 focus:ring-rose-500/10' : ''
