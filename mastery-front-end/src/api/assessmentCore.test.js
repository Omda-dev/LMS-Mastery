import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

// Performance fix #3: getBankReadiness()/getAssessmentCoverage() de-dupe
// requests that are already in flight for the same resource, without
// caching a resolved value. Mock the transport layer (apiRequest) directly
// so these tests exercise assessmentCore.js's real de-dupe logic instead of
// a mocked module, the way FormAssembly.test.jsx does.
vi.mock('./http', () => ({
  apiRequest: vi.fn(),
}))

vi.mock('./questionBank', () => ({
  AI_GENERATION_TIMEOUT_MS: 1000,
  normalizeGenerationResult: (payload) => payload,
}))

vi.mock('./axios', () => ({ default: {} }))

const { apiRequest } = await import('./http')
const { getAssessmentCoverage, getBankReadiness } = await import('./assessmentCore')

function deferred() {
  let resolve
  let reject
  const promise = new Promise((res, rej) => {
    resolve = res
    reject = rej
  })
  return { promise, resolve, reject }
}

describe('assessmentCore request de-duplication', () => {
  beforeEach(() => {
    apiRequest.mockReset()
  })
  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('collapses two concurrent getBankReadiness() calls into a single request', async () => {
    const first = deferred()
    apiRequest.mockReturnValueOnce(first.promise)

    const callA = getBankReadiness()
    const callB = getBankReadiness()

    first.resolve({ data: { items: [{ id: 1 }], pending_ai: [] } })
    const [resultA, resultB] = await Promise.all([callA, callB])

    expect(apiRequest).toHaveBeenCalledTimes(1)
    expect(resultA).toEqual(resultB)
  })

  it('collapses two concurrent getAssessmentCoverage(id) calls for the SAME id into one request', async () => {
    const first = deferred()
    apiRequest.mockReturnValueOnce(first.promise)

    const callA = getAssessmentCoverage('assessment-1')
    const callB = getAssessmentCoverage('assessment-1')

    first.resolve({ data: { is_covered: true } })
    await Promise.all([callA, callB])

    expect(apiRequest).toHaveBeenCalledTimes(1)
  })

  it('does NOT de-dupe getAssessmentCoverage() calls for DIFFERENT assessment ids', async () => {
    apiRequest.mockResolvedValueOnce({ data: { is_covered: true } })
    apiRequest.mockResolvedValueOnce({ data: { is_covered: false } })

    await Promise.all([getAssessmentCoverage('assessment-1'), getAssessmentCoverage('assessment-2')])

    expect(apiRequest).toHaveBeenCalledTimes(2)
  })

  it('fires a fresh request for a later, non-concurrent call — no stale caching', async () => {
    apiRequest.mockResolvedValueOnce({ data: { items: [], pending_ai: [] } })
    await getBankReadiness()
    expect(apiRequest).toHaveBeenCalledTimes(1)

    apiRequest.mockResolvedValueOnce({ data: { items: [{ id: 2 }], pending_ai: [] } })
    const second = await getBankReadiness()

    expect(apiRequest).toHaveBeenCalledTimes(2)
    expect(second.items).toEqual([{ id: 2 }])
  })

  it('a concurrent caller shares a rejection, and the NEXT call retries fresh', async () => {
    const first = deferred()
    apiRequest.mockReturnValueOnce(first.promise)

    const callA = getAssessmentCoverage('assessment-9')
    const callB = getAssessmentCoverage('assessment-9')

    first.reject(Object.assign(new Error('network down'), { status: 500 }))

    await expect(callA).rejects.toThrow()
    await expect(callB).rejects.toThrow()
    expect(apiRequest).toHaveBeenCalledTimes(1)

    apiRequest.mockResolvedValueOnce({ data: { is_covered: true } })
    await getAssessmentCoverage('assessment-9')
    expect(apiRequest).toHaveBeenCalledTimes(2)
  })
})
