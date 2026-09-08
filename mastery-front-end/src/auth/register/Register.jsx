import { useState } from 'react'
import { registerRequest } from '../../api/auth'
import { AuthVisualPanel, RegisterForm } from '../../components/auth'
import { savePendingProfile } from '../../context/UserContext'
import { digitsOnly, normalizeEmail, validateRegistration } from './registrationValidation'
import '../AuthLayout.css'
import './Register.css'

const INITIAL_VALUES = {
  name: '',
  email: '',
  password: '',
  confirmPassword: '',
  countryCode: '+20',
  phoneNumber: '',
}

export default function Register({ onRegistered, onGoToLogin }) {
  const [values, setValues] = useState(INITIAL_VALUES)
  const [errors, setErrors] = useState({})
  const [formError, setFormError] = useState('')
  const [submitting, setSubmitting] = useState(false)

  const updateValue = (field, value) => {
    setValues((current) => ({ ...current, [field]: value }))
  }

  const submit = async (event) => {
    event.preventDefault()
    if (submitting) return

    const payload = {
      ...values,
      name: values.name.trim(),
      email: normalizeEmail(values.email),
      phoneNumber: digitsOnly(values.phoneNumber),
    }
    const validationErrors = validateRegistration(payload)
    setErrors(validationErrors)
    setFormError('')
    if (Object.keys(validationErrors).length) return

    setSubmitting(true)
    try {
      await registerRequest({
        name: payload.name,
        email: payload.email,
        password: payload.password,
        passwordConfirmation: payload.confirmPassword,
        countryCode: payload.countryCode,
        phoneNumber: payload.phoneNumber,
      })
      savePendingProfile({ email: payload.email, phone: `${payload.countryCode}${payload.phoneNumber}` })
      onRegistered(payload.email)
    } catch (error) {
      setFormError(error.message || 'Unable to create the account.')
    } finally {
      setValues((current) => ({ ...current, password: '', confirmPassword: '' }))
      setSubmitting(false)
    }
  }

  return (
    <main className="auth-page register-page">
      <AuthVisualPanel
        badge="Create your AMIT learning account"
        title="Start learning. Build real mastery."
        description="Join your assigned programming courses, practise with focused activities, and follow your learning progress from one secure workspace."
        steps={['Create your account', 'Join your courses', 'Practice your skills', 'Track your mastery']}
      />
      <section className="auth-form-panel">
        <div className="auth-form-content register-card">
        <p className="auth-access-badge"><span />Secure student registration</p>
        <h2>Create account</h2>
        <p className="register-lead">Enter your name, email, phone number, and password to create an account.</p>
        <RegisterForm values={values} errors={errors} formError={formError} submitting={submitting} onChange={updateValue} onSubmit={submit} />
        <p className="register-switch">Already registered?{' '}<button type="button" onClick={onGoToLogin}>Sign in</button></p>
        </div>
      </section>
    </main>
  )
}
