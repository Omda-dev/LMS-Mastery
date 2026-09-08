import { passwordRules } from '../../auth/register/registrationValidation'

const LEVELS = [
  { label: 'Very weak', className: 'is-very-weak' },
  { label: 'Weak', className: 'is-weak' },
  { label: 'Fair', className: 'is-fair' },
  { label: 'Good', className: 'is-good' },
  { label: 'Strong', className: 'is-strong' },
]

const RULE_ITEMS = [
  { key: 'length', label: '8 to 15 characters' },
  { key: 'upper', label: 'One uppercase letter' },
  { key: 'lower', label: 'One lowercase letter' },
  { key: 'number', label: 'One number' },
  { key: 'symbol', label: 'One symbol' },
]

function calculateStrength(password) {
  if (!password) return 0
  return Object.values(passwordRules(password)).filter(Boolean).length
}

export function PasswordStrength({ password }) {
  const rules = passwordRules(password)
  const score = calculateStrength(password)
  const level = LEVELS[Math.max(0, score - 1)]
  const complete = score === RULE_ITEMS.length

  return (
    <div className="password-strength" aria-live="polite">
      <div className="password-strength-track" aria-hidden="true">
        {[1, 2, 3, 4, 5].map((segment) => (
          <span key={segment} className={segment <= score ? level.className : ''} />
        ))}
      </div>
      <span className="password-strength-label">
        Password strength: <strong>{password ? (complete ? 'Strong' : level.label) : 'Not entered'}</strong>
      </span>
      <ul className="password-strength-rules">
        {RULE_ITEMS.map((item) => (
          <li key={item.key} className={rules[item.key] ? 'is-met' : ''}>{item.label}</li>
        ))}
      </ul>
    </div>
  )
}
