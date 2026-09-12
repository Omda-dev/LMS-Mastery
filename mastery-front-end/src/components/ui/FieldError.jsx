// UX-2F: the one, reusable "small red helper message under a field" pattern.
// Every inline-validated input across the app renders its error through this
// component instead of duplicating custom markup per field.
export function FieldError({ id, message }) {
  if (!message) return null
  return (
    <p id={id} role="alert" className="mt-1 text-xs font-semibold text-rose-600">
      {message}
    </p>
  )
}
