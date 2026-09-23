import React, { act } from 'react'
import { createRoot } from 'react-dom/client'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  getBankReadiness,
  getBlueprint,
  listManagedAssessments,
  listTopics,
  listAcademicModules,
  fetchAssessmentAiGeneration,
} from '../api/assessmentCore'
import AssessmentBuilder from './AssessmentBuilder'

globalThis.IS_REACT_ACT_ENVIRONMENT = true

// Regression coverage for the "Approved pool coverage" staleness bug (see
// the completed audit): AssessmentBuilder.jsx's own coverage panel is
// computed client-side from `readiness` (GET /api/bank/readiness), a
// completely separate fetch from AssessmentGenerateModal's own
// backend-authoritative coverage. Closing the generation modal must force a
// fresh readiness fetch so this panel never keeps showing pre-generation
// numbers. This is deliberately NOT a full click-through-the-real-modal
// test (that modal's own refresh behavior already has thorough coverage in
// AssessmentGenerateModal.test.jsx) — it stubs the modal down to the one
// prop that matters here (onClose) and drives the real AssessmentBuilder
// page around it.
vi.mock('../api/assessmentCore', () => ({
  listManagedAssessments: vi.fn(),
  listTopics: vi.fn(),
  listAcademicModules: vi.fn(),
  getBankReadiness: vi.fn(),
  getBlueprint: vi.fn(),
  saveBlueprint: vi.fn(),
  allocateMarks: vi.fn(),
  attachWorkItem: vi.fn(),
  cancelAssessmentAiGeneration: vi.fn(),
  fetchAssessmentAiGeneration: vi.fn(),
  createManagedAssessment: vi.fn(),
  publishManagedAssessment: vi.fn(),
  updateManagedAssessment: vi.fn(),
  submitAssessmentForReview: vi.fn(),
  decideAssessmentReview: vi.fn(),
}))

vi.mock('../api/instructor', () => ({
  releaseAssessmentResults: vi.fn(),
}))

vi.mock('../api/portal', () => ({
  fetchCollection: vi.fn(() => Promise.resolve([])),
  portalPaths: { academicStructure: '/api/academic/structure' },
}))

vi.mock('../context/UserContext', () => ({
  useUser: () => ({
    user: { id: 1, name: 'Test Instructor' },
    activeRole: 'instructor',
    can: () => true,
  }),
}))

// The modal's own post-generation coverage refresh is already covered by
// AssessmentGenerateModal.test.jsx (tests J/K/L/M) — stubbed here to just
// the onClose contract this test actually exercises.
vi.mock('../components/assessment/AssessmentGenerateModal', () => ({
  AssessmentGenerateModal: ({ onClose }) => (
    <div data-testid="mock-generate-modal">
      <button type="button" onClick={onClose}>Mock close generate modal</button>
    </div>
  ),
}))

vi.mock('../components/question-bank/aiGenerationQuota', () => ({
  formatCountdown: () => '',
}))

vi.mock('../components/ui', () => ({
  DetailSkeleton: () => <div>Loading…</div>,
  EmptyState: ({ title }) => <div>{title}</div>,
  FieldError: ({ message }) => (message ? <div>{message}</div> : null),
  Modal: ({ title, children }) => <div data-testid="mock-modal" data-title={title}>{children}</div>,
  PageIntro: ({ title }) => <div>{title}</div>,
  Panel: ({ children, className }) => <div className={className}>{children}</div>,
  Pill: ({ children }) => <span>{children}</span>,
  SectionHeader: ({ title, subtitle, action }) => (
    <div>
      <span>{title}</span>
      {subtitle && <span>{subtitle}</span>}
      {action}
    </div>
  ),
  StatCard: ({ label, value }) => <div>{label}: {value}</div>,
  StatGridSkeleton: () => <div>Loading…</div>,
}))

