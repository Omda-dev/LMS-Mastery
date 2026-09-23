import React, { act } from 'react'
import { createRoot } from 'react-dom/client'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  getGroupStudents,
  getInstructorGroups,
  getStudentAttempts,
  releaseAssessmentResults,
} from '../api/instructor'
import Grading from './Grading'

globalThis.IS_REACT_ACT_ENVIRONMENT = true

// Focused coverage for the "Release Results" addition only — existing
// grading behavior (accept/adjust/reject proposal, manual grade, AI
// proposal request) is unchanged and untested here; test G verifies the
// existing attempt-selection navigation this feature sits beside still
// works.
vi.mock('../api/instructor', () => ({
  acceptGradeProposal: vi.fn(),
  adjustGradeProposal: vi.fn(),
  getGroupStudents: vi.fn(),
  getInstructorGroups: vi.fn(),
  getStudentAttempts: vi.fn(),
  gradeAttempt: vi.fn(),
  rejectGradeProposal: vi.fn(),
  releaseAssessmentResults: vi.fn(),
  requestAiGradeProposal: vi.fn(),
}))

vi.mock('../context/UserContext', () => ({
  useUser: () => ({ can: () => true }),
}))

vi.mock('../components/ui', () => ({
  EmptyState: ({ title }) => <div>{title}</div>,
  ListSkeleton: () => <div>Loading…</div>,
  Modal: ({ title, children }) => <div data-testid="mock-modal" data-title={title}>{children}</div>,
  PageIntro: ({ title }) => <div>{title}</div>,
  Panel: ({ children, className }) => <div className={className}>{children}</div>,
  Pill: ({ children }) => <span>{children}</span>,
}))

