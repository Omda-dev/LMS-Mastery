import { useEffect, useState } from 'react'
import { loginRequest, verifyMfaRequest } from '../../api/auth'
import { AuthVisualPanel, CredentialsForm, MfaForm } from '../../components/auth'
import '../AuthLayout.css'
import './Login.css'

const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/

function normalizeEmail(value) {
  return value.trim().toLowerCase()
}

function validateCredentials({ email, password }) {
  const errors = {}
  if (!email) errors.email = 'Email is required.'
  else if (email.length > 254 || !EMAIL_PATTERN.test(email)) errors.email = 'Enter a valid email address.'
  if (!password) errors.password = 'Password is required.'
  else if (password.length > 128) errors.password = 'Password is too long.'
  return errors
}

export default function Login({ onSuccess, onGoToRegister, notice, defaultEmail = '' }) {
  const [email, setEmail] = useState(defaultEmail)
  const [password, setPassword] = useState('')
  const [errors, setErrors] = useState({})
  const [formError, setFormError] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [mfa, setMfa] = useState(null)
  const [mfaCode, setMfaCode] = useState('')
  const [lockout, setLockout] = useState(null)

  const normalizedEmail = normalizeEmail(email)
  const lockoutSeconds = lockout?.email === normalizedEmail ? lockout.seconds : 0

  useEffect(() => {
    if (!lockout?.seconds) return undefined

    const timer = window.setInterval(() => {
      setLockout((current) => {
        if (!current || current.seconds <= 1) return null
        return { ...current, seconds: current.seconds - 1 }
      })
    }, 1000)

    return () => window.clearInterval(timer)
  }, [lockout?.seconds > 0])

  const submitCredentials = async (event) => {
    event.preventDefault()
    if (submitting || lockoutSeconds > 0) return

    const submittedEmail = normalizeEmail(email)
    const validationErrors = validateCredentials({ email: submittedEmail, password })
    setErrors(validationErrors)
    setFormError('')
    if (Object.keys(validationErrors).length) return

    setSubmitting(true)
    try {
      const result = await loginRequest({ email: submittedEmail, password })
      setLockout(null)
      if (result?.mfaRequired) {
        setMfa(result)
        setMfaCode(result.demoMode ? result.demoCode : '')
        setSubmitting(false)
        return
      }
      if (!result) throw new Error('Sign in failed. Check your email and password.')
      onSuccess(result)
    } catch (error) {
      setSubmitting(false)
      if (error.status === 429 || error.code === 'login_locked') {
        setLockout({ email: submittedEmail, seconds: Math.max(1, error.retryAfter || 300) })
        setFormError('')
      } else if (error.status === 401 && error.remainingAttempts !== null) {
        setFormError(`${error.message || 'Invalid credentials.'} ${error.remainingAttempts} attempt${error.remainingAttempts === 1 ? '' : 's'} remaining before a 5-minute lock.`)
      } else {
        setFormError(error.message || 'Unable to sign in.')
      }
    } finally {
      setPassword('')
    }
  }

  const submitMfa = async (event) => {
    event.preventDefault()
    if (submitting) return
    if (!/^\d{6}$/.test(mfaCode)) {
      setFormError('Enter the current 6-digit code.')
      return
    }

    setSubmitting(true)
    setFormError('')
    try {
      const user = await verifyMfaRequest({ challengeId: mfa.challengeId, code: mfaCode })
      onSuccess(user)
    } catch (error) {
      setFormError(error.message || 'Invalid MFA code.')
      setSubmitting(false)
    }
  }

  const returnToPassword = () => {
    setMfa(null)
    setMfaCode('')
    setFormError('')
  }

  return (
    <main className="auth-page login-page">
      <AuthVisualPanel
        title="Learn with clarity. Ask with confidence."
        description="A secure learning workspace where AMIT students access their assigned content and get grounded AI assistance from approved learning materials only."
      />
      <section className="auth-form-panel">
        <div className="auth-form-content login-card">
        <p className="auth-access-badge"><span />Secure learning access</p>
        <h2>{mfa ? 'Security verification' : 'Sign in'}</h2>
        <p className="login-lead">{mfa ? 'Privileged roles must supply a current time-based code after the password.' : 'Use your AMIT email and password to open your learning space.'}</p>
        {mfa ? (
          <MfaForm mfa={mfa} code={mfaCode} formError={formError} submitting={submitting} onCodeChange={setMfaCode} onSubmit={submitMfa} onBack={returnToPassword} />
        ) : (
          <CredentialsForm email={email} password={password} errors={errors} formError={formError} notice={notice} submitting={submitting} lockoutSeconds={lockoutSeconds} onEmailChange={setEmail} onPasswordChange={setPassword} onSubmit={submitCredentials} />
        )}
        {!mfa && <p className="login-switch">New student?{' '}<button type="button" onClick={onGoToRegister} disabled={submitting}>Create an account</button></p>}
        </div>
      </section>
    </main>
  )
}
