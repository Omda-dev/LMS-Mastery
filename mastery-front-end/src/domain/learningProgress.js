const STORAGE_PREFIX = 'mastery.learning.progress'

const storageKey = (userKey) => `${STORAGE_PREFIX}.${String(userKey || 'student').toLowerCase()}`

const emptyProgress = () => ({ plan: {}, practice: { answers: {}, revealed: {}, correctAnswers: {}, explanations: {}, current: 0, startedAt: null } })

export function readLearningProgress(userKey) {
  try {
    const parsed = JSON.parse(localStorage.getItem(storageKey(userKey)) || 'null')
    return {
      plan: parsed?.plan && typeof parsed.plan === 'object' ? parsed.plan : {},
      practice: {
        answers: parsed?.practice?.answers && typeof parsed.practice.answers === 'object' ? parsed.practice.answers : {},
        revealed: parsed?.practice?.revealed && typeof parsed.practice.revealed === 'object' ? parsed.practice.revealed : {},
        // Integration-audit Step 5: the correct index for a revealed question,
        // fetched from the server (PracticeQuestionController::reveal()) —
        // never derived from a client-side literal any more.
        correctAnswers: parsed?.practice?.correctAnswers && typeof parsed.practice.correctAnswers === 'object' ? parsed.practice.correctAnswers : {},
        explanations: parsed?.practice?.explanations && typeof parsed.practice.explanations === 'object' ? parsed.practice.explanations : {},
        current: Number.isInteger(parsed?.practice?.current) ? parsed.practice.current : 0,
        startedAt: typeof parsed?.practice?.startedAt === 'string' ? parsed.practice.startedAt : null,
      },
    }
  } catch {
    return emptyProgress()
  }
}

function writeLearningProgress(userKey, progress) {
  try {
    localStorage.setItem(storageKey(userKey), JSON.stringify(progress))
  } catch {
    // Learning pages remain usable in memory when browser storage is unavailable.
  }
}

export function savePlanItemProgress(userKey, itemId, done) {
  const progress = readLearningProgress(userKey)
  progress.plan[String(itemId)] = Boolean(done)
  writeLearningProgress(userKey, progress)
}

export function savePracticeProgress(userKey, practice) {
  const progress = readLearningProgress(userKey)
  progress.practice = {
    answers: practice.answers || {},
    revealed: practice.revealed || {},
    correctAnswers: practice.correctAnswers || {},
    explanations: practice.explanations || {},
    current: Number.isInteger(practice.current) ? practice.current : 0,
    startedAt: typeof practice.startedAt === 'string' ? practice.startedAt : null,
  }
  writeLearningProgress(userKey, progress)
}

export function applyPlanProgress(items, savedPlan) {
  return items.map((item) => {
    const key = String(item.id)
    return Object.prototype.hasOwnProperty.call(savedPlan, key)
      ? { ...item, done: Boolean(savedPlan[key]) }
      : item
  })
}
