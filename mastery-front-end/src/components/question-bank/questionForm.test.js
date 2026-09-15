import { describe, expect, it } from 'vitest'
import { deriveDiplomaIdFromTopic } from './questionForm'

const topics = [
  { id: 't1', name: 'Topic One', diploma_node_id: 'd1' },
  { id: 't2', name: 'Topic Two', diploma_node_id: 'd2' },
  { id: 't3', name: 'Topic with no diploma link', diploma_node_id: null },
]

describe('deriveDiplomaIdFromTopic', () => {
  it("returns the topic's diploma_node_id when the topic is found", () => {
    expect(deriveDiplomaIdFromTopic('t1', topics)).toBe('d1')
    expect(deriveDiplomaIdFromTopic('t2', topics)).toBe('d2')
  })

  it('returns an empty string (never throws) when no topic_id is given', () => {
    expect(deriveDiplomaIdFromTopic('', topics)).toBe('')
    expect(deriveDiplomaIdFromTopic(undefined, topics)).toBe('')
    expect(deriveDiplomaIdFromTopic(null, topics)).toBe('')
  })

  it('fails gracefully to an empty string when the topic cannot be found in the list', () => {
    expect(deriveDiplomaIdFromTopic('does-not-exist', topics)).toBe('')
  })

  it('fails gracefully when the topics list is empty, missing, or malformed', () => {
    expect(deriveDiplomaIdFromTopic('t1', [])).toBe('')
    expect(deriveDiplomaIdFromTopic('t1', undefined)).toBe('')
    expect(deriveDiplomaIdFromTopic('t1', null)).toBe('')
  })

  it("returns an empty string when the found topic has no diploma_node_id of its own", () => {
    expect(deriveDiplomaIdFromTopic('t3', topics)).toBe('')
  })
})
