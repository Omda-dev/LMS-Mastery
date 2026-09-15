// Tiny shared state machine for the Diploma → Topic cascading selector used
// by both GenerateWithAiModal.jsx (Diploma → AI-ready modules) and
// QuestionEditor.jsx (Diploma → topics). Each caller keeps its own exact
// placeholder/empty-state copy — this only decides WHICH of the four states
// applies, so the two modals can't silently drift out of sync on the
// underlying disabled/loading/empty logic itself.
export const TOPIC_SELECT_STATE = Object.freeze({
  NO_DIPLOMA: 'no-diploma',
  LOADING: 'loading',
  EMPTY: 'empty',
  READY: 'ready',
})

export function topicSelectionState({ diplomaId, loading, optionCount }) {
  if (!diplomaId) return TOPIC_SELECT_STATE.NO_DIPLOMA
  if (loading) return TOPIC_SELECT_STATE.LOADING
  if (!optionCount) return TOPIC_SELECT_STATE.EMPTY
  return TOPIC_SELECT_STATE.READY
}

export const isTopicSelectDisabled = (state) => state !== TOPIC_SELECT_STATE.READY