// Minimal DOM shim for React 19 createRoot in a Node test environment — same
// approach already established in AssessmentGenerateModal.test.jsx (this
// project has no jsdom/testing-library dependency; duplicated here rather
// than extracting a shared harness, to keep this an additive-only change).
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
  // React-DOM's <select> reconciliation (updateOptions) reads node.options
  // as an options-like collection with a .length — a real <select> exposes
  // this natively; this shim only needs the read side (AssessmentBuilder.jsx
  // renders several <select> blueprint/placement controls that
  // AssessmentGenerateModal.jsx's own, select-free test never needed).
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

describe('AssessmentBuilder — Approved pool coverage refresh on modal close', () => {
  let container
  let root

  const assessment = {
    id: 'assessment-1',
    title: 'Sample Graded Quiz',
    status: 'draft',
    is_graded: true,
    type: 'session_quiz',
    form_count: 1,
    groups: [],
  }

  const blueprintPayload = {
    total_marks: 10,
    rows: [{ topic_id: 't1', easy_count: 0, medium_count: 1, hard_count: 0, session_ids: [] }],
    type_counts: [{ question_type: 'single_choice', item_count: 1 }],
  }

  // Nothing approved yet for topic t1 / medium / single_choice — both the
  // topic x difficulty slot and the per-type quota are short by 1.
  const missingReadiness = { items: [], pending_ai: [] }

  // The exact same blueprint requirement, now backed by one approved
  // question — no gap remains in either dimension.
  const resolvedReadiness = {
    items: [{ topic_id: 't1', topic_name: 'Topic One', difficulty: 'medium', question_type: 'single_choice', approved_count: 1 }],
    pending_ai: [],
  }

  beforeEach(() => {
    vi.clearAllMocks()
    container = doc.createElement('div')
    root = createRoot(container)

    listManagedAssessments.mockResolvedValue({ items: [assessment], meta: { total: 1 } })
    listTopics.mockResolvedValue([{ id: 't1', name: 'Topic One' }])
    listAcademicModules.mockResolvedValue([])
    getBlueprint.mockResolvedValue(blueprintPayload)
    fetchAssessmentAiGeneration.mockResolvedValue({ task: null })
  })

  afterEach(async () => {
    if (root) {
      await act(async () => {
        root.unmount()
      })
    }
  })

  it('force-refreshes readiness and clears stale gaps when the generation modal is closed', async () => {
    // Call 1: initial load(). Call 2: the mount-time AI-task check also
    // forces a readiness refresh the first time it runs (previousAiTaskRef
    // starts null) — both see the same still-missing state. Call 3 is the
    // one under test: triggered by closing the generation modal.
    getBankReadiness
      .mockResolvedValueOnce(missingReadiness)
      .mockResolvedValueOnce(missingReadiness)
      .mockResolvedValueOnce(resolvedReadiness)

    await act(async () => {
      root.render(<AssessmentBuilder onNavigate={() => {}} />)
    })

    // Before generation: the page's own coverage panel reports the real gap.
    expect(container.textContent).toContain('Approved pool coverage')
    expect(container.textContent).toContain('shortage row')
    expect(container.textContent).not.toContain('Approved pool covers every blueprint requirement')

    const openButtons = findButtons(container)
    const generateButton = openButtons.find((b) => b.textContent.includes('Generate with AI'))
    expect(generateButton).toBeDefined()

    await act(async () => {
      clickButton(generateButton)
    })

    expect(container.textContent).toContain('Mock close generate modal')

    const modalButtons = findButtons(container)
    const closeButton = modalButtons.find((b) => b.textContent.includes('Mock close generate modal'))
    expect(closeButton).toBeDefined()

    await act(async () => {
      clickButton(closeButton)
    })

    // The primary fix: closing the modal must force a fresh readiness fetch.
    expect(getBankReadiness).toHaveBeenCalledTimes(3)
    // The modal itself is gone (generating reset to false).
    expect(container.textContent).not.toContain('Mock close generate modal')
    // The panel recalculated from the fresh, now-covered readiness response.
    expect(container.textContent).toContain('Approved pool covers every blueprint requirement')
    expect(container.textContent).not.toContain('shortage row')
  })
})
