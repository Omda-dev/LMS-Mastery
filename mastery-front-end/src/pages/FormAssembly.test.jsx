import React, { act } from 'react'
import { createRoot } from 'react-dom/client'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  assembleForms,
  getAssessmentCoverage,
  getBankReadiness,
  getBlueprint,
  getGroupForms,
  listForms,
  listManagedAssessments,
  updateFormMarks,
} from '../api/assessmentCore'
import FormAssembly from './FormAssembly'

globalThis.IS_REACT_ACT_ENVIRONMENT = true

vi.mock('../context/UserContext', () => ({
  useUser: () => ({
    can: () => true,
    activeRole: 'academic_administrator',
  }),
}))

vi.mock('../api/assessmentCore', () => ({
  listManagedAssessments: vi.fn(),
  getBankReadiness: vi.fn(),
  listForms: vi.fn(),
  getGroupForms: vi.fn(),
  getBlueprint: vi.fn(),
  getAssessmentCoverage: vi.fn(),
  assembleForms: vi.fn(),
  updateFormMarks: vi.fn(),
  updateGroupForms: vi.fn(),
  updateManagedAssessment: vi.fn(),
}))

vi.mock('../components/question-bank', () => ({
  QuestionAnswerKey: () => <div data-testid="question-answer-key" />,
}))

// Minimal DOM shim for React 19 createRoot in Node test environment
const makeNode = (tag = 'div') => {
  const node = {
    nodeType: 1,
    nodeName: tag.toUpperCase(),
    tagName: tag.toUpperCase(),
    childNodes: [],
    style: {},
    className: '',
    options: tag.toLowerCase() === 'select' ? [] : undefined,
    selectedOptions: tag.toLowerCase() === 'select' ? [] : undefined,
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
      if (this.options && child.tagName === 'OPTION') {
        this.options.push(child)
      }
      return child
    },
    removeChild(child) {
      const i = this.childNodes.indexOf(child)
      if (i !== -1) {
        this.childNodes.splice(i, 1)
        child.parentNode = null
        if (this.options) {
          const optIdx = this.options.indexOf(child)
          if (optIdx !== -1) this.options.splice(optIdx, 1)
        }
      }
      return child
    },
    insertBefore(newNode, refNode) {
      const i = this.childNodes.indexOf(refNode)
      if (i !== -1) this.childNodes.splice(i, 0, newNode)
      else this.childNodes.push(newNode)
      newNode.parentNode = this
      if (this.options && newNode.tagName === 'OPTION') {
        this.options.push(newNode)
      }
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
    return { nodeType: 3, nodeName: '#text', textContent: text, ownerDocument: doc }
  },
  createComment(text) {
    return { nodeType: 8, nodeName: '#comment', textContent: text, ownerDocument: doc }
  },
  createDocumentFragment() {
    const f = makeNode('fragment')
    f.ownerDocument = doc
    return f
  },
  addEventListener() {},
  removeEventListener() {},
}
doc.head.ownerDocument = doc
doc.body.ownerDocument = doc
doc.documentElement.ownerDocument = doc

global.window = {
  document: doc,
  addEventListener() {},
  removeEventListener() {},
  HTMLIFrameElement: class {},
}
doc.defaultView = global.window
global.document = doc
global.HTMLIFrameElement = global.window.HTMLIFrameElement

const findNodes = (node, predicate, acc = []) => {
  if (predicate(node)) acc.push(node)
  for (const child of node.childNodes || []) {
    findNodes(child, predicate, acc)
  }
  return acc
}

const findText = (node, text) =>
  findNodes(node, (n) => typeof n.textContent === 'string' && n.textContent.includes(text))

function isButtonDisabled(button) {
  if (button.disabled === true || button.disabled === '') return true
  const propKey = Object.keys(button).find((k) => k.startsWith('__reactProps'))
  if (propKey && button[propKey]) {
    return Boolean(button[propKey].disabled)
  }
  return false
}

// This DOM shim never wires up real event dispatch (addEventListener() is a
// no-op everywhere), so interaction tests below invoke React's own prop
// handlers directly off the fiber's internal props bag — the same
// technique isButtonDisabled() above already relies on to read `disabled`.
function reactPropsOf(node) {
  const propKey = Object.keys(node).find((k) => k.startsWith('__reactProps'))
  return propKey ? node[propKey] : null
}

function clickNode(node) {
  reactPropsOf(node)?.onClick?.({})
}

const findButtonByText = (root, text) =>
  findNodes(root, (n) => n.tagName === 'BUTTON' && n.textContent?.includes(text))[0]

