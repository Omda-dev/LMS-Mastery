import { ALLOWED_COUNTRY_CODES } from './countryCodes.js'

const NAME_PATTERN = /^[A-Z][A-Za-z]*(?: [A-Za-z]+)*$/
const EMAIL_LOCAL_PATTERN = /^[A-Za-z0-9._%+-]{1,30}$/
const ASCII_PASSWORD_PATTERN = /^[\x20-\x7E]+$/
const PHONE_PATTERN = /^\d{7,12}$/
const COUNTRY_CODE_PATTERN = /^\+[1-9]\d{0,3}$/

export const ALLOWED_EMAIL_DOMAINS = ['icloud.com', 'yahoo.com', 'gmail.com']
export const EMAIL_LOCAL_MAX = 30
export const EMAIL_INPUT_MAX = EMAIL_LOCAL_MAX + 1 + Math.max(...ALLOWED_EMAIL_DOMAINS.map((domain) => domain.length))

export function normalizeEmail(value) {
  return value.trim().toLowerCase()
}

export function stripEnglishName(value) {
  return String(value || '').replace(/[^A-Za-z ]/g, '')
}

export function stripEnglishEmail(value) {
  return String(value || '').replace(/[^A-Za-z0-9.@_%+-]/g, '')
}

export function clampRegisterEmail(value) {
  const cleaned = stripEnglishEmail(value)
  const at = cleaned.indexOf('@')
  if (at < 0) return cleaned.slice(0, EMAIL_LOCAL_MAX)

  const local = cleaned.slice(0, at).slice(0, EMAIL_LOCAL_MAX)
  const domain = cleaned.slice(at + 1).toLowerCase()
  const completed = ALLOWED_EMAIL_DOMAINS.find((allowed) => domain.startsWith(allowed))
  if (completed) return `${local}@${completed}`

  return `${local}@${domain}`
}

export function stripEnglishPassword(value) {
  return String(value || '').replace(/[^\x20-\x7E]/g, '')
}

export function isAllowedRegisterEmail(email) {
  const normalized = normalizeEmail(email)
  const at = normalized.lastIndexOf('@')
  if (at < 1) return false
  const local = normalized.slice(0, at)
  const domain = normalized.slice(at + 1)
  return EMAIL_LOCAL_PATTERN.test(local) && local.length <= EMAIL_LOCAL_MAX && ALLOWED_EMAIL_DOMAINS.includes(domain)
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
  else if (email.length > 254 || !isAllowedRegisterEmail(email)) {
    errors.email = `Use an English email ending with @${ALLOWED_EMAIL_DOMAINS.join(' or @')}.`
  }
  if (!password) errors.password = 'Password is required.'
  else if (!ASCII_PASSWORD_PATTERN.test(password)) errors.password = 'Use English letters, numbers, and symbols only.'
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
