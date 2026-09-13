import { Check, ChevronDown, Eye, EyeOff } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { COUNTRY_CODES } from '../../auth/register/countryCodes.js'
import { ALLOWED_EMAIL_DOMAINS, EMAIL_INPUT_MAX, clampRegisterEmail, digitsOnly, stripEnglishName, stripEnglishPassword } from '../../auth/register/registrationValidation'
import { PasswordStrength } from './PasswordStrength'

function CountryFlag({ iso, flag }) {
  const [failed, setFailed] = useState(false)

  if (failed) {
    return <span className="register-flag-emoji" aria-hidden="true">{flag}</span>
  }

  return (
    <img
      className="register-flag"
      src={`https://flagcdn.com/w40/${iso}.png`}
      srcSet={`https://flagcdn.com/w80/${iso}.png 2x`}
      alt=""
      width="20"
      height="14"
      onError={() => setFailed(true)}
    />
  )
}

function CountryCodeSelect({ value, error, onChange }) {
  const [open, setOpen] = useState(false)
  const rootRef = useRef(null)
  const selected = COUNTRY_CODES.find((country) => country.code === value) || COUNTRY_CODES[0]

  useEffect(() => {
    const handlePointerDown = (event) => {
      if (!rootRef.current?.contains(event.target)) setOpen(false)
    }
    document.addEventListener('pointerdown', handlePointerDown)
    return () => document.removeEventListener('pointerdown', handlePointerDown)
  }, [])

  return (
    <div ref={rootRef} className="register-country">
      <button
        type="button"
        className="register-country-trigger"
        aria-label="Country code"
        aria-haspopup="listbox"
        aria-expanded={open}
        aria-invalid={Boolean(error)}
        onClick={() => setOpen((current) => !current)}
      >
        <CountryFlag iso={selected.iso} flag={selected.flag} />
        <span>{selected.code}</span>
        <ChevronDown size={14} />
      </button>
      {open && (
        <ul className="register-country-menu" role="listbox">
          {COUNTRY_CODES.map((country) => {
            const active = country.code === selected.code
            return (
              <li key={country.code}>
                <button
                  type="button"
                  role="option"
                  aria-selected={active}
                  onClick={() => {
                    onChange(country.code)
                    setOpen(false)
                  }}
                >
                  <CountryFlag iso={country.iso} flag={country.flag} />
                  <span className="register-country-name">{country.name}</span>
                  <span className="register-country-code">{country.code}</span>
                  {active && <Check size={14} />}
                </button>
              </li>
            )
          })}
        </ul>
      )}
    </div>
  )
}

function PasswordField({ label, name, value, error, describedBy, onChange }) {
  const [visible, setVisible] = useState(false)

  return (
    <label className="register-field">
      <span>{label}</span>
      <div className="register-input-wrap">
        <input
          type={visible ? 'text' : 'password'}
          name={name}
          autoComplete="new-password"
          minLength={8}
          maxLength={15}
          value={value}
          lang="en"
          dir="ltr"
          spellCheck="false"
          onChange={(event) => onChange(stripEnglishPassword(event.target.value).slice(0, 15))}
          aria-invalid={Boolean(error)}
          aria-describedby={describedBy}
        />
        <button type="button" className="register-toggle" onClick={() => setVisible((current) => !current)} aria-label={visible ? `Hide ${label.toLowerCase()}` : `Show ${label.toLowerCase()}`}>
          {visible ? <EyeOff size={16} /> : <Eye size={16} />}
        </button>
      </div>
    </label>
  )
}

export function RegisterForm({ values, errors, formError, submitting, onChange, onSubmit }) {
  return (
    <form className="register-form" onSubmit={onSubmit} noValidate autoComplete="on">
      {formError && <div className="register-banner" role="alert">{formError}</div>}
      <label className="register-field">
        <span>Name</span>
        <div className="register-input-wrap">
          <input
            type="text"
            name="name"
            lang="en"
            dir="ltr"
            autoComplete="name"
            autoCorrect="off"
            spellCheck="false"
            maxLength={25}
            value={values.name}
            onChange={(event) => onChange('name', stripEnglishName(event.target.value))}
            aria-invalid={Boolean(errors.name)}
            aria-describedby={errors.name ? 'register-name-error' : undefined}
          />
        </div>
        {errors.name && <p id="register-name-error" className="register-error">{errors.name}</p>}
      </label>
      <label className="register-field">
        <span>Email</span>
        <div className="register-input-wrap">
          <input
            type="email"
            name="email"
            lang="en"
            dir="ltr"
            inputMode="email"
            autoComplete="username"
            autoCapitalize="none"
            autoCorrect="off"
            spellCheck="false"
            maxLength={EMAIL_INPUT_MAX}
            value={values.email}
            onChange={(event) => onChange('email', clampRegisterEmail(event.target.value))}
            aria-invalid={Boolean(errors.email)}
            aria-describedby={errors.email ? 'register-email-error register-email-hint' : 'register-email-hint'}
          />
        </div>
        <div id="register-email-hint" className="register-allowed-emails">
          <span className="register-allowed-label">Allowed emails</span>
          <ul className="register-allowed-list">
            {ALLOWED_EMAIL_DOMAINS.map((domain) => (
              <li key={domain} className="register-allowed-domain">@{domain}</li>
            ))}
          </ul>
        </div>
        {errors.email && <p id="register-email-error" className="register-error">{errors.email}</p>}
      </label>
      <label className="register-field">
        <span>Phone number</span>
        <div className="register-phone-wrap">
          <CountryCodeSelect value={values.countryCode} error={errors.countryCode} onChange={(value) => onChange('countryCode', value)} />
          <input
            type="tel"
            name="phone_number"
            inputMode="numeric"
            autoComplete="tel-national"
            pattern="[0-9]*"
            maxLength={12}
            value={values.phoneNumber}
            onChange={(event) => onChange('phoneNumber', digitsOnly(event.target.value).slice(0, 12))}
            aria-invalid={Boolean(errors.phoneNumber || errors.countryCode)}
            aria-describedby={errors.phoneNumber ? 'register-phone-error' : errors.countryCode ? 'register-country-error' : 'register-phone-hint'}
          />
        </div>
        {errors.countryCode && <p id="register-country-error" className="register-error">{errors.countryCode}</p>}
        {errors.phoneNumber ? <p id="register-phone-error" className="register-error">{errors.phoneNumber}</p> : <p id="register-phone-hint" className="register-rules">Required. Digits only, 7 to 12 numbers. Country code is selected separately.</p>}
      </label>
      <div>
        <PasswordField label="Password" name="password" value={values.password} error={errors.password} describedBy={errors.password ? 'register-password-error' : 'register-password-rules'} onChange={(value) => onChange('password', value)} />
        <PasswordStrength password={values.password} />
        {errors.password ? <p id="register-password-error" className="register-error">{errors.password}</p> : <p id="register-password-rules" className="register-rules">Required: 8–15 characters, uppercase, lowercase, number, and symbol.</p>}
      </div>
      <div>
        <PasswordField label="Confirm password" name="password_confirmation" value={values.confirmPassword} error={errors.confirmPassword} describedBy={errors.confirmPassword ? 'register-confirm-error' : undefined} onChange={(value) => onChange('confirmPassword', value)} />
        {errors.confirmPassword && <p id="register-confirm-error" className="register-error">{errors.confirmPassword}</p>}
      </div>
      <button className="register-submit" type="submit" disabled={submitting}>{submitting ? 'Creating account…' : 'Create account'}</button>
    </form>
  )
}
