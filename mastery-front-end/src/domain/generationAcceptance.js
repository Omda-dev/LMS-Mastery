// Pure logic for GenerateWithAiModal's per-item "generation acceptance"
// state (product intent: this is DRAFT -> IN_REVIEW acceptance of a
// generated question by the user who generated it — never governance
// approval, which is a completely separate, unchanged workflow). Kept
// separate from the component so the batch/per-item state logic is testable
// without React or a DOM, matching this project's existing pure-domain-module
// convention (domain/assessment.js, domain/examPlayer.js).

/**
 * The server is always the source of truth for "has this been accepted":
 * once QuestionController::acceptGenerated() succeeds, the canonical
 * question's own status becomes `in_review` — never a client-side guess.
 */
export function isGenerationAccepted(question) {
  return question?.status === 'in_review'
}

/**
 * Derives one ResultCard's display state from the canonical question plus
 * this component's own local per-item request state (`{status, error}`,
 * status one of 'idle' | 'accepting' | 'error'). Local state only ever
 * matters before the server confirms acceptance; once the question's own
 * status says accepted, that always wins.
 *
 * @param {object} question a generated-question record (normalizeGeneratedQuestion() shape)
 * @param {{status?: string, error?: string}} [local]
 * @returns {{accepted: boolean, busy: boolean, error: string|null, label: string}}
 */
export function resolveAcceptanceState(question, local = {}) {
  if (isGenerationAccepted(question)) {
    return { accepted: true, busy: false, error: null, label: 'Accepted — In review' }
  }
  if (local.status === 'accepting') {
    return { accepted: false, busy: true, error: null, label: 'Approving…' }
  }
  return { accepted: false, busy: false, error: local.error || null, label: 'Approve' }
}

/**
 * Applies an edited/accepted question's fresh server data back into the
 * generated batch, by id, WITHOUT losing every other card's state — the
 * exact "user edits Q2, the other nine are untouched" requirement.
 * `ai_question_id` is preserved from the original entry: QuestionResource
 * (what an edit/accept response carries) never includes it — only
 * AiGeneratedQuestionResource (the initial generation response) does.
 *
 * @param {object[]} questions the current generated batch
 * @param {object} updated the fresh record returned by updateQuestion()/acceptGeneratedQuestion()
 * @returns {object[]} a new array; unrelated entries are the same references (no unnecessary re-renders)
 */
export function mergeUpdatedQuestion(questions, updated) {
  if (!updated?.id) return questions
  return questions.map((question) => (
    question.id === updated.id
      ? { ...question, ...updated, ai_question_id: question.ai_question_id ?? updated.ai_question_id ?? null }
      : question
  ))
}
