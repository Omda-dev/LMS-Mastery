import axios from 'axios'

function resolveApiBaseUrl() {
  const raw = String(
    import.meta.env.VITE_API_BASE_URL
    || import.meta.env.VITE_API_URL
    || '/api',
  ).trim().replace(/\/$/, '')

  if (!raw) return '/api'
  if (/\/api$/i.test(raw)) return raw
  return `${raw}/api`
}

export const API_BASE_URL = resolveApiBaseUrl()
export const BACKEND_ROOT_URL = API_BASE_URL.replace(/\/api$/, '') || ''

const api = axios.create({
  baseURL: API_BASE_URL,
  timeout: 30000,
  withCredentials: true,
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
  },
  xsrfCookieName: 'XSRF-TOKEN',
  xsrfHeaderName: 'X-XSRF-TOKEN',
})

api.interceptors.request.use((config) => {
  if (config.data instanceof FormData) {
    delete config.headers['Content-Type']
  }
  return config
})

api.interceptors.response.use(
  (response) => response,
  (error) => {
    const status = error.response?.status
    const url = String(error.config?.url || '')
    const skip = error.config?.skipAuthRedirect || /\/auth\/(login|register|mfa)/i.test(url)
    if (status === 401 && !skip) {
      window.dispatchEvent(new CustomEvent('mastery:unauthorized'))
    }
    return Promise.reject(error)
  },
)

export default api