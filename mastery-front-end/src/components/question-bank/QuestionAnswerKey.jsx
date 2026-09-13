import { CheckCircle2, Circle } from 'lucide-react'

/**
 * Presentational-only renderer for a canonical question's answer configuration.
 * No API calls, no state, no editing — it just turns the `answer` object stored
 * on `questions.correct_answer` (+ `options`) into something a reviewer can read.
 *
 * Shared by Question Review (before approval) and the Question Bank View modal so
 * the answer-rendering logic lives in exactly one place.
 *
 * Props:
 *   type         canonical question type ('true_false' | 'single_choice' | …)
 *   answer       QuestionResource `answer` = correct_answer merged with { options }
 *   explanation  optional plain-text rationale (questions.explanation)
 */

const TRUE_TOKENS = new Set(['true', 't', '1', 'yes', 'y', 'correct'])

const asBoolean = (value) => (typeof value === 'boolean'
  ? value
  : TRUE_TOKENS.has(String(value ?? '').trim().toLowerCase()))

const asList = (value) => {
  if (Array.isArray(value)) return value
  if (value === undefined || value === null || value === '') return []
  return [value]
}

const isBlank = (value) => value === undefined || value === null || String(value).trim() === ''

function Section({ label, children }) {
  return (
    <div className="space-y-1.5">
      <p className="text-[10px] font-bold uppercase tracking-wider text-slate-400">{label}</p>
      {children}
    </div>
  )
}

function OptionRow({ text, correct }) {
  const Icon = correct ? CheckCircle2 : Circle
  return (
    <li className={`flex items-start gap-2 rounded-lg border px-3 py-2 text-sm ${correct
      ? 'border-emerald-200 bg-emerald-50 text-emerald-900'
      : 'border-slate-200 bg-white text-slate-600'}`}
    >
      <Icon size={15} className={`mt-0.5 shrink-0 ${correct ? 'text-emerald-600' : 'text-slate-300'}`} />
      <span className="flex-1 leading-5">{text}</span>
      {correct && (
        <span className="shrink-0 rounded-md bg-emerald-100 px-1.5 py-0.5 text-[10px] font-bold uppercase tracking-wide text-emerald-700">
          Correct
        </span>
      )}
    </li>
  )
}

function ChoiceAnswer({ box, multiple }) {
  const options = asList(box.options).map((option) => String(option))
  const correctValues = asList(box.correct).map((value) => String(value))
  const correctSet = new Set(correctValues)
  // Correct answers the stored option list does not contain (data-quality guard).
  const unmatched = correctValues.filter((value) => !options.includes(value))

  if (!options.length && !correctValues.length) return null

  return (
    <Section label={multiple ? 'Correct options' : 'Correct answer'}>
      {options.length > 0 && (
        <ul className="space-y-1.5">
          {options.map((option, index) => (
            <OptionRow key={`${option}-${index}`} text={option} correct={correctSet.has(option)} />
          ))}
        </ul>
      )}
      {unmatched.length > 0 && (
        <p className="text-xs font-semibold text-slate-500">
          Answer key: {unmatched.join(', ')}
        </p>
      )}
    </Section>
  )
}

function Rubric({ rubric }) {
  if (typeof rubric === 'string') {
    return <p className="whitespace-pre-wrap text-sm leading-6 text-ink-950">{rubric}</p>
  }
  if (rubric && typeof rubric === 'object') {
    const criteria = asList(rubric.criteria).map((item) => String(item))
    if (criteria.length) {
      return (
        <ul className="list-disc space-y-1 pl-5 text-sm text-ink-950">
          {criteria.map((item, index) => <li key={index}>{item}</li>)}
        </ul>
      )
    }
  }
  return null
}

// Code V2. `coding_config` is only ever present for AI-generated questions
// (see QuestionBankQuestionMapper::mapCode()) or a question edited through
// the Code V2 test-case editor — every question authored before this phase
// simply has none of these keys, so every block below stays hidden for it,
// unchanged from before.
function CodeTestList({ tests, hidden }) {
  if (!Array.isArray(tests) || tests.length === 0) return null
  return (
    <Section label={hidden ? `Hidden tests (${tests.length}) — grading only, never shown to students` : `Visible tests (${tests.length})`}>
      <ul className="space-y-1.5">
        {tests.map((test, index) => (
          <li key={index} className={`rounded-lg border px-3 py-2 text-xs ${hidden ? 'border-amber-200 bg-amber-50' : 'border-slate-200 bg-white'}`}>
            <p><span className="font-bold">Input:</span> <code>{isBlank(test?.input) ? '(none)' : String(test.input)}</code></p>
            <p><span className="font-bold">Expected output:</span> <code>{String(test?.expected_output ?? '')}</code></p>
          </li>
        ))}
      </ul>
    </Section>
  )
}

