import React, { act } from 'react'
import { createRoot } from 'react-dom/client'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { fetchAssessmentAiGeneration, getAssessmentCoverage, startAssessmentAiGeneration } from '../../api/assessmentCore'
import { AssessmentGenerateModal } from './AssessmentGenerateModal'

globalThis.IS_REACT_ACT_ENVIRONMENT = true

vi.mock('../../api/assessmentCore', () => ({
  fetchAssessmentAiGeneration: vi.fn(),
  getAssessmentCoverage: vi.fn(),
  startAssessmentAiGeneration: vi.fn(),
}))

vi.mock('../ui', () => ({
  Modal: ({ title, children }) => (
    <div data-testid="mock-modal" data-title={title}>
      {children}
    </div>
  ),
}))

// Minimal DOM shim for React 19 createRoot in Node test environment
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

describe('AssessmentGenerateModal coverage-aware actions', () => {
  let container
  let root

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

  it('A. Covered state: renders Covered diagnostic and actions (Open Form Assembly, Generate Full Blueprint, Cancel)', async () => {
    getAssessmentCoverage.mockResolvedValue({
      is_covered: true,
      total_requested: 10,
      total_eligible: 10,
      gaps: [],
      conflicts: [],
      summary: { total_missing: 0, has_conflicts: false, gap_types: [] },
    })

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })

    expect(container.textContent).toContain('Blueprint coverage: Covered')
    expect(container.textContent).toContain('Open Form Assembly')
    expect(container.textContent).toContain('Generate Full Blueprint')
    expect(container.textContent).toContain('Cancel')
    expect(container.textContent).not.toContain('Generate Missing Questions')
  })

  it('B. Covered state: clicking "Generate Full Blueprint" calls POST with { force: true }', async () => {
    getAssessmentCoverage.mockResolvedValue({
      is_covered: true,
      total_requested: 10,
      total_eligible: 10,
      gaps: [],
      conflicts: [],
      summary: { total_missing: 0, has_conflicts: false, gap_types: [] },
    })
    startAssessmentAiGeneration.mockResolvedValue({ task: { id: 'task-1' } })

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })

    const buttons = findButtons(container)
    const generateBtn = buttons.find((b) => b.textContent.includes('Generate Full Blueprint'))
    expect(generateBtn).toBeDefined()

    await act(async () => {
      clickButton(generateBtn)
    })

    expect(startAssessmentAiGeneration).toHaveBeenCalledTimes(1)
    expect(startAssessmentAiGeneration).toHaveBeenCalledWith(42, { force: true })
  })

  it('C. Covered state: clicking "Open Form Assembly" closes modal and navigates to form-assembly route', async () => {
    getAssessmentCoverage.mockResolvedValue({
      is_covered: true,
      total_requested: 10,
      total_eligible: 10,
      gaps: [],
      conflicts: [],
      summary: { total_missing: 0, has_conflicts: false, gap_types: [] },
    })
    const onClose = vi.fn()
    const onNavigate = vi.fn()

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={onClose} onNavigate={onNavigate} />)
    })

    const buttons = findButtons(container)
    const openBtn = buttons.find((b) => b.textContent.includes('Open Form Assembly'))
    expect(openBtn).toBeDefined()

    await act(async () => {
      clickButton(openBtn)
    })

    expect(onClose).toHaveBeenCalledTimes(1)
    expect(onNavigate).toHaveBeenCalledTimes(1)
    expect(onNavigate).toHaveBeenCalledWith('form-assembly', { assessmentId: 42 })
  })

  it('D. Uncovered state: displays missing requirements and actions (Generate Missing Questions, Generate Full Blueprint, Cancel)', async () => {
    getAssessmentCoverage.mockResolvedValue({
      is_covered: false,
      gaps: [
        {
          topic_name: 'Module 1',
          difficulty: 'easy',
          question_type: 'short_answer',
          requested: 2,
          available: 1,
          missing: 1,
        },
      ],
      conflicts: [],
      summary: {
        total_missing: 1,
        definitive_missing: 1,
        combinatorial_missing: 0,
        has_conflicts: false,
      },
    })

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })

    expect(container.textContent).toContain('Missing requirements')
    expect(container.textContent).toContain('Module 1')
    expect(container.textContent).toContain('Easy · Short Answer · Missing 1')
    expect(container.textContent).toContain('Generate Missing Questions')
    expect(container.textContent).toContain('Generate Full Blueprint')
    expect(container.textContent).toContain('Cancel')
    expect(container.textContent).not.toContain('Open Form Assembly')
  })

  it('E. Uncovered state: clicking "Generate Missing Questions" calls POST with { force: false }', async () => {
    getAssessmentCoverage.mockResolvedValue({
      is_covered: false,
      gaps: [
        {
          topic_name: 'Module 1',
          difficulty: 'easy',
          question_type: 'short_answer',
          requested: 2,
          available: 1,
          missing: 1,
        },
      ],
      conflicts: [],
      summary: {
        total_missing: 1,
        definitive_missing: 1,
        combinatorial_missing: 0,
        has_conflicts: false,
      },
    })
    startAssessmentAiGeneration.mockResolvedValue({ task: { id: 'task-1' } })

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })

    const buttons = findButtons(container)
    const missingBtn = buttons.find((b) => b.textContent.includes('Generate Missing Questions'))
    expect(missingBtn).toBeDefined()

    await act(async () => {
      clickButton(missingBtn)
    })

    expect(startAssessmentAiGeneration).toHaveBeenCalledTimes(1)
    expect(startAssessmentAiGeneration).toHaveBeenCalledWith(42, { force: false })
  })

  it('F. Uncovered state: clicking "Generate Full Blueprint" calls POST with { force: true }', async () => {
    getAssessmentCoverage.mockResolvedValue({
      is_covered: false,
      gaps: [
        {
          topic_name: 'Module 1',
          difficulty: 'easy',
          question_type: 'short_answer',
          requested: 2,
          available: 1,
          missing: 1,
        },
      ],
      conflicts: [],
      summary: {
        total_missing: 1,
        definitive_missing: 1,
        combinatorial_missing: 0,
        has_conflicts: false,
      },
    })
    startAssessmentAiGeneration.mockResolvedValue({ task: { id: 'task-1' } })

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })

    const buttons = findButtons(container)
    const fullBtn = buttons.find((b) => b.textContent.includes('Generate Full Blueprint'))
    expect(fullBtn).toBeDefined()

    await act(async () => {
      clickButton(fullBtn)
    })

    expect(startAssessmentAiGeneration).toHaveBeenCalledTimes(1)
    expect(startAssessmentAiGeneration).toHaveBeenCalledWith(42, { force: true })
  })

  it('G. Conflict-only state: displays conflict diagnostic, offers BOTH Generate Missing Questions and Generate Full Blueprint', async () => {
    getAssessmentCoverage.mockResolvedValue({
      is_covered: false,
      gaps: [],
      conflicts: [
        {
          topic_id: 1,
          difficulty: 'medium',
          competing_types: ['single_choice', 'multiple_response'],
        },
      ],
      summary: {
        total_missing: 1,
        has_conflicts: true,
        gap_types: [],
      },
    })
    startAssessmentAiGeneration.mockResolvedValue({ task: { id: 'task-1' } })

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })

    expect(container.textContent).toContain('Unresolved combination conflict')
    // The backend can resolve conflict-derived shortfalls via
    // planFromConflicts(), so the conflict banner must not claim Full
    // Blueprint is the only way to generate.
    expect(container.textContent).not.toContain('Generate Full Blueprint can be used to generate fresh questions for all blueprint requirements.')
    expect(container.textContent).toContain('Generate Missing Questions')
    expect(container.textContent).toContain('Generate Full Blueprint')
    expect(container.textContent).toContain('Cancel')
    // No definitive gap rows exist, so the gap-row list stays empty/hidden —
    // this is a different assertion from "Missing Only is unavailable".
    expect(container.textContent).not.toContain('Missing requirements')

    const buttons = findButtons(container)
    const missingBtn = buttons.find((b) => b.textContent.includes('Generate Missing Questions'))
    expect(missingBtn).toBeDefined()

    await act(async () => {
      clickButton(missingBtn)
    })

    // force=false already reaches the backend path that resolves
    // coverage.conflicts through AssessmentGenerationBatchPlanner::planFromConflicts().
    expect(startAssessmentAiGeneration).toHaveBeenCalledWith(42, { force: false })
  })

  it('G2. Conflict-only state: clicking "Generate Full Blueprint" still sends { force: true }', async () => {
    getAssessmentCoverage.mockResolvedValue({
      is_covered: false,
      gaps: [],
      conflicts: [
        {
          topic_id: 1,
          difficulty: 'medium',
          competing_types: ['single_choice', 'multiple_response'],
        },
      ],
      summary: {
        total_missing: 1,
        has_conflicts: true,
        gap_types: [],
      },
    })
    startAssessmentAiGeneration.mockResolvedValue({ task: { id: 'task-1' } })

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })

    const buttons = findButtons(container)
    const fullBtn = buttons.find((b) => b.textContent.includes('Generate Full Blueprint'))
    expect(fullBtn).toBeDefined()

    await act(async () => {
      clickButton(fullBtn)
    })

    expect(startAssessmentAiGeneration).toHaveBeenCalledWith(42, { force: true })
  })

  it('H. Duplicate click protection: clicking a Generate action while submitting does not create duplicate POST requests', async () => {
    getAssessmentCoverage.mockResolvedValue({
      is_covered: false,
      gaps: [
        {
          topic_name: 'Module 1',
          difficulty: 'easy',
          question_type: 'short_answer',
          missing: 1,
        },
      ],
      conflicts: [],
      summary: { total_missing: 1, has_conflicts: false },
    })

    let resolvePost
    startAssessmentAiGeneration.mockReturnValue(
      new Promise((resolve) => {
        resolvePost = resolve
      }),
    )

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })

    const buttons = findButtons(container)
    const missingBtn = buttons.find((b) => b.textContent.includes('Generate Missing Questions'))
    const fullBtn = buttons.find((b) => b.textContent.includes('Generate Full Blueprint'))

    // First click initiates submission
    act(() => {
      clickButton(missingBtn)
    })
    expect(startAssessmentAiGeneration).toHaveBeenCalledTimes(1)

    // Second click during flight is blocked
    act(() => {
      clickButton(fullBtn)
    })
    expect(startAssessmentAiGeneration).toHaveBeenCalledTimes(1)

    // Complete in-flight promise
    await act(async () => {
      resolvePost({ task: { id: 'task-1' } })
    })
  })

  it('I. Existing 200 already-covered response still behaves correctly', async () => {
    getAssessmentCoverage.mockResolvedValue({
      is_covered: false,
      gaps: [
        {
          topic_name: 'Module 1',
          difficulty: 'easy',
          question_type: 'short_answer',
          missing: 1,
        },
      ],
      conflicts: [],
      summary: { total_missing: 1, has_conflicts: false },
    })
    startAssessmentAiGeneration.mockResolvedValue({
      task: null,
      covered: true,
      message: 'Every blueprint slot is already covered by approved questions in the Question Bank.',
    })

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })

    const buttons = findButtons(container)
    const missingBtn = buttons.find((b) => b.textContent.includes('Generate Missing Questions'))

    await act(async () => {
      clickButton(missingBtn)
    })

    expect(container.textContent).toContain('Blueprint is already covered')
    expect(container.textContent).toContain('Every blueprint slot is already covered by approved questions in the Question Bank.')
    expect(container.textContent).toContain('Use existing questions')
    expect(container.textContent).toContain('Generate with AI anyway')
  })

  it('Opening modal requests GET /api/assessments/{id}/coverage without calling POST', async () => {
    getAssessmentCoverage.mockResolvedValue({
      is_covered: true,
      total_requested: 5,
      total_eligible: 5,
      gaps: [],
      conflicts: [],
      summary: { total_missing: 0, has_conflicts: false, gap_types: [] },
    })

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })

    expect(getAssessmentCoverage).toHaveBeenCalledWith(42)
    expect(startAssessmentAiGeneration).not.toHaveBeenCalled()
  })

  it('Coverage failure renders readable error without starting AI generation', async () => {
    getAssessmentCoverage.mockRejectedValue(new Error('Network error loading coverage'))

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })

    expect(container.textContent).toContain('Failed to check blueprint coverage')
    expect(container.textContent).toContain('Network error loading coverage')
    expect(startAssessmentAiGeneration).not.toHaveBeenCalled()
  })

  it('J. Post-completion coverage refresh: covered blueprint displays Covered diagnostic and actions', async () => {
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 2 }],
      conflicts: [],
      summary: { total_missing: 2, has_conflicts: false },
    })

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })

    expect(container.textContent).toContain('Blueprint coverage: 2 questions missing')

    // Refreshed coverage after task completion
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: true,
      total_requested: 10,
      total_eligible: 10,
      gaps: [],
      conflicts: [],
      summary: { total_missing: 0, has_conflicts: false, gap_types: [] },
    })

    // Simulate task completion
    await act(async () => {
      root.render(
        <AssessmentGenerateModal
          assessmentId={42}
          aiTask={{ id: 'task-1', status: 'completed', generated: 2 }}
          onClose={() => {}}
          onNavigate={() => {}}
        />,
      )
    })

    expect(getAssessmentCoverage).toHaveBeenCalledTimes(2)
    expect(container.textContent).toContain('AI generation completed')
    expect(container.textContent).toContain('2 questions generated and imported into Question Bank.')
    expect(container.textContent).toContain('Blueprint coverage: Covered')
    expect(container.textContent).toContain('Open Form Assembly')
    expect(container.textContent).toContain('Generate Full Blueprint')
    expect(container.textContent).toContain('Cancel')
    expect(container.textContent).not.toContain('Generate Missing Questions')
  })

  it('K. Post-completion coverage refresh: partially uncovered blueprint displays "Questions submitted for review" and review navigation', async () => {
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 2 }],
      conflicts: [],
      summary: { total_missing: 2, has_conflicts: false },
    })

    const onClose = vi.fn()
    const onNavigate = vi.fn()

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={onClose} onNavigate={onNavigate} />)
    })

    expect(container.textContent).toContain('Blueprint coverage: 2 questions missing')

    // Refreshed coverage: still 1 question missing (questions imported as IN_REVIEW)
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 1 }],
      conflicts: [],
      summary: { total_missing: 1, has_conflicts: false },
    })

    await act(async () => {
      root.render(
        <AssessmentGenerateModal
          assessmentId={42}
          aiTask={{ id: 'task-1', status: 'completed', generated: 1 }}
          onClose={onClose}
          onNavigate={onNavigate}
        />,
      )
    })

    expect(getAssessmentCoverage).toHaveBeenCalledTimes(2)
    expect(container.textContent).toContain('Questions submitted for review')
    expect(container.textContent).toContain('1 question generated and awaiting reviewer approval. Once approved, this assessment will be ready to assemble.')
    expect(container.textContent).not.toContain('Blueprint coverage: 1 question missing')
    expect(container.textContent).not.toContain('Missing requirements')
    expect(container.textContent).not.toContain('Generate Missing Questions')
    expect(container.textContent).toContain('Close')
    expect(container.textContent).toContain('Open Question Review')

    const buttons = findButtons(container)
    const reviewBtn = buttons.find((b) => b.textContent.includes('Open Question Review'))
    expect(reviewBtn).toBeDefined()

    await act(async () => {
      clickButton(reviewBtn)
    })

    expect(onClose).toHaveBeenCalledTimes(1)
    expect(onNavigate).toHaveBeenCalledWith('question-review')
  })

  it('L. Post-completion coverage refresh: conflict-only blueprint routes to review pending state', async () => {
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 1 }],
      conflicts: [],
      summary: { total_missing: 1, has_conflicts: false },
    })

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })

    // Refreshed coverage has conflicts only
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: false,
      gaps: [],
      conflicts: [{ topic_id: 1, difficulty: 'medium', competing_types: ['single_choice'] }],
      summary: { total_missing: 1, has_conflicts: true, gap_types: [] },
    })

    await act(async () => {
      root.render(
        <AssessmentGenerateModal
          assessmentId={42}
          aiTask={{ id: 'task-1', status: 'completed', generated: 1 }}
          onClose={() => {}}
          onNavigate={() => {}}
        />,
      )
    })

    expect(container.textContent).toContain('Questions submitted for review')
    expect(container.textContent).toContain('Open Question Review')
    expect(container.textContent).toContain('Close')
    expect(container.textContent).not.toContain('Generate Missing Questions')
    expect(container.textContent).not.toContain('Missing requirements')
  })

  it('M. While refreshing coverage after generation: shows refreshing indicator and does not show stale coverage', async () => {
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 5 }],
      conflicts: [],
      summary: { total_missing: 5, has_conflicts: false },
    })

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })

    expect(container.textContent).toContain('Blueprint coverage: 5 questions missing')

    let resolveRefresh
    getAssessmentCoverage.mockReturnValueOnce(
      new Promise((resolve) => {
        resolveRefresh = resolve
      }),
    )

    // Trigger task completion
    act(() => {
      root.render(
        <AssessmentGenerateModal
          assessmentId={42}
          aiTask={{ id: 'task-1', status: 'completed', generated: 5 }}
          onClose={() => {}}
          onNavigate={() => {}}
        />,
      )
    })

    // While refresh is pending:
    expect(container.textContent).toContain('Refreshing blueprint coverage…')
    expect(container.textContent).not.toContain('Blueprint coverage: 5 questions missing')
    expect(container.textContent).not.toContain('Missing requirements')

    // Resolve refresh
    await act(async () => {
      resolveRefresh({
        is_covered: true,
        gaps: [],
        conflicts: [],
        summary: { total_missing: 0, has_conflicts: false },
      })
    })

    expect(container.textContent).not.toContain('Refreshing blueprint coverage…')
    expect(container.textContent).toContain('Blueprint coverage: Covered')
  })

  it('N. Coverage refresh error: displays readable error banner without marking blueprint covered', async () => {
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 2 }],
      conflicts: [],
      summary: { total_missing: 2, has_conflicts: false },
    })

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })

    // Second call rejects
    getAssessmentCoverage.mockRejectedValueOnce(new Error('Server unavailable'))

    await act(async () => {
      root.render(
        <AssessmentGenerateModal
          assessmentId={42}
          aiTask={{ id: 'task-1', status: 'completed', generated: 2 }}
          onClose={() => {}}
          onNavigate={() => {}}
        />,
      )
    })

    expect(container.textContent).toContain('AI generation completed')
    expect(container.textContent).toContain('Generation completed, but coverage could not be refreshed.')
    expect(container.textContent).not.toContain('Blueprint coverage: Covered')
    expect(container.textContent).not.toContain('Open Form Assembly')
    expect(container.textContent).toContain('Cancel')
  })

  it('O. No automatic re-generation: task completion and coverage refresh never trigger AI generation automatically', async () => {
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 2 }],
      conflicts: [],
      summary: { total_missing: 2, has_conflicts: false },
    })

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })

    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 1 }],
      conflicts: [],
      summary: { total_missing: 1, has_conflicts: false },
    })

    await act(async () => {
      root.render(
        <AssessmentGenerateModal
          assessmentId={42}
          aiTask={{ id: 'task-1', status: 'completed', generated: 1 }}
          onClose={() => {}}
          onNavigate={() => {}}
        />,
      )
    })

    // startAssessmentAiGeneration was never called!
    expect(startAssessmentAiGeneration).not.toHaveBeenCalled()
  })

  it('P. Step 4 — Same completed task ID does not trigger coverage refresh twice', async () => {
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 2 }],
      conflicts: [],
      summary: { total_missing: 2, has_conflicts: false },
    })

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })
    expect(getAssessmentCoverage).toHaveBeenCalledTimes(1)

    // Task completes
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: true,
      total_requested: 10,
      total_eligible: 10,
      gaps: [],
      conflicts: [],
      summary: { total_missing: 0, has_conflicts: false, gap_types: [] },
    })

    await act(async () => {
      root.render(
        <AssessmentGenerateModal
          assessmentId={42}
          aiTask={{ id: 'task-dedup-1', status: 'completed', generated: 2 }}
          onClose={() => {}}
          onNavigate={() => {}}
        />,
      )
    })
    expect(getAssessmentCoverage).toHaveBeenCalledTimes(2)

    // Re-render multiple times with the SAME completed task ID
    await act(async () => {
      root.render(
        <AssessmentGenerateModal
          assessmentId={42}
          aiTask={{ id: 'task-dedup-1', status: 'completed', generated: 2 }}
          onClose={() => {}}
          onNavigate={() => {}}
        />,
      )
    })
    await act(async () => {
      root.render(
        <AssessmentGenerateModal
          assessmentId={42}
          aiTask={{ id: 'task-dedup-1', status: 'completed', generated: 2 }}
          onClose={() => {}}
          onNavigate={() => {}}
        />,
      )
    })

    // Coverage GET must STILL be exactly 2, never called again for the same task ID
    expect(getAssessmentCoverage).toHaveBeenCalledTimes(2)
  })

  it('Q. Step 4 — Failed task does not trigger post-completion coverage GET', async () => {
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 2 }],
      conflicts: [],
      summary: { total_missing: 2, has_conflicts: false },
    })

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })
    expect(getAssessmentCoverage).toHaveBeenCalledTimes(1)

    // Task fails
    await act(async () => {
      root.render(
        <AssessmentGenerateModal
          assessmentId={42}
          aiTask={{ id: 'task-fail-1', status: 'failed', last_error: 'Quota exceeded' }}
          onClose={() => {}}
          onNavigate={() => {}}
        />,
      )
    })

    // Must NOT call getAssessmentCoverage again
    expect(getAssessmentCoverage).toHaveBeenCalledTimes(1)
    expect(container.textContent).not.toContain('AI generation completed')
    expect(container.textContent).not.toContain('Blueprint coverage: Covered')
  })

  it('R. Step 4 — Cancelled task does not trigger post-completion coverage GET', async () => {
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 2 }],
      conflicts: [],
      summary: { total_missing: 2, has_conflicts: false },
    })

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })
    expect(getAssessmentCoverage).toHaveBeenCalledTimes(1)

    // Task cancelled
    await act(async () => {
      root.render(
        <AssessmentGenerateModal
          assessmentId={42}
          aiTask={{ id: 'task-cancel-1', status: 'cancelled' }}
          onClose={() => {}}
          onNavigate={() => {}}
        />,
      )
    })

    // Must NOT call getAssessmentCoverage again
    expect(getAssessmentCoverage).toHaveBeenCalledTimes(1)
    expect(container.textContent).not.toContain('AI generation completed')
    expect(container.textContent).not.toContain('Blueprint coverage: Covered')
  })

  it('S. Step 4 — Modal does not initiate duplicate polling loops', async () => {
    getAssessmentCoverage.mockResolvedValue({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 2 }],
      conflicts: [],
      summary: { total_missing: 2, has_conflicts: false },
    })

    // Render modal with an active task
    await act(async () => {
      root.render(
        <AssessmentGenerateModal
          assessmentId={42}
          aiTask={{ id: 'task-active-1', status: 'running', generated: 2 }}
          onClose={() => {}}
          onNavigate={() => {}}
        />,
      )
    })

    // Re-render (reopen / prop update) with running task
    await act(async () => {
      root.render(
        <AssessmentGenerateModal
          assessmentId={42}
          aiTask={{ id: 'task-active-1', status: 'running', generated: 3 }}
          onClose={() => {}}
          onNavigate={() => {}}
        />,
      )
    })

    // Modal itself must NOT poll fetchAssessmentAiGeneration (polling is exclusively owned by AssessmentBuilder)
    expect(fetchAssessmentAiGeneration).not.toHaveBeenCalled()
  })

  it('T. Step 4 — Unmount cleans up safely without attempting state updates on unmounted component', async () => {
    let resolvePost
    startAssessmentAiGeneration.mockReturnValue(
      new Promise((resolve) => {
        resolvePost = resolve
      }),
    )
    getAssessmentCoverage.mockResolvedValue({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 1 }],
      conflicts: [],
      summary: { total_missing: 1, has_conflicts: false },
    })
    const onStarted = vi.fn()

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} onStarted={onStarted} />)
    })

    const buttons = findButtons(container)
    const generateBtn = buttons.find((b) => b.textContent.includes('Generate Missing Questions'))

    act(() => {
      clickButton(generateBtn)
    })

    // Unmount component while POST is in-flight
    await act(async () => {
      root.unmount()
      root = null
    })

    // Resolve in-flight request after unmount
    await act(async () => {
      resolvePost({ task: { id: 'task-unmount-1', status: 'queued' } })
    })

    // onStarted was still called to hand off task to AssessmentBuilder for background tracking
    expect(onStarted).toHaveBeenCalledWith({ id: 'task-unmount-1', status: 'queued' })
  })
})

