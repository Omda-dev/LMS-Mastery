export function unwrapData(payload) {
  if (payload == null || typeof payload !== 'object') return payload
  if (Object.prototype.hasOwnProperty.call(payload, 'data') && payload.data !== undefined) {
    return payload.data
  }
  return payload
}

export function unwrapItems(payload) {
  const data = unwrapData(payload)
  if (Array.isArray(data)) return data
  if (Array.isArray(data?.items)) return data.items
  if (Array.isArray(data?.data)) return data.data
  if (Array.isArray(payload?.items)) return payload.items
  return []
}

export function unwrapRecord(payload) {
  const data = unwrapData(payload)
  if (!data || typeof data !== 'object' || Array.isArray(data)) return data
  if (data.item && typeof data.item === 'object') return data.item
  if (data.attempt && typeof data.attempt === 'object' && (data.attempt.id || !data.id)) return data.attempt
  if (data.group && typeof data.group === 'object' && (data.group.id || !data.id)) return data.group
  if (data.proposal && typeof data.proposal === 'object' && (data.proposal.id || !data.id)) return data.proposal
  return data
}

export function collectionFrom(payload) {
  const data = unwrapData(payload)
  const items = unwrapItems(payload)
  if (data && typeof data === 'object' && !Array.isArray(data)) {
    return { ...data, items }
  }
  return { items }
}

const IGNORED_ENVELOPE = new Set(['success', 'error', 'chat response received.', 'chat response received'])

function asText(value) {
  if (typeof value !== 'string') return ''
  const text = value.trim()
  if (!text || IGNORED_ENVELOPE.has(text.toLowerCase())) return ''
  return text
}

export function chatReplyFrom(payload, depth = 0) {
  if (payload == null || depth > 5) return ''
  const direct = asText(payload)
  if (direct) return direct
  if (Array.isArray(payload)) {
    for (const item of payload) {
      const hit = chatReplyFrom(item, depth + 1)
      if (hit) return hit
    }
    return ''
  }
  if (typeof payload !== 'object') return ''

  const keys = ['output', 'reply', 'response', 'answer', 'content', 'text', 'reply_text', 'generated_text', 'result']
  for (const key of keys) {
    if (!(key in payload)) continue
    const value = payload[key]
    const text = asText(value) || chatReplyFrom(value, depth + 1)
    if (text) return text
  }

  const openai = asText(payload.choices?.[0]?.message?.content || payload.choices?.[0]?.text)
  if (openai) return openai

  if (payload.data !== undefined) {
    const nested = chatReplyFrom(payload.data, depth + 1)
    if (nested) return nested
  }

  return asText(payload.message)
}

