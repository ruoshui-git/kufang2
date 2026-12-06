import { ApiError, errorMessage } from './api'
import { csrfToken, requireLogin } from './privacy'
import { stagedImage } from './recordEvidence'
import type { Session } from './wire'

export type MediaFile = {
  id: string
  role: 'gallery' | 'cover' | 'manual' | 'document' | 'evidence'
  filename: string
  mediaType: string
  canDetach: boolean
  previewUrl: string | null
  originalUrl: string
}

export type MediaScope = {
  placeId: string | null
  version: number
  cover: MediaFile | null
  gallery: MediaFile[]
  files: MediaFile[]
  retained: MediaFile[]
  canEdit: boolean
}
export type ItemMediaData = { itemId: string; scopes: MediaScope[] }
export type EventMediaData = { eventId: string; files: MediaFile[]; retained: MediaFile[]; canEdit: boolean }

export const mediaAccept = 'image/jpeg,image/png,application/pdf,text/plain,.pdf,.txt'

export function mediaProblem(problem: ApiError) {
  const descriptions: Record<string, string> = {
    FILE_PENDING: '正在生成预览，请稍后重试。',
    LIMIT: '文件超出大小限制。照片和 PDF 最大 16 MB，文本最大 1 MB。',
    UNSUPPORTED_MEDIA: '请选择 JPEG、PNG、PDF 或 UTF-8 文本文件。',
    IDENTITY_CONFLICT: '此处已有内容相同的附件。',
    FILE_REQUIRED: '附件已过期或无法读取，请重新上传。',
  }
  return descriptions[problem.code] ?? errorMessage(problem)
}

export async function stageMedia(file: File, session: Session, key: string) {
  if (file.type === 'image/jpeg' || file.type === 'image/png') {
    return { ...await stagedImage(file, session, key), role: 'gallery' }
  }
  const csrf = csrfToken(session)
  if (!csrf) {
    requireLogin()
    throw new ApiError(401, 'UNAUTHENTICATED')
  }
  const type = file.type || (file.name.toLowerCase().endsWith('.txt') ? 'text/plain' : '')
  if (type !== 'application/pdf' && type !== 'text/plain') throw new ApiError(415, 'UNSUPPORTED_MEDIA')
  if (file.size > (type === 'text/plain' ? 1 : 16) * 1024 * 1024) throw new ApiError(413, 'LIMIT')
  const hash = await crypto.subtle.digest('SHA-256', await file.arrayBuffer())
  const digest = Array.from(new Uint8Array(hash), byte => byte.toString(16).padStart(2, '0')).join('')
  const response = await fetch('/api/v1/media/uploads', {
    method: 'POST', body: file, credentials: 'same-origin', cache: 'no-store', redirect: 'error',
    headers: { 'Content-Type': type, 'X-Content-Sha256': digest, 'X-CSRF-Token': csrf,
      'Idempotency-Key': key, Accept: 'application/json' },
  })
  const payload = await response.json().catch(() => null)
  if (!response.ok) throw new ApiError(response.status, payload?.error?.code ?? 'REQUEST_FAILED', payload?.error?.field ?? null)
  if (typeof payload?.data?.uploadId !== 'string') throw new ApiError(502, 'RESPONSE_UNREADABLE')
  return { uploadId: payload.data.uploadId as string, filename: file.name, role: type === 'application/pdf' ? 'manual' : 'document' }
}
