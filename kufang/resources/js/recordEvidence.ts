import { ApiError } from './api'
import { csrfToken, requireLogin } from './privacy'
import type { Session } from './wire'

export async function stagedImage(file: File, session: Session, key: string) {
  const csrf = csrfToken(session)
  if (!csrf) {
    requireLogin()
    throw new ApiError(401, 'UNAUTHENTICATED')
  }
  if (file.type !== 'image/jpeg' && file.type !== 'image/png') throw new ApiError(415, 'UNSUPPORTED_MEDIA')
  if (file.size > 16 * 1024 * 1024) throw new ApiError(413, 'LIMIT')
  const digest = Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', await file.arrayBuffer())))
    .map(byte => byte.toString(16).padStart(2, '0')).join('')
  const response = await fetch('/api/v1/uploads', {
    method: 'POST', body: file, cache: 'no-store', credentials: 'same-origin', redirect: 'error',
    headers: { 'Content-Type': file.type, 'X-Content-Sha256': digest, 'X-CSRF-Token': csrf,
      'Idempotency-Key': key, Accept: 'application/json' },
  })
  const payload = await response.json().catch(() => null)
  if (!response.ok) throw new ApiError(response.status, payload?.error?.code ?? 'REQUEST_FAILED', payload?.error?.field ?? null)
  if (typeof payload?.data?.uploadId !== 'string') throw new ApiError(502, 'RESPONSE_UNREADABLE')
  return { uploadId: payload.data.uploadId as string, filename: file.name }
}