describe('FormAssembly Component — Backend Coverage Integration (Phase 2d Step 2)', () => {
  let container
  let root

  const sampleAssessments = [
    { id: 'asm-1', title: 'Midterm Exam', type: 'course_exam', is_graded: true, form_count: 1 },
    { id: 'asm-2', title: 'Final Exam', type: 'diploma_final_exam', is_graded: true, form_count: 2 },
  ]

  const sampleBlueprint = {
    total_marks: 20,
    rows: [
      { topic_id: '1', topic_name: 'Module 1', easy_count: 2, medium_count: 0, hard_count: 0 },
    ],
    type_counts: [
      { question_type: 'short_answer', item_count: 2 },
    ],
  }

  beforeEach(() => {
    vi.clearAllMocks()
    container = doc.createElement('div')
    doc.body.appendChild(container)
    root = createRoot(container)

    listManagedAssessments.mockResolvedValue({ items: sampleAssessments })
    getBankReadiness.mockResolvedValue({ items: [], pending_ai: [] })
    listForms.mockResolvedValue({ items: [] })
    getGroupForms.mockResolvedValue({ groups: [], mappings: [] })
    getBlueprint.mockResolvedValue(sampleBlueprint)
  })

  afterEach(() => {
    if (root) {
      act(() => {
        root.unmount()
      })
    }
    if (container.parentNode) {
      container.parentNode.removeChild(container)
    }
  })

  it('A. fetches GET /api/assessments/{id}/coverage when an assessment is loaded/selected', async () => {
    getAssessmentCoverage.mockResolvedValue({
      is_covered: true,
      total_requested: 2,
      total_eligible: 2,
      gaps: [],
      summary: { total_missing: 0 },
    })

    await act(async () => {
      root.render(<FormAssembly pageParams={{ assessmentId: 'asm-1' }} />)
    })

    expect(getAssessmentCoverage).toHaveBeenCalledWith('asm-1')
  })

  it('B. displays "Ready to assemble" and enables Assemble button when coverage reports is_covered: true', async () => {
    getAssessmentCoverage.mockResolvedValue({
      is_covered: true,
      total_requested: 2,
      total_eligible: 2,
      gaps: [],
      summary: { total_missing: 0 },
    })

    await act(async () => {
      root.render(<FormAssembly pageParams={{ assessmentId: 'asm-1' }} />)
    })

    const readyBadges = findText(container, 'Ready to assemble')
    expect(readyBadges.length).toBeGreaterThan(0)

    const buttons = findNodes(container, (n) => n.tagName === 'BUTTON' && n.textContent?.includes('Assemble forms'))
    expect(buttons.length).toBe(1)
    expect(isButtonDisabled(buttons[0])).toBe(false)
  })

  it('C. displays joint gap in GapTable and blocks Assemble when coverage reports is_covered: false', async () => {
    getAssessmentCoverage.mockResolvedValue({
      is_covered: false,
      total_requested: 2,
      total_eligible: 1,
      gaps: [
        {
          topic_id: '1',
          topic_name: 'Module 1',
          difficulty: 'easy',
          question_type: 'short_answer',
          requested: 2,
          available: 1,
          missing: 1,
          reason: 'missing_combination',
        },
      ],
      summary: { total_missing: 1 },
    })

    await act(async () => {
      root.render(<FormAssembly pageParams={{ assessmentId: 'asm-1' }} />)
    })

    // Readiness pill reflects "1 issue to fix"
    const issuePills = findText(container, '1 issue to fix')
    expect(issuePills.length).toBeGreaterThan(0)

    // GapTable reflects exact joint combination
    expect(findText(container, 'Short Answer').length).toBeGreaterThan(0)
    expect(findText(container, 'Module 1').length).toBeGreaterThan(0)
    expect(findText(container, 'Easy').length).toBeGreaterThan(0)

    // Assemble forms button is disabled
    const buttons = findNodes(container, (n) => n.tagName === 'BUTTON' && n.textContent?.includes('Assemble forms'))
    expect(buttons.length).toBe(1)
    expect(isButtonDisabled(buttons[0])).toBe(true)
  })

  it('D. displays multiplied values directly from backend coverage in multi-group/form-count scenario', async () => {
    getAssessmentCoverage.mockResolvedValue({
      is_covered: false,
      total_requested: 6,
      total_eligible: 2,
      gaps: [
        {
          topic_id: '1',
          topic_name: 'Module 1',
          difficulty: 'easy',
          question_type: 'short_answer',
          requested: 6,
          available: 2,
          missing: 4,
        },
      ],
      summary: { total_missing: 4, form_count: 3 },
    })

    await act(async () => {
      root.render(<FormAssembly pageParams={{ assessmentId: 'asm-1' }} />)
    })

    expect(findText(container, 'Requested: 6').length).toBeGreaterThan(0)
    expect(findText(container, 'Approved coverage: 2').length).toBeGreaterThan(0)
    expect(findText(container, '4 issues to fix').length).toBeGreaterThan(0)
  })

  it('E. blocks Assemble and shows error state when coverage fetch fails', async () => {
    getAssessmentCoverage.mockRejectedValue(new Error('Network error loading coverage'))

    await act(async () => {
      root.render(<FormAssembly pageParams={{ assessmentId: 'asm-1' }} />)
    })

    expect(findText(container, 'Coverage check failed').length).toBeGreaterThan(0)
    expect(findText(container, 'Network error loading coverage').length).toBeGreaterThan(0)

    const buttons = findNodes(container, (n) => n.tagName === 'BUTTON' && n.textContent?.includes('Assemble forms'))
    expect(buttons.length).toBe(1)
    expect(isButtonDisabled(buttons[0])).toBe(true)
  })

  it('F. discards previous coverage when switching assessments so stale coverage is never shown', async () => {
    let resolveFirst
    const firstCoveragePromise = new Promise((res) => {
      resolveFirst = res
    })
    getAssessmentCoverage.mockImplementation((id) => {
      if (id === 'asm-1') return firstCoveragePromise
      return Promise.resolve({
        is_covered: true,
        total_requested: 4,
        total_eligible: 4,
        gaps: [],
        summary: { total_missing: 0 },
      })
    })

    await act(async () => {
      root.render(<FormAssembly pageParams={{ assessmentId: 'asm-1' }} />)
    })

    // While asm-1 is pending, coverage loading text is visible
    expect(findText(container, 'Checking blueprint coverage…').length).toBeGreaterThan(0)

    // Now re-render with asm-2 before asm-1 finishes
    await act(async () => {
      root.render(<FormAssembly pageParams={{ assessmentId: 'asm-2' }} />)
    })

    // Resolve asm-1 late
    resolveFirst({
      is_covered: false,
      total_requested: 99,
      total_eligible: 0,
      gaps: [{ topic_name: 'Stale Topic', difficulty: 'easy', question_type: 'code', missing: 99 }],
      summary: { total_missing: 99 },
    })

    await act(async () => {
      await firstCoveragePromise
    })

    // Verify stale asm-1 data is NOT rendered
    expect(findText(container, 'Stale Topic').length).toBe(0)
    expect(findText(container, 'Ready to assemble').length).toBeGreaterThan(0)
  })

  it('G. preserves pending AI review information under matching gap row without overriding is_covered', async () => {
    getBankReadiness.mockResolvedValue({
      items: [],
      pending_ai: [
        {
          topic_id: 1,
          topic_name: 'Module 1',
          difficulty: 'easy',
          question_type: 'short_answer',
          draft_count: 1,
          in_review_count: 2,
        },
      ],
    })

    getAssessmentCoverage.mockResolvedValue({
      is_covered: false,
      total_requested: 2,
      total_eligible: 0,
      gaps: [
        {
          topic_id: '1',
          topic_name: 'Module 1',
          difficulty: 'easy',
          question_type: 'short_answer',
          requested: 2,
          available: 0,
          missing: 2,
        },
      ],
      summary: { total_missing: 2 },
    })

    await act(async () => {
      root.render(<FormAssembly pageParams={{ assessmentId: 'asm-1' }} />)
    })

    // Pending AI note is rendered under the row
    expect(findText(container, 'still a draft').length).toBeGreaterThan(0)
    expect(findText(container, 'already in Question Review').length).toBeGreaterThan(0)

    // But readiness is still NOT ready
    expect(findText(container, 'Ready to assemble').length).toBe(0)
    expect(findText(container, '2 issues to fix').length).toBeGreaterThan(0)
  })

  // Performance fix #6: readiness used to be awaited together with the
  // assessments list (Promise.all) before selectedId/Stage 2
  // (forms/group-forms/blueprint/coverage) could start — even though none
  // of those four calls read readiness data at all. Readiness now loads
  // independently. Proof: leave getBankReadiness() permanently pending
  // (never resolved) and confirm Stage 2 still fires anyway, driven only
  // by the assessments list resolving.
  it('H. Stage 2 (forms/group-forms/blueprint/coverage) starts as soon as selectedId is known, without waiting for bank/readiness', async () => {
    getBankReadiness.mockReturnValue(new Promise(() => {})) // never resolves
    listForms.mockResolvedValue({ items: [] })
    getGroupForms.mockResolvedValue({ groups: [], mappings: [] })
    getBlueprint.mockResolvedValue(sampleBlueprint)
    getAssessmentCoverage.mockResolvedValue({
      is_covered: true, total_requested: 0, total_eligible: 0, gaps: [], summary: { total_missing: 0 },
    })

    await act(async () => {
      root.render(<FormAssembly pageParams={{ assessmentId: 'asm-1' }} />)
    })

    expect(listForms).toHaveBeenCalledWith('asm-1')
    expect(getGroupForms).toHaveBeenCalledWith('asm-1')
    expect(getBlueprint).toHaveBeenCalledWith('asm-1')
    expect(getAssessmentCoverage).toHaveBeenCalledWith('asm-1')
    // The page itself is usable (not stuck on the loading skeleton) even
    // though readiness never resolved.
    expect(findText(container, 'Assembly controls').length).toBeGreaterThan(0)
  })
})

