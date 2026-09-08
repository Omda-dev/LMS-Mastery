import api from './axiosInstance'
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

export const downloadChatMaterial = async (source) => {
  if (!source.url || source.url === '#') return

  // الباك إند بيرجّع url بادئة بـ /api، و baseURL بتاع axios بينتهي بـ /api كمان،
  // فلازم نشيل البادئة وإلا الطلب يروح على /api/api/... ويرجع 404.
  const path = source.url.replace(/^\/?api\//, '/')

  const response = await api.get(path, { responseType: 'blob' })
  const url = URL.createObjectURL(response.data)
  const anchor = document.createElement('a')
  anchor.href = url
  anchor.download = source.title || 'learning-material'
  anchor.click()
  URL.revokeObjectURL(url)
}
