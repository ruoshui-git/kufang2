import { ApiError } from './api'
import { csrfToken, requireLogin } from './privacy'
import { uploadFile } from './upload'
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
  const uploadId = await uploadFile('/api/v1/uploads', file, {
    'Content-Type': file.type, 'X-Content-Sha256': digest, 'X-CSRF-Token': csrf,
    'Idempotency-Key': key, Accept: 'application/json',
  })
  return { uploadId, filename: file.name }
}
