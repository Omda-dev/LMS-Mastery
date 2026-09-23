import React, { act } from 'react'
import { createRoot } from 'react-dom/client'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { listStudentResults } from '../api/assessmentCore'
import { addRevisionPlanTopic } from '../api/portal'
import Results from './Results'

globalThis.IS_REACT_ACT_ENVIRONMENT = true

vi.mock('../api/assessmentCore', () => ({
  listStudentResults: vi.fn(),
}))

vi.mock('../api/portal', () => ({
  addRevisionPlanTopic: vi.fn(),
}))

// Minimal DOM shim for React 19 createRoot in Node test environment — established pattern in this repo
const makeNode = (tag = 'div') => {
  const node = {
    nodeType: 1,
    nodeName: tag.toUpperCase(),
    tagName: tag.toUpperCase(),
    childNodes: [],
    style: {},
    className: '',
    setAttribute(k, v) {
      this[k] = v
    },
    getAttribute(k) {
      return this[k] || null
    },
    removeAttribute(k) {
      delete this[k]
    },
    appendChild(child) {
      child.parentNode = this
      this.childNodes.push(child)
      return child
    },
    removeChild(child) {
      const i = this.childNodes.indexOf(child)
      if (i !== -1) {
        this.childNodes.splice(i, 1)
        child.parentNode = null
      }
      return child
    },
    replaceChild(newChild, oldChild) {
      const i = this.childNodes.indexOf(oldChild)
      if (i !== -1) {
        this.childNodes[i] = newChild
        newChild.parentNode = this
        oldChild.parentNode = null
      }
      return oldChild
    },
    insertBefore(newNode, refNode) {
      const i = this.childNodes.indexOf(refNode)
      if (i !== -1) this.childNodes.splice(i, 0, newNode)
      else this.childNodes.push(newNode)
      newNode.parentNode = this
      return newNode
    },
    addEventListener() {},
    removeEventListener() {},
    ownerDocument: null,
  }
  Object.defineProperty(node, 'textContent', {
    get() {
      return this.childNodes.map((c) => c.textContent || '').join('')
    },
    set(v) {
      this.childNodes = [{ nodeType: 3, nodeName: '#text', textContent: String(v) }]
    },
  })
  return node
}

const doc = {
  nodeType: 9,
  nodeName: '#document',
  documentElement: makeNode('html'),
  head: makeNode('head'),
  body: makeNode('body'),
  createElement(tag) {
    const n = makeNode(tag)
    n.ownerDocument = doc
    return n
  },
  createElementNS(ns, tag) {
    return this.createElement(tag)
  },
  createTextNode(text) {
    let content = String(text ?? '')
    const t = {
      nodeType: 3,
      nodeName: '#text',
      ownerDocument: doc,
    }
    Object.defineProperty(t, 'textContent', {
      get() { return content },
      set(v) { content = String(v ?? '') },
    })
    Object.defineProperty(t, 'nodeValue', {
      get() { return content },
      set(v) { content = String(v ?? '') },
    })
    Object.defineProperty(t, 'data', {
      get() { return content },
      set(v) { content = String(v ?? '') },
    })
    return t
  },
  createComment(text) {
    return { nodeType: 8, nodeName: '#comment', textContent: text, ownerDocument: doc }
  },
  createDocumentFragment() {
    return makeNode('fragment')
  },
  addEventListener() {},
  removeEventListener() {},
}
doc.documentElement.ownerDocument = doc
doc.body.ownerDocument = doc
doc.head.ownerDocument = doc

global.window = {
  document: doc,
  addEventListener() {},
  removeEventListener() {},
  HTMLIFrameElement: class {},
}
doc.defaultView = global.window
global.document = doc
global.HTMLIFrameElement = global.window.HTMLIFrameElement

function findButtons(node) {
  const buttons = []
  function walk(current) {
    if (!current) return
    if (current.tagName === 'BUTTON') buttons.push(current)
    if (Array.isArray(current.childNodes)) {
      for (const child of current.childNodes) {
        walk(child)
      }
    }
  }
  walk(node)
  return buttons
}