describe('Phase 2e — Step 3: IN_REVIEW workflow', () => {
  let container
  let root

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

  it('Test A: awaiting_review start response renders "Questions submitted for review", navigates to review, and does not start generation', async () => {
    getAssessmentCoverage.mockResolvedValue({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 1 }],
      conflicts: [],
      summary: { total_missing: 1, has_conflicts: false },
    })
    startAssessmentAiGeneration.mockResolvedValue({
      task: null,
      covered: false,
      awaiting_review: true,
      message: 'All missing requirements have already been generated and are awaiting review in the Question Review queue.',
    })

    const onStarted = vi.fn()
    const onClose = vi.fn()
    const onNavigate = vi.fn()

    await act(async () => {
      root.render(
        <AssessmentGenerateModal
          assessmentId={42}
          onClose={onClose}
          onStarted={onStarted}
          onNavigate={onNavigate}
        />,
      )
    })

    const buttons = findButtons(container)
    const generateMissingBtn = buttons.find((b) => b.textContent.includes('Generate Missing Questions'))
    expect(generateMissingBtn).toBeDefined()

    await act(async () => {
      clickButton(generateMissingBtn)
    })

    // startAssessmentAiGeneration was called with force: false
    expect(startAssessmentAiGeneration).toHaveBeenCalledWith(42, { force: false })

    // onStarted is NOT called because task is null
    expect(onStarted).not.toHaveBeenCalled()

    // Title / banner shows Questions submitted for review
    expect(container.textContent).toContain('Questions submitted for review')
    expect(container.textContent).toContain('The AI-generated questions are already in the Question Review queue. Once a reviewer approves them, this assessment will be ready to assemble.')
    expect(container.textContent).not.toContain('Generate Missing Questions')

    // Actions available: Close and Open Question Review
    const updatedButtons = findButtons(container)
    const reviewBtn = updatedButtons.find((b) => b.textContent.includes('Open Question Review'))
    expect(reviewBtn).toBeDefined()

    await act(async () => {
      clickButton(reviewBtn)
    })

    expect(onClose).toHaveBeenCalledTimes(1)
    expect(onNavigate).toHaveBeenCalledWith('question-review')
  })

  it('Test A2: awaiting_review view Close button closes modal', async () => {
    getAssessmentCoverage.mockResolvedValue({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 1 }],
      conflicts: [],
      summary: { total_missing: 1, has_conflicts: false },
    })
    startAssessmentAiGeneration.mockResolvedValue({
      task: null,
      covered: false,
      awaiting_review: true,
    })

    const onClose = vi.fn()

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={onClose} onNavigate={() => {}} />)
    })

    const buttons = findButtons(container)
    const generateMissingBtn = buttons.find((b) => b.textContent.includes('Generate Missing Questions'))
    await act(async () => {
      clickButton(generateMissingBtn)
    })

    const updatedButtons = findButtons(container)
    const closeBtn = updatedButtons.find((b) => b.textContent === 'Close')
    expect(closeBtn).toBeDefined()

    await act(async () => {
      clickButton(closeBtn)
    })

    expect(onClose).toHaveBeenCalledTimes(1)
  })

  it('Test B: Task completed with is_covered: false shows "Questions submitted for review", "Open Question Review", and does not offer Generate Missing', async () => {
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 1 }],
      conflicts: [],
      summary: { total_missing: 1, has_conflicts: false },
    })

    const onClose = vi.fn()
    const onNavigate = vi.fn()

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={onClose} onNavigate={onNavigate} />)
    })

    // Post-completion coverage refresh: is_covered is false because questions are IN_REVIEW
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 1 }],
      conflicts: [],
      summary: { total_missing: 1, has_conflicts: false },
    })

    await act(async () => {
      root.render(
        <AssessmentGenerateModal
          assessmentId={42}
          aiTask={{ id: 'task-completed-test-b', status: 'completed', generated: 1 }}
          onClose={onClose}
          onNavigate={onNavigate}
        />,
      )
    })

    // Expect Questions submitted for review banner
    expect(container.textContent).toContain('Questions submitted for review')
    expect(container.textContent).toContain('1 question generated and awaiting reviewer approval. Once approved, this assessment will be ready to assemble.')
    expect(container.textContent).not.toContain('AI generation failed')
    expect(container.textContent).not.toContain('Failed to check blueprint coverage')
    expect(container.textContent).not.toContain('Generate Missing Questions')
    expect(container.textContent).toContain('Open Question Review')
    expect(container.textContent).toContain('Close')

    const buttons = findButtons(container)
    const reviewBtn = buttons.find((b) => b.textContent.includes('Open Question Review'))
    expect(reviewBtn).toBeDefined()

    await act(async () => {
      clickButton(reviewBtn)
    })

    expect(onClose).toHaveBeenCalledTimes(1)
    expect(onNavigate).toHaveBeenCalledWith('question-review')
  })

  it('Test C: Task completed with is_covered: true preserves ready/assemble state', async () => {
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 1 }],
      conflicts: [],
      summary: { total_missing: 1, has_conflicts: false },
    })

    const onClose = vi.fn()
    const onNavigate = vi.fn()

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={onClose} onNavigate={onNavigate} />)
    })

    // Post-completion coverage refresh: is_covered is true
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: true,
      total_requested: 5,
      total_eligible: 5,
      gaps: [],
      conflicts: [],
      summary: { total_missing: 0, has_conflicts: false },
    })

    await act(async () => {
      root.render(
        <AssessmentGenerateModal
          assessmentId={42}
          aiTask={{ id: 'task-completed-test-c', status: 'completed', generated: 1 }}
          onClose={onClose}
          onNavigate={onNavigate}
        />,
      )
    })

    expect(container.textContent).toContain('AI generation completed')
    expect(container.textContent).toContain('Blueprint coverage: Covered')
    expect(container.textContent).toContain('Open Form Assembly')
    expect(container.textContent).toContain('Generate Full Blueprint')

    const buttons = findButtons(container)
    const assembleBtn = buttons.find((b) => b.textContent.includes('Open Form Assembly'))
    expect(assembleBtn).toBeDefined()

    await act(async () => {
      clickButton(assembleBtn)
    })

    expect(onClose).toHaveBeenCalledTimes(1)
    expect(onNavigate).toHaveBeenCalledWith('form-assembly', { assessmentId: 42 })
  })

  it('Test D: Genuinely failed task preserves existing error notice', async () => {
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 1 }],
      conflicts: [],
      summary: { total_missing: 1, has_conflicts: false },
    })
    startAssessmentAiGeneration.mockResolvedValue({
      task: { id: 'task-fail', status: 'failed', last_error: 'Shared AI quota exceeded' },
      message: 'AI generation started',
    })

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })

    const buttons = findButtons(container)
    const generateBtn = buttons.find((b) => b.textContent.includes('Generate Missing Questions'))
    await act(async () => {
      clickButton(generateBtn)
    })

    expect(container.textContent).toContain('AI generation failed')
    expect(container.textContent).toContain('Shared AI quota exceeded')
    expect(container.textContent).not.toContain('Questions submitted for review')
  })

  it('Test E: Cancelled task preserves existing cancelled notice', async () => {
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 1 }],
      conflicts: [],
      summary: { total_missing: 1, has_conflicts: false },
    })
    startAssessmentAiGeneration.mockResolvedValue({
      task: { id: 'task-cancel', status: 'cancelled' },
      message: 'AI generation started',
    })

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })

    const buttons = findButtons(container)
    const generateBtn = buttons.find((b) => b.textContent.includes('Generate Missing Questions'))
    await act(async () => {
      clickButton(generateBtn)
    })

    expect(container.textContent).toContain('AI generation cancelled')
    expect(container.textContent).toContain('The generation task was cancelled.')
  })

  it('Test F: Verify duplicate completion handling remains guarded', async () => {
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 1 }],
      conflicts: [],
      summary: { total_missing: 1, has_conflicts: false },
    })

    await act(async () => {
      root.render(<AssessmentGenerateModal assessmentId={42} onClose={() => {}} onNavigate={() => {}} />)
    })
    expect(getAssessmentCoverage).toHaveBeenCalledTimes(1)

    // First completion
    getAssessmentCoverage.mockResolvedValueOnce({
      is_covered: false,
      gaps: [{ topic_name: 'Mod 1', difficulty: 'easy', question_type: 'short_answer', missing: 1 }],
      conflicts: [],
      summary: { total_missing: 1, has_conflicts: false },
    })

    await act(async () => {
      root.render(
        <AssessmentGenerateModal
          assessmentId={42}
          aiTask={{ id: 'task-dedup-phase2e', status: 'completed', generated: 1 }}
          onClose={() => {}}
          onNavigate={() => {}}
        />,
      )
    })
    expect(getAssessmentCoverage).toHaveBeenCalledTimes(2)

    // Re-render with same completed task ID
    await act(async () => {
      root.render(
        <AssessmentGenerateModal
          assessmentId={42}
          aiTask={{ id: 'task-dedup-phase2e', status: 'completed', generated: 1 }}
          onClose={() => {}}
          onNavigate={() => {}}
        />,
      )
    })

    // Must NOT call getAssessmentCoverage again
    expect(getAssessmentCoverage).toHaveBeenCalledTimes(2)
  })
})
