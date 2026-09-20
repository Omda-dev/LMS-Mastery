import api, { API_BASE_URL } from './axiosInstance'
import { chatReplyFrom, unwrapData } from './unwrap'

export const sendChatMessage = async (message, extras = {}) => {
  try {
    const response = await api.post('/chat', { message, ...extras }, {
      timeout: 180000,
    })

    const reply = chatReplyFrom(response.data)
    const data = unwrapData(response.data) || {}
    return { text: reply || 'No reply returned.', sources: Array.isArray(data.sources) ? data.sources : [] }
  } catch (error) {
    if (error.response) {
      const status = error.response.status
      const fallback = chatReplyFrom(error.response.data)
      const errorMsg = error.response.data?.message
      const failure = new Error(
        status === 401 ? 'Unauthenticated. Please login again.'
          : status === 422 ? (errorMsg || 'Validation Error: Message is required.')
            : status === 502 ? 'AI Chatbot Service Currently Unavailable.'
              : (fallback || errorMsg || `Server Error: ${status}`),
      )
      failure.status = status
      throw failure
    }

    if (error.code === 'ECONNABORTED') {
      const failure = new Error('The chatbot took too long to respond.')
      failure.status = 408
      throw failure
    }

    throw error
  }
}

// The backend returns a url prefixed with /api, and the axios baseURL already
// ends in /api, so the prefix has to come off — otherwise the request goes to
// /api/api/... and 404s.
const materialPath = (source) => {
  const url = String(source?.url || '').trim()
  if (url && url !== '#') {
    return url.replace(/^\/?api\//, '/')
  }

  const id = String(source?.id || '')
  if (/^\d+$/.test(id)) {
    return `/materials/${id}/download`
  }

  return ''
}

const EXTENSION_TYPES = {
  pdf: 'application/pdf',
  png: 'image/png',
  jpg: 'image/jpeg',
  jpeg: 'image/jpeg',
  gif: 'image/gif',
  webp: 'image/webp',
  svg: 'image/svg+xml',
  txt: 'text/plain',
  md: 'text/markdown',
  csv: 'text/csv',
  json: 'application/json',
  py: 'text/x-python',
  ipynb: 'application/x-ipynb+json',
}

export const materialExtension = (source) =>
  (String(source?.title || source?.url || '').split('.').pop() || '').toLowerCase()

// A direct link that displays the file rather than downloading it. PDFs and
// images open straight from it with no blob: the browser fetches it itself with
// the cookies, can request ranges, and the viewer works even on a large file.
export const materialInlineUrl = (source) =>
  `${API_BASE_URL}${materialPath(source)}?inline=1`

// Downloading is a plain link now, rather than fetching the file in JavaScript
// and clicking a hidden anchor. That older approach fails intermittently: the
// click happens after the fetch resolves, so the browser no longer treats it as
// user-initiated and blocks it.
export const materialDownloadUrl = (source) => `${API_BASE_URL}${materialPath(source)}`

// The backend sends the file with Content-Disposition: attachment, so opening it
// directly would download it. Fetching it as a blob and re-typing that copy is
// what lets it be displayed inside the portal.
export const fetchChatMaterial = async (source) => {
  if (!materialPath(source)) throw new Error('This material has no file attached.')

  // arraybuffer rather than blob: it returns the bytes exactly as they are,
  // without depending on the type the server reported — which is what keeps a PDF
  // intact byte for byte.
  const response = await api.get(materialPath(source), {
    responseType: 'arraybuffer',
    timeout: 120000,
  })
  const extension = materialExtension(source)
  const headerType = String(response.headers?.['content-type'] || '').split(';')[0].trim()
  // The header type is often octet-stream, so a known extension is more reliable.
  const type = EXTENSION_TYPES[extension]
    || (headerType && headerType !== 'application/octet-stream' ? headerType : '')
    || 'application/octet-stream'

  return { blob: new Blob([response.data], { type }), type, extension }
}

export const saveBlob = (blob, filename) => {
  const url = URL.createObjectURL(blob)
  const anchor = document.createElement('a')
  anchor.href = url
  anchor.download = filename || 'learning-material'
  anchor.click()
  URL.revokeObjectURL(url)
}

export const downloadChatMaterial = async (source) => {
  if (!materialPath(source)) return

  const { blob } = await fetchChatMaterial(source)
  saveBlob(blob, source.title)
}
