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
  for (let attempt = 1; ; attempt++) {
    const response = await fetch(path, {
      method: 'POST', body: file, cache: 'no-store', credentials: 'same-origin', redirect: 'error',
      headers,
    })
    const payload = await response.json().catch(() => null)
    if (response.ok) {
      if (typeof payload?.data?.uploadId !== 'string') throw new ApiError(502, 'RESPONSE_UNREADABLE')
      return payload.data.uploadId as string
    }
    const problem = new ApiError(response.status, payload?.error?.code ?? 'REQUEST_FAILED', payload?.error?.field ?? null)
    if (response.status !== 503 || problem.code !== 'RETRYABLE' || attempt === uploadAttempts) throw problem
    const delay = retryDelay(response.headers.get('Retry-After'), attempt)
    if (performance.now() + delay >= deadline) throw problem
    await new Promise(resolve => setTimeout(resolve, delay))
    if (performance.now() >= deadline) throw problem
  }
}
