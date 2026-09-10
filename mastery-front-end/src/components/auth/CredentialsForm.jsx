import { Eye, EyeOff } from 'lucide-react'
import { useState } from 'react'

function formatCountdown(seconds) {
  const minutes = Math.floor(seconds / 60)
  const remainder = seconds % 60
  return `${String(minutes).padStart(2, '0')}:${String(remainder).padStart(2, '0')}`
}

export function CredentialsForm({ email, password, errors, formError, notice, submitting, lockoutSeconds = 0, onEmailChange, onPasswordChange, onSubmit }) {
  const [showPassword, setShowPassword] = useState(false)
  const isLocked = lockoutSeconds > 0
  const formLocked = submitting || isLocked

  return (
    <form className="login-form" onSubmit={onSubmit} noValidate autoComplete="on">
      <fieldset disabled={formLocked} className="login-fieldset">
      {notice && <div className="login-notice" role="status">{notice}</div>}
      {isLocked && <div className="login-banner" role="alert">Too many failed attempts. Try again in {formatCountdown(lockoutSeconds)}.</div>}
      {formError && <div className="login-banner" role="alert">{formError}</div>}
      <label className="login-field">
        <span>Email</span>
        <div className="login-input-wrap">
          <input type="email" name="email" inputMode="email" autoComplete="username" autoCapitalize="none" autoCorrect="off" spellCheck="false" maxLength={254} value={email} readOnly={formLocked} onChange={(event) => onEmailChange(event.target.value)} aria-invalid={Boolean(errors.email)} aria-describedby={errors.email ? 'login-email-error' : undefined} />
        </div>
        {errors.email && <p id="login-email-error" className="login-error">{errors.email}</p>}
      </label>
      <label className="login-field">
        <span>Password</span>
        <div className="login-input-wrap">
          <input type={showPassword ? 'text' : 'password'} name="password" autoComplete="current-password" maxLength={128} value={password} readOnly={formLocked} onChange={(event) => onPasswordChange(event.target.value)} aria-invalid={Boolean(errors.password)} aria-describedby={errors.password ? 'login-password-error' : undefined} />
          <button type="button" className="login-toggle" onClick={() => setShowPassword((value) => !value)} aria-label={showPassword ? 'Hide password' : 'Show password'}>{showPassword ? <EyeOff size={16} /> : <Eye size={16} />}</button>
        </div>
        {errors.password && <p id="login-password-error" className="login-error">{errors.password}</p>}
      </label>
      </fieldset>
      <button className="login-submit" type="submit" disabled={isLocked} aria-busy={submitting}>{submitting ? 'Signing in…' : isLocked ? `Try again in ${formatCountdown(lockoutSeconds)}` : 'Sign in'}</button>
    </form>
  )
}
