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

// الباك إند بيرجّع url بادئة بـ /api، و baseURL بتاع axios بينتهي بـ /api كمان،
// فلازم نشيل البادئة وإلا الطلب يروح على /api/api/... ويرجع 404.
const materialPath = (source) => String(source?.url || '').replace(/^\/?api\//, '/')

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

// لينك مباشر بيعرض الملف بدل ما ينزّله. الـ PDF والصور بيتفتحوا بيه على طول
// من غير blob — المتصفح بيجيبه بنفسه بالكوكيز، وبيقدر يجيبه على أجزاء، والعارض
// بيشتغل معاه عادي حتى لو الملف كبير.
export const materialInlineUrl = (source) =>
  `${API_BASE_URL}${materialPath(source)}?inline=1`

// التنزيل بقى لينك عادي بدل ما نجيب الملف بجافاسكريبت ونعمله anchor مخفي —
// الطريقة القديمة بتفشل ساعات لأن الضغطة بتحصل بعد ما الـ fetch يخلص،
// فالمتصفح بيعتبرها مش نابعة من المستخدم ويمنعها.
export const materialDownloadUrl = (source) => `${API_BASE_URL}${materialPath(source)}`

// الملف بيرجع من الباك إند بـ Content-Disposition: attachment، فلو فتحناه على طول
// المتصفح ينزّله. بنجيبه blob وناخد نسخة بالنوع الصح عشان نقدر نعرضه جوه النظام.
export const fetchChatMaterial = async (source) => {
  if (!source?.url || source.url === '#') throw new Error('This material has no file attached.')

  // arraybuffer مش blob: بيرجّع البايتات زي ما هي بالظبط، من غير ما نعتمد على
  // النوع اللي السيرفر بعته — ودا مهم عشان الـ PDF يفضل سليم بايت ببايت.
  const response = await api.get(materialPath(source), {
    responseType: 'arraybuffer',
    timeout: 120000,
  })
  const extension = materialExtension(source)
  const headerType = String(response.headers?.['content-type'] || '').split(';')[0].trim()
  // نوع الهيدر بيبقى octet-stream كتير، فالامتداد أدق منه لما يكون معروف.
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
  if (!source.url || source.url === '#') return

  const { blob } = await fetchChatMaterial(source)
  saveBlob(blob, source.title)
}