function CodeAnswer({ box }) {
  const reference = box.model_answer ?? box.answer ?? box.reference_solution ?? box.correct
  const codingConfig = box.coding_config && typeof box.coding_config === 'object' ? box.coding_config : {}
  const parts = []

  if (!isBlank(codingConfig.language)) {
    parts.push(
      <Section key="language" label="Execution language">
        <p className="text-sm font-bold text-ink-950">{String(codingConfig.language)}</p>
      </Section>,
    )
  }
  if (!isBlank(box.starter_code)) {
    parts.push(
      <Section key="starter" label="Starter code">
        <pre className="max-h-52 overflow-auto rounded-xl bg-slate-950 p-3 text-xs text-slate-100">{String(box.starter_code)}</pre>
      </Section>,
    )
  }
  if (!isBlank(reference)) {
    parts.push(
      <Section key="reference" label="Reference solution">
        <pre className="max-h-52 overflow-auto rounded-xl bg-slate-950 p-3 text-xs text-slate-100">{String(reference)}</pre>
      </Section>,
    )
  }
  if (box.rubric !== undefined && box.rubric !== null && box.rubric !== '') {
    parts.push(
      <Section key="rubric" label="Grading rubric">
        <Rubric rubric={box.rubric} />
      </Section>,
    )
  }
  if (Array.isArray(codingConfig.visible_tests) && codingConfig.visible_tests.length > 0) {
    parts.push(<CodeTestList key="visible-tests" tests={codingConfig.visible_tests} hidden={false} />)
  }
  if (Array.isArray(codingConfig.hidden_tests) && codingConfig.hidden_tests.length > 0) {
    parts.push(<CodeTestList key="hidden-tests" tests={codingConfig.hidden_tests} hidden />)
  }
  if (Array.isArray(codingConfig.test_cases) && codingConfig.test_cases.length > 0) {
    parts.push(
      <Section key="ai-tests" label={`AI-generated tests (${codingConfig.test_cases.length}) — hidden from students unless promoted to "Visible tests" above`}>
        <ul className="space-y-1.5">
          {codingConfig.test_cases.map((test, index) => (
            <li key={index} className="rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs">
              <p><span className="font-bold">Input:</span> <code>{isBlank(test?.input) ? '(none)' : String(test.input)}</code></p>
              <p><span className="font-bold">Expected output:</span> <code>{String(test?.expected_output ?? '')}</code></p>
            </li>
          ))}
        </ul>
      </Section>,
    )
  }

  return parts.length ? <div className="space-y-3">{parts}</div> : null
}

function renderBody(normalizedType, box, answer) {
  switch (normalizedType) {
    case 'true_false': {
      if (isBlank(box.correct)) return null
      return (
        <Section label="Correct answer">
          <p className="text-sm font-bold text-ink-950">{asBoolean(box.correct) ? 'True' : 'False'}</p>
        </Section>
      )
    }

    case 'single_choice':
      return <ChoiceAnswer box={box} multiple={false} />

    case 'multiple_response':
      return <ChoiceAnswer box={box} multiple />

    case 'open_response':
    case 'short_answer': {
      const modelAnswer = box.model_answer ?? box.correct ?? (typeof answer === 'string' ? answer : '')
      if (isBlank(modelAnswer)) return null
      return (
        <Section label="Model answer">
          <p className="whitespace-pre-wrap text-sm leading-6 text-ink-950">{String(modelAnswer)}</p>
        </Section>
      )
    }

    case 'numeric': {
      const value = box.correct ?? box.model_answer
      if (isBlank(value)) return null
      // Integration-audit Step 11: tolerance/unit are optional and reviewer-
      // facing only here — never sent to students, never used to reshape
      // grading beyond GradingService's own numeric comparison.
      const hasTolerance = !isBlank(box.tolerance)
      const hasUnit = !isBlank(box.unit)
      return (
        <Section label="Correct answer">
          <p className="text-sm font-bold text-ink-950">
            {String(value)}{hasUnit ? ` ${box.unit}` : ''}
          </p>
          {hasTolerance && (
            <p className="mt-1 text-xs font-semibold text-slate-500">Tolerance: ± {String(box.tolerance)}{hasUnit ? ` ${box.unit}` : ''}</p>
          )}
        </Section>
      )
    }

    case 'code':
      return <CodeAnswer box={box} />

    default:
      return null
  }
}

export function QuestionAnswerKey({ type, answer, explanation }) {
  const box = answer && typeof answer === 'object' && !Array.isArray(answer) ? answer : {}
  const normalizedType = String(type || '').toLowerCase()

  let body = renderBody(normalizedType, box, answer)

  if (!body) {
    const empty = !answer
      || (typeof answer === 'object' && !Array.isArray(answer) && Object.keys(answer).length === 0)
    body = empty
      ? <p className="text-sm text-slate-400">No answer configuration recorded.</p>
      : (
        <Section label="Answer configuration">
          <pre className="max-h-52 overflow-auto rounded-xl bg-slate-950 p-3 text-xs text-slate-100">{JSON.stringify(answer, null, 2)}</pre>
        </Section>
      )
  }

  const explanationText = typeof explanation === 'string' ? explanation.trim() : ''

  return (
    <div className="space-y-4">
      {body}
      {explanationText && (
        <Section label="Explanation">
          <p className="whitespace-pre-wrap rounded-xl bg-slate-50 p-3 text-xs leading-5 text-slate-700">{explanationText}</p>
        </Section>
      )}
    </div>
  )
}
