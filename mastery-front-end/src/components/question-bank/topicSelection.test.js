import { describe, expect, it } from 'vitest'
import { TOPIC_SELECT_STATE, isTopicSelectDisabled, topicSelectionState } from './topicSelection'

describe('topicSelectionState', () => {
  it('is no-diploma when nothing is selected yet, regardless of other flags', () => {
    expect(topicSelectionState({ diplomaId: '', loading: false, optionCount: 5 })).toBe(TOPIC_SELECT_STATE.NO_DIPLOMA)
    expect(topicSelectionState({ diplomaId: '', loading: true, optionCount: 0 })).toBe(TOPIC_SELECT_STATE.NO_DIPLOMA)
  })

  it('is loading once a diploma is picked but the fetch has not resolved', () => {
    expect(topicSelectionState({ diplomaId: 'd1', loading: true, optionCount: 0 })).toBe(TOPIC_SELECT_STATE.LOADING)
  })

  it('is empty once loaded with zero options', () => {
    expect(topicSelectionState({ diplomaId: 'd1', loading: false, optionCount: 0 })).toBe(TOPIC_SELECT_STATE.EMPTY)
  })

  it('is ready once loaded with at least one option', () => {
    expect(topicSelectionState({ diplomaId: 'd1', loading: false, optionCount: 3 })).toBe(TOPIC_SELECT_STATE.READY)
  })
})

describe('isTopicSelectDisabled', () => {
  it('is disabled for every state except ready', () => {
    expect(isTopicSelectDisabled(TOPIC_SELECT_STATE.NO_DIPLOMA)).toBe(true)
    expect(isTopicSelectDisabled(TOPIC_SELECT_STATE.LOADING)).toBe(true)
    expect(isTopicSelectDisabled(TOPIC_SELECT_STATE.EMPTY)).toBe(true)
    expect(isTopicSelectDisabled(TOPIC_SELECT_STATE.READY)).toBe(false)
  })
})