function clickButton(button) {
  const propKey = Object.keys(button).find((k) => k.startsWith('__reactProps'))
  const props = propKey ? button[propKey] : null
  if (props?.onClick && !props.disabled) {
    return props.onClick({ preventDefault() {}, stopPropagation() {} })
  }
}

describe('Results page component', () => {
  let container
  let root

  const sampleResult = {
    id: 'attempt-101',
    assessment_id: 'assessment-202',
    assessment: {
      id: 'assessment-202',
      title: 'Database Architecture Exam',
      type: 'course_exam',
      total_marks: 50,
      duration_minutes: 60,
    },
    score: 45,
    total_marks: 50,
    percentage: 90,
    state: 'graded',
    source: 'Instructor accepted an AI proposal',
    released_at: '2026-09-20T10:00:00Z',
    feedback: 'Excellent grasp of database indexing principles.',
    mastery_change: '3 topics · 92% mastery',
    evidence_count: 5,
    attempt_number: 2,
    attempt_limit: 3,
    topic_scores: [
      {
        topic_id: 't-sql',
        topic_name: 'SQL Indexing',
        percentage: 95,
        current_mastery: 88,
      },
      {
        topic_id: 't-norm',
        topic_name: 'Database Normalization',
        percentage: 55,
        current_mastery: 60,
      },
    ],
    answers: [
      {
        id: 'q-1',
        answer: ['B-tree maintains sorted order while Hash index is unordered.'],
        marks_awarded: 25,
        feedback: 'Thorough comparison and clear examples.',
      },
      {
        id: 'q-2',
        answer: ['Split into Customers and Orders.'],
        marks_awarded: 20,
        feedback: 'Transitive dependencies not fully eliminated.',
      },
    ],
    questions: [
      {
        id: 'q-1',
        prompt: 'Explain B-tree versus Hash indexes.',
        marks_awarded: 25,
        max_marks: 25,
        feedback: 'Thorough comparison and clear examples.',
        grading_source: 'ai_proposed_human_accepted',
        student_answer: ['B-tree maintains sorted order while Hash index is unordered.'],
      },
      {
        id: 'q-2',
        prompt: 'Normalize this schema to 3NF.',
        marks_awarded: 20,
        max_marks: 25,
        feedback: 'Transitive dependencies not fully eliminated.',
        grading_source: 'human_adjusted',
        student_answer: ['Split into Customers and Orders.'],
      },
    ],
  }

  beforeEach(() => {
    vi.clearAllMocks()
    container = doc.createElement('div')
    root = createRoot(container)
  })

  afterEach(async () => {
    if (root) {
      await act(async () => {
        root.unmount()
      })
    }
  })

  it('1. renders released assessment data correctly on mount', async () => {
    listStudentResults.mockResolvedValueOnce([sampleResult])

    await act(async () => {
      root.render(<Results />)
    })

    const text = container.textContent
    expect(listStudentResults).toHaveBeenCalledTimes(1)
    expect(text).toContain('Database Architecture Exam')
    expect(text).toContain('course exam')
    expect(text).toContain('Instructor accepted an AI proposal')
  })

  it('2. displays score, percentage, and total marks', async () => {
    listStudentResults.mockResolvedValueOnce([sampleResult])

    await act(async () => {
      root.render(<Results />)
    })

    const text = container.textContent
    expect(text).toContain('90%')
    expect(text).toContain('45 / 50 marks')
  })

  it('3. displays attempt information when available (Attempt X of Y)', async () => {
    listStudentResults.mockResolvedValueOnce([sampleResult])

    await act(async () => {
      root.render(<Results />)
    })

    const text = container.textContent
    expect(text).toContain('Attempt 2 of 3')
  })

  it('4. renders topic performance with topic scores and proficiency indicators', async () => {
    listStudentResults.mockResolvedValueOnce([sampleResult])

    await act(async () => {
      root.render(<Results />)
    })

    const text = container.textContent
    expect(text).toContain('SQL Indexing')
    expect(text).toContain('95%')
    expect(text).toContain('Proficient')

    expect(text).toContain('Database Normalization')
    expect(text).toContain('55%')
    expect(text).toContain('Needs Practice')
    expect(text).toContain('Current overall mastery: 88%')
  })

  it('5. renders instructor feedback correctly', async () => {
    listStudentResults.mockResolvedValueOnce([sampleResult])

    await act(async () => {
      root.render(<Results />)
    })

    const text = container.textContent
    expect(text).toContain('Excellent grasp of database indexing principles.')
  })

  it('6. renders question breakdown correctly with prompt, marks, and feedback', async () => {
    listStudentResults.mockResolvedValueOnce([sampleResult])

    await act(async () => {
      root.render(<Results />)
    })

    const text = container.textContent
    expect(text).toContain('Explain B-tree versus Hash indexes.')
    expect(text).toContain('25 / 25')
    expect(text).toContain('Thorough comparison and clear examples.')

    expect(text).toContain('Normalize this schema to 3NF.')
    expect(text).toContain('20 / 25')
    expect(text).toContain('Transitive dependencies not fully eliminated.')
  })

  it('7. weak-topic action calls addRevisionPlanTopic for weak topics', async () => {
    listStudentResults.mockResolvedValueOnce([sampleResult])
    addRevisionPlanTopic.mockResolvedValueOnce({ success: true })

    await act(async () => {
      root.render(<Results />)
    })

    const buttons = findButtons(container)
    const addWeakBtn = buttons.find((b) => b.textContent?.includes('Add weak topic'))
    expect(addWeakBtn).toBeDefined()

    await act(async () => {
      await clickButton(addWeakBtn)
    })

    expect(addRevisionPlanTopic).toHaveBeenCalledWith('t-norm')
    expect(container.textContent).toContain('Added to today’s plan.')
  })

  it('8. navigates to mastery map when all topics meet proficiency threshold', async () => {
    const onNavigate = vi.fn()
    const allProficientResult = {
      ...sampleResult,
      topic_scores: [
        { topic_id: 't-sql', topic_name: 'SQL Indexing', percentage: 90 },
      ],
    }
    listStudentResults.mockResolvedValueOnce([allProficientResult])

    await act(async () => {
      root.render(<Results onNavigate={onNavigate} />)
    })

    const buttons = findButtons(container)
    const masteryBtn = buttons.find((b) => b.textContent?.includes('Open mastery map'))
    expect(masteryBtn).toBeDefined()

    await act(async () => {
      clickButton(masteryBtn)
    })

    expect(onNavigate).toHaveBeenCalledWith('mastery')
  })

  it('9. renders empty state correctly without mentioning assignments', async () => {
    listStudentResults.mockResolvedValueOnce([])

    await act(async () => {
      root.render(<Results />)
    })

    const text = container.textContent
    expect(text).toContain('No released results yet')
    expect(text.toLowerCase()).not.toContain('assignment')
  })

  it('10. renders error state and triggers reload on retry', async () => {
    listStudentResults.mockRejectedValueOnce(new Error('Network connectivity issue'))
    listStudentResults.mockResolvedValueOnce([sampleResult])

    await act(async () => {
      root.render(<Results />)
    })

    expect(container.textContent).toContain('Network connectivity issue')

    const buttons = findButtons(container)
    const retryBtn = buttons.find((b) => b.textContent?.toLowerCase().includes('retry'))
    expect(retryBtn).toBeDefined()

    await act(async () => {
      clickButton(retryBtn)
    })

    expect(listStudentResults).toHaveBeenCalledTimes(2)
  })

  it('11. does not render assignment results or call assignment endpoints', async () => {
    listStudentResults.mockResolvedValueOnce([sampleResult])

    await act(async () => {
      root.render(<Results />)
    })

    const text = container.textContent.toLowerCase()
    expect(text).not.toContain('deliverables')
    expect(text).not.toContain('sql_content')
    expect(text).not.toContain('submission')
  })

  it('12. renders student submitted answer, score, and grading feedback in expanded question', async () => {
    listStudentResults.mockResolvedValueOnce([sampleResult])

    await act(async () => {
      root.render(<Results />)
    })

    const text = container.textContent
    expect(text).toContain('Your Answer')
    expect(text).toContain('B-tree maintains sorted order while Hash index is unordered.')
    expect(text).toContain('Score:')
    expect(text).toContain('25 / 25')
    expect(text).toContain('Grading Source:')
    expect(text).toContain('ai_proposed_human_accepted')
    expect(text).toContain('Grading Feedback')
    expect(text).toContain('Thorough comparison and clear examples.')
  })

  it('13. toggles question collapse and expand', async () => {
    listStudentResults.mockResolvedValueOnce([sampleResult])

    await act(async () => {
      root.render(<Results />)
    })

    expect(container.textContent).toContain('B-tree maintains sorted order while Hash index is unordered.')

    const buttons = findButtons(container)
    const collapseBtn = buttons.find((b) => b['aria-label'] === 'Collapse question' || b.getAttribute?.('aria-label') === 'Collapse question')
    expect(collapseBtn).toBeDefined()

    await act(async () => {
      clickButton(collapseBtn)
    })

    expect(container.textContent).not.toContain('B-tree maintains sorted order while Hash index is unordered.')

    const buttonsAfter = findButtons(container)
    const expandBtn = buttonsAfter.find((b) => b['aria-label'] === 'Expand question' || b.getAttribute?.('aria-label') === 'Expand question')
    expect(expandBtn).toBeDefined()

    await act(async () => {
      clickButton(expandBtn)
    })

    expect(container.textContent).toContain('B-tree maintains sorted order while Hash index is unordered.')
  })

  it('14. handles empty or null student answers gracefully with fallback message', async () => {
    const emptyAnswerResult = {
      ...sampleResult,
      questions: [
        {
          id: 'q-empty',
          prompt: 'Unanswered prompt question.',
          marks_awarded: 0,
          max_marks: 10,
          feedback: 'No work shown.',
          grading_source: 'automatic',
          student_answer: null,
        },
      ],
    }
    listStudentResults.mockResolvedValueOnce([emptyAnswerResult])

    await act(async () => {
      root.render(<Results />)
    })

    const text = container.textContent
    expect(text).toContain('Unanswered prompt question.')
    expect(text).toContain('Your Answer')
    expect(text).toContain('No answer submitted')
  })

  it('15. handles missing question feedback with neutral fallback message', async () => {
    const noFeedbackResult = {
      ...sampleResult,
      questions: [
        {
          id: 'q-no-fb',
          prompt: 'Question without explicit remarks.',
          marks_awarded: 10,
          max_marks: 10,
          feedback: null,
          grading_source: 'automatic',
          student_answer: ['Correct choice'],
        },
      ],
    }
    listStudentResults.mockResolvedValueOnce([noFeedbackResult])

    await act(async () => {
      root.render(<Results />)
    })

    const text = container.textContent
    expect(text).toContain('Grading Feedback')
    expect(text).toContain('No specific written remarks recorded for this question.')
  })

  it('16. falls back to correlating attempt.answers when student_answer is omitted from questions', async () => {
    const decoupledResult = {
      ...sampleResult,
      answers: [
        {
          id: 'q-decoupled-1',
          answer: ['Recovered from answers payload array.'],
        },
      ],
      questions: [
        {
          id: 'q-decoupled-1',
          prompt: 'Fallback correlation test question.',
          marks_awarded: 15,
          max_marks: 20,
          feedback: 'Well articulated.',
          grading_source: 'manual',
          // student_answer is intentionally omitted
        },
      ],
    }
    listStudentResults.mockResolvedValueOnce([decoupledResult])

    await act(async () => {
      root.render(<Results />)
    })

    const text = container.textContent
    expect(text).toContain('Fallback correlation test question.')
    expect(text).toContain('Recovered from answers payload array.')
  })

  it('17. does not expose answer keys, model answers, or internal AI proposals', async () => {
    listStudentResults.mockResolvedValueOnce([sampleResult])

    await act(async () => {
      root.render(<Results />)
    })

    const text = container.textContent.toLowerCase()
    expect(text).not.toContain('answer_key')
    expect(text).not.toContain('model_answer')
    expect(text).not.toContain('correct_answer')
    expect(text).not.toContain('pending_proposal')
    expect(text).not.toContain('confidence')
  })
})