// Render-performance fix (FormCard/FormQuestion/DistributionBlock now
// wrapped in memo(), with the marks-editing handlers stabilized via
// useCallback so memo() isn't defeated by freshly-created closures — see
// FormAssembly.jsx). This harness has no working event dispatch
// (addEventListener() is a no-op on every shimmed node, so real
// click/input DOM events never propagate), so these tests invoke React's
// own prop handlers directly off the internal `__reactProps$...` bag —
// exactly the mechanism isButtonDisabled() above already relies on to
// read `disabled`, just also used here to CALL onClick/onChange. This
// environment cannot produce a render-count measurement (no jsdom, no
// React DevTools profiler, no testing-library) — these tests instead
// verify the behavioral correctness the optimization must not break:
// editing/saving one form's marks, isolation from a sibling form, Cancel,
// and expand/collapse.
describe('FormAssembly Component — render-performance refactor correctness (Performance Fix #4)', () => {
  let container
  let root

  const sampleAssessments = [
    { id: 'asm-1', title: 'Midterm Exam', type: 'course_exam', is_graded: true, form_count: 1 },
  ]

  const sampleBlueprint = {
    total_marks: 20,
    rows: [{ topic_id: '1', topic_name: 'Module 1', easy_count: 2, medium_count: 0, hard_count: 0 }],
    type_counts: [{ question_type: 'single_choice', item_count: 2 }],
  }

  const twoFormsWithItems = [
    {
      id: 'form-a', version: '1', status: 'ready', item_count: 2, total_marks: 10,
      items: [
        { id: 'qa1', position: 1, content: 'Question A1', points: 5, type: 'single_choice', difficulty: 'easy' },
        { id: 'qa2', position: 2, content: 'Question A2', points: 5, type: 'single_choice', difficulty: 'easy' },
      ],
    },
    {
      id: 'form-b', version: '2', status: 'ready', item_count: 1, total_marks: 8,
      items: [
        { id: 'qb1', position: 1, content: 'Question B1', points: 8, type: 'single_choice', difficulty: 'easy' },
      ],
    },
  ]

  beforeEach(() => {
    vi.clearAllMocks()
    container = doc.createElement('div')
    doc.body.appendChild(container)
    root = createRoot(container)

    listManagedAssessments.mockResolvedValue({ items: sampleAssessments })
    getBankReadiness.mockResolvedValue({ items: [], pending_ai: [] })
    listForms.mockResolvedValue({ items: twoFormsWithItems })
    getGroupForms.mockResolvedValue({ groups: [], mappings: [] })
    getBlueprint.mockResolvedValue(sampleBlueprint)
    getAssessmentCoverage.mockResolvedValue({
      is_covered: true, total_requested: 2, total_eligible: 2, gaps: [], summary: { total_missing: 0 },
    })
  })

  afterEach(() => {
    if (root) {
      act(() => {
        root.unmount()
      })
    }
    if (container.parentNode) {
      container.parentNode.removeChild(container)
    }
  })

  function cardRootFor(formLabel) {
    const toggleButton = findNodes(container, (n) => n.tagName === 'BUTTON' && n.textContent?.includes(formLabel))[0]
    return toggleButton?.parentNode
  }

  it('H. entering edit mode and saving marks on one form works correctly and never puts a sibling form into edit mode', async () => {
    // saveMarks() reads the CURRENT marks via a ref (editValuesRef) rather
    // than closing over editValues directly (see FormAssembly.jsx) so its
    // identity can stay stable across keystrokes without going stale —
    // saving immediately after seeding edit mode (no further edits) is the
    // most direct check that the ref is populated with the seeded values
    // by the time Save is clicked, i.e. the ref-based read is correct.
    const updatedFormA = {
      id: 'form-a', version: '1', status: 'ready', item_count: 2, total_marks: 10,
      items: [
        { id: 'qa1', position: 1, content: 'Question A1', points: 5, type: 'single_choice', difficulty: 'easy' },
        { id: 'qa2', position: 2, content: 'Question A2', points: 5, type: 'single_choice', difficulty: 'easy' },
      ],
    }
    updateFormMarks.mockResolvedValue(updatedFormA)

    await act(async () => {
      root.render(<FormAssembly pageParams={{ assessmentId: 'asm-1' }} />)
    })

    // Expand both forms.
    await act(async () => {
      clickNode(findButtonByText(container, 'Form 1'))
      clickNode(findButtonByText(container, 'Form 2'))
    })

    const formACard = cardRootFor('Form 1')
    const formBCard = cardRootFor('Form 2')
    expect(formACard).toBeTruthy()
    expect(formBCard).toBeTruthy()

    // Enter edit mode on form A only.
    await act(async () => {
      clickNode(findButtonByText(formACard, 'Edit marks'))
    })

    const formAInputs = findNodes(formACard, (n) => n.tagName === 'INPUT')
    expect(formAInputs.length).toBe(2)
    expect(formAInputs.map((n) => n.value)).toEqual(['5', '5'])
    expect(findText(formACard, 'Allocated: 10.00 / 20.00').length).toBeGreaterThan(0)
    // Sibling form B must never have entered edit mode, and its own
    // content stays exactly as rendered before form A's edit started.
    expect(findNodes(formBCard, (n) => n.tagName === 'INPUT').length).toBe(0)
    expect(findText(formBCard, 'Question B1').length).toBeGreaterThan(0)

    // Save (no further edits — proves saveMarks' ref-based read of the
    // seeded marks is correct).
    await act(async () => {
      clickNode(findButtonByText(formACard, 'Save marks'))
      await Promise.resolve()
      await Promise.resolve()
    })

    expect(updateFormMarks).toHaveBeenCalledWith('asm-1', 'form-a', [
      { id: 'qa1', points: 5 },
      { id: 'qa2', points: 5 },
    ])
    // Edit mode exited and form B is still untouched throughout.
    expect(findNodes(formACard, (n) => n.tagName === 'INPUT').length).toBe(0)
    expect(findText(container, 'Marks updated for this form.').length).toBeGreaterThan(0)
    expect(findNodes(formBCard, (n) => n.tagName === 'INPUT').length).toBe(0)
    expect(findText(formBCard, 'Question B1').length).toBeGreaterThan(0)
  })

  it('I. Cancel discards edit mode without persisting anything', async () => {
    await act(async () => {
      root.render(<FormAssembly pageParams={{ assessmentId: 'asm-1' }} />)
    })

    await act(async () => {
      clickNode(findButtonByText(container, 'Form 1'))
    })
    const formACard = cardRootFor('Form 1')

    await act(async () => {
      clickNode(findButtonByText(formACard, 'Edit marks'))
    })
    expect(findNodes(formACard, (n) => n.tagName === 'INPUT').length).toBe(2)

    await act(async () => {
      clickNode(findButtonByText(formACard, 'Cancel'))
    })

    expect(updateFormMarks).not.toHaveBeenCalled()
    expect(findNodes(formACard, (n) => n.tagName === 'INPUT').length).toBe(0)
    // Back to the read-only display of the original, unedited value.
    expect(findText(formACard, '5 marks').length).toBeGreaterThan(0)
    expect(findText(formACard, 'Edit marks').length).toBeGreaterThan(0)
  })

  it('J. expand/collapse still shows and hides a form\'s question list independently per form', async () => {
    await act(async () => {
      root.render(<FormAssembly pageParams={{ assessmentId: 'asm-1' }} />)
    })

    expect(findText(container, 'Question A1').length).toBe(0)
    expect(findText(container, 'Question B1').length).toBe(0)

    await act(async () => {
      clickNode(findButtonByText(container, 'Form 1'))
    })

    expect(findText(container, 'Question A1').length).toBeGreaterThan(0)
    // Form B stays collapsed — its questions are not shown.
    expect(findText(container, 'Question B1').length).toBe(0)

    await act(async () => {
      clickNode(findButtonByText(container, 'Form 1'))
    })

    expect(findText(container, 'Question A1').length).toBe(0)
  })
})
