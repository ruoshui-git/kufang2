import { nextTick, ref, useTemplateRef } from 'vue'
import { csrfToken, refreshScope, requireLogin } from './privacy'
import type { Session } from './wire'

export class ApiError extends Error {
  constructor(
    readonly status: number,
    readonly code: string,
    readonly field: string | null = null,
    readonly retryAfter: string | null = null,
  ) {
    super(code)
  }
}

export async function api<T>(
  path: string,
  { method = 'GET', body, csrf, key }: {
    method?: 'GET' | 'POST' | 'DELETE'
    body?: string
    csrf?: string
    key?: string
  } = {},
): Promise<T> {
  const headers = new Headers({ Accept: 'application/json' })
  if (body !== undefined) headers.set('Content-Type', 'application/json')
  if (csrf) headers.set('X-CSRF-Token', csrf)
  if (key) headers.set('Idempotency-Key', key)

  const response = await fetch(`/api/v1${path}`, {
    method,
    headers,
    body,
    credentials: 'same-origin',
    cache: 'no-store',
    redirect: 'error',
  })
  const payload = await response.json().catch(() => null)
  if (!response.ok) {
    throw new ApiError(
      response.status,
      payload?.error?.code ?? 'REQUEST_FAILED',
      payload?.error?.field ?? null,
      response.headers.get('Retry-After'),
    )
  }
  if (!payload || !Object.hasOwn(payload, 'data')) {
    throw new ApiError(502, 'RESPONSE_UNREADABLE')
  }
  return payload.data
}

const messages: Record<string, string> = {
  INVALID_FIELD: 'Check the highlighted field and try again.',
  INVALID_TIME: 'Enter an allowed date and time.',
  UNREPRESENTABLE_QTY: 'Enter a quantity supported by the base unit.',
  ALLOCATION_MISMATCH: 'Check that the quantities agree with the allocations.',
  STALE_VERSION: 'This record changed. Reload it before submitting again.',
  REVIEW_REQUIRED: 'This review is out of date. Review the latest record before submitting again.',
  APPROVAL_REQUIRED: 'This change requires a separate approval.',
  LOAN_REMAINDER: 'The quantity exceeds the amount still on loan.',
  LOAN_CHRONOLOGY: 'The settlement date is outside the allowed loan period.',
  FORBIDDEN: 'Your account does not have permission for this action.',
  RETRYABLE: 'The server could not complete the request. Try submitting the same values again.',
  NETWORK: 'The request outcome is unknown. Try submitting the same values again.',
  UNAUTHENTICATED: 'The username or password is incorrect.',
  THROTTLED: 'Too many sign-in attempts.',
}

export function errorMessage(error: ApiError, labels: Record<string, string> = {}) {
  const field = error.field && (labels[error.field] ?? error.field)
  let message = messages[error.code]
  if (error.code === 'INVALID_FIELD' && !field) message = 'Check the submitted values and try again.'
  if (error.code === 'THROTTLED' && error.retryAfter && /^\d+$/.test(error.retryAfter)) {
    message += ` Try again in ${error.retryAfter} seconds.`
  }
  return [field, message ?? `The request failed (${error.code}).`].filter(Boolean).join('. ')
}

export function useCommand(session: () => Session) {
  const busy = ref(false)
  const error = ref<ApiError>()
  const errorSummary = useTemplateRef<HTMLElement>('errorSummary')
  const attempts = new Map<string, string>()

  async function submit<T>(path: string, input: object): Promise<T | undefined> {
    if (busy.value) return
    const csrf = csrfToken(session())
    if (!csrf) {
      requireLogin()
      return
    }

    const body = JSON.stringify(input)
    const attempt = `${path}\n${body}`
    const key = attempts.get(attempt) ?? crypto.randomUUID()
    attempts.set(attempt, key)
    busy.value = true
    error.value = undefined
    try {
      const data = await api<T>(path, { method: 'POST', body, csrf, key })
      attempts.delete(attempt)
      return data
    } catch (failure) {
      const problem = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
      if (problem.status >= 400 && problem.status < 500) attempts.delete(attempt)
      if (problem.status === 401 || problem.code === 'CSRF') {
        requireLogin()
      } else if (problem.status === 404 || problem.code === 'FORBIDDEN') {
        // The session can survive grant replacement. Re-read the page under current scope.
        refreshScope(problem.code === 'FORBIDDEN')
      } else {
        error.value = problem
        await nextTick()
        errorSummary.value?.focus()
      }
    } finally {
      busy.value = false
    }
  }

  return { busy, error, submit }
}
