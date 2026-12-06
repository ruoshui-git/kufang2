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
  { method = 'GET', body, csrf, key, signal, pushDevice }: {
    method?: 'GET' | 'POST' | 'PUT' | 'DELETE'
    body?: string
    csrf?: string
    key?: string
    signal?: AbortSignal
    pushDevice?: string
  } = {},
): Promise<T> {
  const headers = new Headers({ Accept: 'application/json' })
  if (body !== undefined) headers.set('Content-Type', 'application/json')
  if (csrf) headers.set('X-CSRF-Token', csrf)
  if (key) headers.set('Idempotency-Key', key)
  if (pushDevice) headers.set('X-Kufang-Push-Device', pushDevice)

  const response = await fetch(`/api/v1${path}`, {
    method, headers, body, signal,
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
  INVALID_FIELD: '请检查输入后重试。',
  INVALID_TIME: '请输入有效的日期和时间。',
  UNREPRESENTABLE_QTY: '数量超出单位允许的范围或精度。',
  ALLOCATION_MISMATCH: '请核对录入数量和分配数量。',
  STALE_VERSION: '记录已有变更，请重新加载后查看。',
  REVIEW_REQUIRED: '审核依据已有变更，请重新加载后复核。',
  APPROVAL_REQUIRED: '此操作需要另一位有权限的人员审批。',
  LOAN_REMAINDER: '数量超过尚未归还的数量。',
  LOAN_CHRONOLOGY: '结算时间超出允许的借用期间。',
  FORBIDDEN: '当前账号无权执行此操作。',
  NOT_FOUND: '找不到该记录，或当前账号无权查看。',
  RETRYABLE: '服务器暂时无法完成请求，请使用相同的内容重试。',
  NETWORK: '无法确认请求结果，请使用相同的内容重试。',
  UNAUTHENTICATED: '账号或密码不正确。',
  THROTTLED: '登录尝试过于频繁。',
  INSUFFICIENT_STOCK: '可用库存不足。',
  PLACE_INELIGIBLE: '所选库位不符合此操作的要求。',
  COUNT_BOUNDARY: '此操作跨越了已确认的盘点时间。',
  IDENTITY_CONFLICT: '该编码或名称已被使用。',
  REFERENCE_IN_USE: '此记录仍被使用，无法完成更改。',
  DEPENDENCY: '关联记录的状态不允许此操作。',
  ROOM_PHASE: '库房当前阶段不允许此操作。',
  FILE_REQUIRED: '缺少必需的附件。',
}

export function errorMessage(error: ApiError, labels: Record<string, string> = {}) {
  const field = error.field && labels[error.field]
  let message = Object.hasOwn(messages, error.code) ? messages[error.code] : '请求失败，请稍后重试。'
  if (error.code === 'THROTTLED' && error.retryAfter && /^\d+$/.test(error.retryAfter)) {
    message += `请在 ${error.retryAfter} 秒后重试。`
  }
  return field ? `${field} · ${message}` : message
}

export function handleAccessError(error: ApiError) {
  if (error.status === 401 || error.code === 'CSRF') {
    requireLogin()
    return true
  }
  if (error.status === 404 || error.code === 'FORBIDDEN') {
    refreshScope(error.code === 'FORBIDDEN')
    return true
  }
  return false
}

export function useCommand(session: () => Session) {
  const busy = ref(false)
  const error = ref<ApiError>()
  const errorSummary = useTemplateRef<HTMLElement>('errorSummary')
  const attempts = new Map<string, string>()

  async function showError(problem: ApiError) {
    error.value = problem
    await nextTick()
    errorSummary.value?.focus()
  }

  async function submit<T>(path: string, input: object, method: 'POST' | 'PUT' | 'DELETE' = 'POST'): Promise<T | undefined> {
    if (busy.value) return
    const csrf = csrfToken(session())
    if (!csrf) {
      requireLogin()
      return
    }

    const body = JSON.stringify(input)
    const attempt = `${method} ${path}\n${body}`
    const key = attempts.get(attempt) ?? crypto.randomUUID()
    attempts.set(attempt, key)
    busy.value = true
    error.value = undefined
    try {
      const data = await api<T>(path, { method, body, csrf, key })
      attempts.delete(attempt)
      return data
    } catch (failure) {
      const problem = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
      if (problem.status >= 400 && problem.status < 500) attempts.delete(attempt)
      if (!handleAccessError(problem)) await showError(problem)
    } finally {
      busy.value = false
    }
  }

  return { busy, error, showError, submit }
}
