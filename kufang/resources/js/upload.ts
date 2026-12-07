import { ApiError } from './api'

const uploadBudgetMs = 10_000
const uploadAttempts = 4

function retryDelay(retryAfter: string | null, attempt: number) {
  if (retryAfter && /^\d+$/.test(retryAfter)) return Number(retryAfter) * 1000
  const date = retryAfter && /^[A-Za-z]{3}, /.test(retryAfter) ? Date.parse(retryAfter) : NaN
  return Number.isFinite(date) ? Math.max(0, date - Date.now()) : 250 * 2 ** (attempt - 1)
}

export async function uploadFile(path: string, file: File, headers: Record<string, string>) {
  const deadline = performance.now() + uploadBudgetMs
  let retryable: ApiError | undefined
  for (let attempt = 1; attempt <= uploadAttempts; attempt++) {
    const remaining = Math.floor(deadline - performance.now())
    if (remaining <= 0) break
    const signal = AbortSignal.timeout(remaining)
    try {
      const response = await fetch(path, {
        method: 'POST', body: file, cache: 'no-store', credentials: 'same-origin', redirect: 'error',
        headers, signal,
      })
      const payload = await response.json().catch(() => null)
      if (signal.aborted || performance.now() >= deadline) throw new ApiError(0, 'NETWORK')
      if (response.ok) {
        if (typeof payload?.data?.uploadId !== 'string') throw new ApiError(502, 'RESPONSE_UNREADABLE')
        return payload.data.uploadId as string
      }
      const problem = new ApiError(response.status, payload?.error?.code ?? 'REQUEST_FAILED', payload?.error?.field ?? null)
      if (response.status !== 503 || problem.code !== 'RETRYABLE') throw problem
      retryable = problem
      const delay = retryDelay(response.headers.get('Retry-After'), attempt)
      if (attempt === uploadAttempts || performance.now() + delay >= deadline) break
      await new Promise(resolve => setTimeout(resolve, delay))
    } catch (failure) {
      if (signal.aborted && retryable) throw retryable
      throw failure
    }
  }
  throw retryable ?? new ApiError(0, 'NETWORK')
}
