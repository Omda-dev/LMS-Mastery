import { ALLOWED_COUNTRY_CODES } from './countryCodes.js'

const NAME_PATTERN = /^[A-Z][A-Za-z]*(?: [A-Za-z]+)*$/
const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/
const PHONE_PATTERN = /^\d{7,12}$/
const COUNTRY_CODE_PATTERN = /^\+[1-9]\d{0,3}$/

export function normalizeEmail(value) {
  return value.trim().toLowerCase()
}

export function digitsOnly(value) {
  return String(value || '').replace(/\D/g, '')
}

export function passwordRules(password = '') {
  return {
    length: password.length >= 8 && password.length <= 15,
    lower: /[a-z]/.test(password),
    upper: /[A-Z]/.test(password),
    number: /\d/.test(password),
    symbol: /[^A-Za-z0-9]/.test(password),
  }
}

export function validateRegistration({ name, email, password, confirmPassword, countryCode, phoneNumber }) {
  const errors = {}
  const phone = digitsOnly(phoneNumber)
  const rules = passwordRules(password)

  if (!name) errors.name = 'Name is required.'
  else if (name.length < 3) errors.name = 'Enter at least 3 characters.'
  else if (name.length > 25) errors.name = 'Name must be 25 characters or less.'
  else if (!NAME_PATTERN.test(name)) errors.name = 'Use English letters and spaces only, starting with a capital letter.'
  if (!email) errors.email = 'Email is required.'
  else if (email.length > 254 || !EMAIL_PATTERN.test(email)) errors.email = 'Enter a valid email address.'
  if (!password) errors.password = 'Password is required.'
  else if (!rules.length) errors.password = 'Password must be 8 to 15 characters.'
  else if (password.toLowerCase() === email) errors.password = 'Password cannot match your email.'
  else if (!rules.upper || !rules.lower || !rules.number || !rules.symbol) {
    errors.password = 'Include an uppercase letter, a lowercase letter, a number, and a symbol.'
  }
  if (!confirmPassword) errors.confirmPassword = 'Confirm your password.'
  else if (confirmPassword !== password) errors.confirmPassword = 'Passwords do not match.'
  if (!countryCode) errors.countryCode = 'Select a country code.'
  else if (!COUNTRY_CODE_PATTERN.test(countryCode) || !ALLOWED_COUNTRY_CODES.includes(countryCode)) {
    errors.countryCode = 'Select a valid country code.'
  }
  if (!phone) errors.phoneNumber = 'Phone number is required.'
  else if (!PHONE_PATTERN.test(phone)) errors.phoneNumber = 'Enter 7 to 12 digits only. Letters and symbols are not allowed.'

  return errors
}
