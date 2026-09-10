import api from './axios'

function firstValidationError(payload) {
  const errors = payload?.errors
  if (!errors || typeof errors !== 'object') return ''
  const first = Object.values(errors).flat().find((item) => typeof item === 'string' && item.trim())
  return first ? first.trim().slice(0, 180) : ''
}

function safeErrorMessage(payload, fallback) {
  if (!payload || typeof payload !== 'object') return fallback
  const message = typeof payload.message === 'string' ? payload.message.trim().slice(0, 180) : ''
  // A domain error carries a machine code as a *string* at `errors.reason`; the
  // human sentence is `payload.message`. Classic field validation never does
  // this (its values are arrays), and a real `reason` field error is an array.
  if (message && payload.errors && typeof payload.errors === 'object' && typeof payload.errors.reason === 'string') {
    return message
  }
  return firstValidationError(payload) || message || fallback
}

function statusFallback(status) {
  if (status === 401) return 'Unauthenticated. Please login again.'
  if (status === 403) return 'You do not have access to this resource.'
  if (status === 422) return 'The request could not be validated.'
  if (status === 502) return 'The chatbot service is unreachable.'
  return 'Request failed. Please try again.'
}

function toApiPath(path) {
  const raw = String(path || '')
  if (/^https?:\/\//i.test(raw)) return raw
  return raw.replace(/^\/api(?=\/|$)/, '') || '/'
}

function throwHttpError(error) {
  if (error.response) {
    const payload = error.response.data
    const failure = new Error(safeErrorMessage(payload, statusFallback(error.response.status)))
    failure.status = error.response.status
    failure.code = payload?.code
    failure.details = payload?.details
    failure.errors = payload?.errors
    failure.references = payload?.references
    failure.canRetire = Boolean(payload?.can_retire)
    failure.retryAfter = Number(payload?.retry_after) || 0
    failure.remainingAttempts = Number.isFinite(Number(payload?.remaining_attempts))
      ? Number(payload.remaining_attempts)
      : null
    failure.payload = payload
    throw failure
  }

  if (error.code === 'ECONNABORTED' || error.name === 'CanceledError') {
    throw new Error('The server took too long to respond.')
  }

  throw new Error('Unable to reach the server. Check your connection and API URL.')
}

export async function apiRequest(path, { method = 'GET', body, timeoutMs = 30000, skipAuthRedirect = false, signal } = {}) {
  try {
    const response = await api.request({
      url: toApiPath(path),
      method,
      data: body,
      timeout: timeoutMs,
      skipAuthRedirect,
      signal,
    })
    return response.data
  } catch (error) {
    throwHttpError(error)
  }
}

export async function apiUpload(path, formData, { timeoutMs = 180000, onProgress, skipAuthRedirect = false, signal } = {}) {
  try {
    const response = await api.post(toApiPath(path), formData, {
      timeout: timeoutMs,
      skipAuthRedirect,
      signal,
      onUploadProgress: onProgress
        ? (event) => onProgress(event.total ? Math.round((event.loaded / event.total) * 100) : 0)
        : undefined,
    })
    return response.data
  } catch (error) {
    throwHttpError(error)
  }
}