// Minimal DOM shim for React 19 createRoot in a Node test environment — same
// approach already established in AssessmentGenerateModal.test.jsx /
// AssessmentBuilder.test.jsx (this project has no jsdom/testing-library
// dependency; duplicated here rather than extracting a shared harness, to
// keep this an additive-only change).
const makeNode = (tag = 'div') => {
  const node = {
    nodeType: 1,
    nodeName: tag.toUpperCase(),
    tagName: tag.toUpperCase(),
    childNodes: [],
    style: {},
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
  if (tag.toLowerCase() === 'select') {
    Object.defineProperty(node, 'options', {
      get() {
        return this.childNodes.filter((c) => c.tagName === 'OPTION')
      },
    })
  }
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
    return { nodeType: 3, nodeName: '#text', textContent: text, ownerDocument: doc }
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
      for (const child of current.childNodes) walk(child)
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

// The student card (View 1) and exam card (View 2) are plain <div onClick>
// elements, not <button> — this locates the deepest element carrying both
// the target text and its own onClick handler, matching those cards.
function findClickableByText(node, text) {
  if (!node) return null
  if (Array.isArray(node.childNodes)) {
    for (const child of node.childNodes) {
      const found = findClickableByText(child, text)
      if (found) return found
    }
  }
  if (node.tagName && typeof node.textContent === 'string' && node.textContent.includes(text)) {
    const propKey = Object.keys(node).find((k) => k.startsWith('__reactProps'))
    const props = propKey ? node[propKey] : null
    if (props?.onClick) return node
  }
  return null
}

describe('Grading — Release Results', () => {
  let container
  let root

  const group = { id: 'g1', name: 'Cohort A' }
  const student = { id: 's1', name: 'Student One', email: 's1@example.com' }

  const gradedAttempt = {
    id: 'a1',
    assessment_id: 'assess-1',
    assessment: { id: 'assess-1', title: 'Midterm Exam', type: 'course_exam' },
    state: 'graded',
    status: 'graded',
    score: 90,
    total_marks: 100,
    percentage: 90,
    submitted_at: '2026-01-01T00:00:00Z',
    graded_at: '2026-01-02T00:00:00Z',
    released_at: null,
    answers: [],
  }

  const ungradedAttempt = {
    ...gradedAttempt,
    id: 'a2',
    assessment_id: 'assess-2',
    assessment: { id: 'assess-2', title: 'Ungraded Quiz', type: 'practice_quiz' },
    graded_at: null,
  }

  beforeEach(() => {
    vi.clearAllMocks()
    container = doc.createElement('div')
    root = createRoot(container)
    getInstructorGroups.mockResolvedValue([group])
    getGroupStudents.mockResolvedValue({ items: [student] })
  })

  afterEach(async () => {
    if (root) {
      await act(async () => {
        root.unmount()
      })
    }
  })

  async function renderAndOpenStudent() {
    await act(async () => {
      root.render(<Grading />)
    })
    const card = findClickableByText(container, student.name)
    expect(card).toBeDefined()
    await act(async () => {
      const propKey = Object.keys(card).find((k) => k.startsWith('__reactProps'))
      card[propKey].onClick({ preventDefault() {}, stopPropagation() {} })
    })
  }

  it('A. Release Results appears for an assessment with a graded attempt', async () => {
    getStudentAttempts.mockResolvedValue([gradedAttempt])
    await renderAndOpenStudent()

    expect(container.textContent).toContain('Midterm Exam')
    expect(container.textContent).toContain('Release Results')
  })

  it('B. Button is disabled while grading is incomplete', async () => {
    getStudentAttempts.mockResolvedValue([ungradedAttempt])
    await renderAndOpenStudent()

    expect(container.textContent).toContain('Complete grading all attempts before releasing results.')
    const releaseButton = findButtons(container).find((b) => b.textContent.includes('Release Results'))
    expect(releaseButton).toBeDefined()

    await act(async () => {
      clickButton(releaseButton)
    })
    expect(releaseAssessmentResults).not.toHaveBeenCalled()
  })

  it('C. Clicking the button calls releaseAssessmentResults with the correct assessment id', async () => {
    getStudentAttempts.mockResolvedValue([gradedAttempt])
    releaseAssessmentResults.mockResolvedValue({})
    await renderAndOpenStudent()

    const releaseButton = findButtons(container).find((b) => b.textContent.includes('Release Results'))
    await act(async () => {
      clickButton(releaseButton)
    })

    expect(releaseAssessmentResults).toHaveBeenCalledTimes(1)
    expect(releaseAssessmentResults).toHaveBeenCalledWith('assess-1')
  })

  it('D. Loading state prevents duplicate clicks while the request is in flight', async () => {
    getStudentAttempts.mockResolvedValue([gradedAttempt])
    let resolveRelease
    releaseAssessmentResults.mockReturnValue(new Promise((resolve) => { resolveRelease = resolve }))
    await renderAndOpenStudent()

    const releaseButton = findButtons(container).find((b) => b.textContent.includes('Release Results'))
    await act(async () => {
      clickButton(releaseButton) // first click starts the request, not yet resolved
    })
    expect(container.textContent).toContain('Releasing...')

    const stillReleasing = findButtons(container).find((b) => b.textContent.includes('Releasing...'))
    await act(async () => {
      clickButton(stillReleasing) // second click while in flight
    })
    expect(releaseAssessmentResults).toHaveBeenCalledTimes(1)

    await act(async () => {
      resolveRelease({})
    })
  })

  it('E. Successful release updates the UI to Released without a full reload', async () => {
    getStudentAttempts.mockResolvedValue([gradedAttempt])
    releaseAssessmentResults.mockResolvedValue({})
    await renderAndOpenStudent()

    const releaseButton = findButtons(container).find((b) => b.textContent.includes('Release Results'))
    await act(async () => {
      clickButton(releaseButton)
    })

    // Only the one initial fetch — no reload was triggered for the success path.
    expect(getStudentAttempts).toHaveBeenCalledTimes(1)
    expect(container.textContent).toContain('Released')
    expect(container.textContent).not.toContain('Release Results')
  })

  it('F. A 403 response shows an authorization message via the existing error banner', async () => {
    getStudentAttempts.mockResolvedValue([gradedAttempt])
    const forbidden = Object.assign(new Error('Forbidden'), { status: 403 })
    releaseAssessmentResults.mockRejectedValue(forbidden)
    await renderAndOpenStudent()

    const releaseButton = findButtons(container).find((b) => b.textContent.includes('Release Results'))
    await act(async () => {
      clickButton(releaseButton)
    })

    expect(container.textContent).toContain('You are not authorized to release results for this assessment.')
  })

  it('G. Existing attempt-selection navigation still works alongside the new release section', async () => {
    getStudentAttempts.mockResolvedValue([gradedAttempt])
    await renderAndOpenStudent()

    // The exam card itself carries the onClick that selects the attempt
    // (the "Open Exam" button is decorative, relying on the card's own
    // click handler) — same technique used to open the student card above.
    const examCard = findClickableByText(container, 'Midterm Exam')
    expect(examCard).toBeDefined()
    await act(async () => {
      const propKey = Object.keys(examCard).find((k) => k.startsWith('__reactProps'))
      examCard[propKey].onClick({ preventDefault() {}, stopPropagation() {} })
    })

    // View 3 (exam detail) renders — proves selecting an attempt is unaffected.
    expect(container.textContent).toContain('Back to Exams')
    expect(container.textContent).toContain('Midterm Exam')
  })
})
