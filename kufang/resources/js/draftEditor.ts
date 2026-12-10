import { computed, onMounted, onScopeDispose, provide, ref, shallowRef } from 'vue'
import { ApiError, api } from './api'
import { csrfToken, requireLogin } from './privacy'
import { draftRecoveryKey, recoverDraft, storeDraftRecovery } from './draftRecovery'
import { draftEditorKey, useEditorAsync, type EditorNavigate } from './editorAsync'
import type { ApprovalDraftReview, CountDraftReview, Draft, DraftInitial, DraftInput, NewDraftLot, Posted, Session } from './wire'

type Attempt = { path: string; method: 'POST' | 'PUT'; key: string; body: string }
type BufferOptions = { valid?: boolean; local?: unknown; newLots?: NewDraftLot[] }
type Recovery = { id: string; input: DraftInput; baseVersion: number; local?: unknown; attempt?: Attempt }
const copy = <T>(value: T): T => JSON.parse(JSON.stringify(value))
const canonical = (value: unknown) => JSON.stringify(value, (_key, part: unknown) => {
  if (!part || Array.isArray(part) || typeof part !== 'object') return part
  return Object.fromEntries(Object.entries(part)
    .filter(([, entry]) => entry !== null)
    .sort(([a], [b]) => a.localeCompare(b)))
})
const equal = (a: unknown, b: unknown) => canonical(a) === canonical(b)

export function useDraftEditor(options: {
  session: Session | (() => Session); initial?: DraftInitial; saved?: Draft; autosaveDelay?: number
  recoverySource?: string
  onSaved?: (draft: Draft) => Promise<void | boolean>
}) {
  const start = (options.saved ?? options.initial)!
  const session = () => typeof options.session === 'function' ? options.session() : options.session
  const id = ref(start.id)
  const kind = start.kind
  const path = () => `/drafts/${id.value}`
  const key = () => draftRecoveryKey(session().accountId, kind, id.value)
  const source = 'originalId' in start.input ? start.input.originalId : options.recoverySource
  const openKey = () => draftRecoveryKey(session().accountId, kind, source ? `new.${source}` : 'new')
  const editor = useEditorAsync()
  provide(draftEditorKey, editor)
  const saved = shallowRef(options.saved)
  const input = shallowRef(copy(start.input))
  const local = shallowRef<unknown>()
  const recovery = shallowRef<Recovery>()
  const conflict = shallowRef<Draft>()
  const error = shallowRef<ApiError>()
  const unavailable = ref(false)
  const ready = ref(false)
  const valid = ref(false)
  const dirty = ref(false)
  const hasSaveToRetry = ref(false)
  const reviewed = ref<number>()
  let timer: number | undefined
  let attempt: Attempt | undefined
  let newLots: NewDraftLot[] = []
  const writes = new Map<string, string>()

  function clear() {
    storeDraftRecovery(key(), undefined)
    if (recoverDraft(openKey()) === id.value) storeDraftRecovery(openKey(), undefined)
    recovery.value = undefined
    attempt = undefined
    hasSaveToRetry.value = false
  }

  function store() {
    if (!saved.value) storeDraftRecovery(openKey(), id.value)
    storeDraftRecovery(key(), {
      id: id.value, input: input.value, baseVersion: saved.value?.version ?? 0, local: local.value, attempt,
    })
  }

  function accessFailure(problem: ApiError) {
    if (problem.status === 401 || problem.code === 'CSRF') {
      clear()
      requireLogin()
      return true
    }
    if (problem.status === 404) {
      clear()
      saved.value = undefined
      input.value = copy(start.input)
      local.value = undefined
      conflict.value = undefined
      unavailable.value = true
      window.clearTimeout(timer)
    }
    return false
  }

  async function current() {
    try {
      return await api<Draft>(path())
    } catch (failure) {
      const problem = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
      if (!accessFailure(problem)) error.value = problem
      return undefined
    }
  }

  onMounted(async () => {
    if (!saved.value) {
      const active = recoverDraft(openKey())
      if (typeof active === 'string' && /^[0-9a-f-]{36}$/.test(active) && recoverDraft(draftRecoveryKey(session().accountId, kind, active))) {
        id.value = active
        try {
          saved.value = await api<Draft>(path())
          input.value = copy(saved.value.input)
        } catch (failure) {
          if (!(failure instanceof ApiError && failure.status === 404)) {
            const problem = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
            if (!accessFailure(problem)) error.value = problem
            return
          }
          const candidate = recoverDraft(key()) as Recovery | null
          if (candidate?.baseVersion) {
            accessFailure(failure)
            return
          }
        }
      }
    }
    if (saved.value?.status === 'posted') clear()
    else {
      const stored = recoverDraft(key()) as Recovery | null
      if (stored?.id === id.value) recovery.value = stored
    }
    ready.value = true
  })

  function schedule() {
    window.clearTimeout(timer)
    if (!ready.value || !valid.value || !dirty.value || conflict.value || recovery.value || unavailable.value || hasSaveToRetry.value) return
    timer = window.setTimeout(() => {
      const openOverlay = editor.overlayTarget.value?.querySelector('[data-slot="content"][data-state="open"]')
      if (editor.blocking.value || editor.locked.value || openOverlay) {
        schedule()
        return
      }
      void save()
    }, options.autosaveDelay ?? 1000)
  }

  function update(next: DraftInput, settings: BufferOptions = {}) {
    if (editor.locked.value || saved.value?.status === 'posted' || unavailable.value) return
    input.value = copy(next)
    local.value = settings.local
    newLots = settings.newLots ?? []
    valid.value = settings.valid ?? true
    dirty.value = !saved.value || !equal(input.value, saved.value.input) || newLots.length > 0 || local.value !== undefined && !valid.value
    if (dirty.value || attempt) store()
    else if (!recovery.value) clear()
    schedule()
  }

  async function failure(errorValue: unknown) {
    const problem = errorValue instanceof ApiError ? errorValue : new ApiError(0, 'NETWORK')
    if (accessFailure(problem)) return
    error.value = problem
    if (problem.code === 'STALE_VERSION' || (problem.code === 'IDENTITY_CONFLICT' && !saved.value)) {
      store()
      conflict.value = await current()
      if (conflict.value?.status === 'posted') clear()
    }
  }

  async function persist(navigate?: EditorNavigate, next: DraftInput = input.value, lots: NewDraftLot[] = newLots, notify = true) {
    if (conflict.value || recovery.value || unavailable.value || saved.value?.status === 'posted') return false
    if (!saved.value && lots.length) {
      if (!await persist(undefined, next, [], false)) return false
      dirty.value = true
      storeDraftRecovery(openKey(), id.value)
      return persist(navigate, next, lots)
    }
    if (!attempt) {
      const previous = saved.value
      const body = previous
        ? { expectedVersion: previous.version, input: next, ...(lots.length ? { newLots: lots } : {}) }
        : { id: id.value, kind, input: next }
      attempt = { body: JSON.stringify(body), key: crypto.randomUUID(),
        path: previous ? path() + (lots.length ? '/receipt-lots' : '') : '/drafts',
        method: previous && !lots.length ? 'PUT' : 'POST' }
      input.value = copy(next)
      store()
    }
    const csrf = csrfToken(session())
    if (!csrf) {
      clear()
      requireLogin()
      return false
    }
    error.value = undefined
    try {
      const result = await api<Draft>(attempt.path, { method: attempt.method, body: attempt.body, key: attempt.key, csrf })
      const firstSave = !saved.value
      saved.value = { ...result, eventId: result.eventId ?? null }
      input.value = copy(result.input)
      local.value = undefined
      dirty.value = false
      reviewed.value = undefined
      clear()
      const navigationReady = notify ? await options.onSaved?.(saved.value) : undefined
      if (navigationReady !== false && (firstSave || lots.length)) navigate?.(path(), true)
      return true
    } catch (errorValue) {
      const problem = errorValue instanceof ApiError ? errorValue : new ApiError(0, 'NETWORK')
      if (problem.status >= 400 && problem.status < 500) attempt = undefined
      hasSaveToRetry.value = !!attempt
      store()
      await failure(problem)
      return false
    }
  }

  async function save() {
    window.clearTimeout(timer)
    if ((!valid.value || !dirty.value) && !attempt) return
    await editor.run(async navigate => { await persist(navigate) })
  }

  async function command<T>(suffix: string, extra: object = {}) {
    const savedVersion = saved.value?.version
    if (savedVersion === undefined || dirty.value || conflict.value || recovery.value || hasSaveToRetry.value || unavailable.value) return
    const csrf = csrfToken(session())
    if (!csrf) {
      clear()
      requireLogin()
      return
    }
    const body = JSON.stringify({ expectedVersion: savedVersion, ...extra })
    const tag = suffix + body
    const key = writes.get(tag) ?? crypto.randomUUID()
    writes.set(tag, key)
    error.value = undefined
    try {
      const result = await api<T>(path() + suffix, { method: 'POST', csrf, key, body })
      writes.delete(tag)
      return result
    } catch (errorValue) {
      const problem = errorValue instanceof ApiError ? errorValue : new ApiError(0, 'NETWORK')
      if (problem.status >= 400 && problem.status < 500) writes.delete(tag)
      await failure(problem)
    }
  }

  async function review(approvalId?: string) {
    window.clearTimeout(timer)
    let result: CountDraftReview | ApprovalDraftReview | undefined
    await editor.run(async () => {
      result = await command<CountDraftReview | ApprovalDraftReview>('/review', approvalId ? { approvalId } : {})
      if (result) reviewed.value = saved.value?.version
    })
    return result
  }

  async function confirm() {
    window.clearTimeout(timer)
    let result: Posted | undefined
    await editor.run(async navigate => {
      result = await command<Posted>('/confirm')
      if (result) {
        clear()
        navigate(`/events/${result.eventId}/print`)
      }
    })
    return result
  }

  async function reload() {
    window.clearTimeout(timer)
    await editor.run(async () => {
      const latest = conflict.value ?? (saved.value ? await current() : undefined)
      if (latest) saved.value = latest
      input.value = copy(saved.value?.input ?? start.input)
      local.value = undefined
      dirty.value = false
      error.value = undefined
      conflict.value = undefined
      clear()
    })
  }

  function reapply() {
    if (editor.locked.value || unavailable.value || conflict.value?.status === 'posted') return
    const candidate = recovery.value ?? { input: input.value, local: local.value }
    if (conflict.value) saved.value = conflict.value
    if ('attempt' in candidate && candidate.attempt) {
      attempt = candidate.attempt
      hasSaveToRetry.value = true
    }
    conflict.value = undefined
    recovery.value = undefined
    input.value = copy(candidate.input)
    local.value = candidate.local
    dirty.value = true
    valid.value = false
    error.value = undefined
    store()
  }

  onScopeDispose(() => window.clearTimeout(timer))
  return { id, kind, input, saved, dirty, error, recovery, conflict, unavailable, ready, local, editor, reviewed,
    hasSaveToRetry, canConfirm: computed(() => ready.value && saved.value?.status === 'draft' && !dirty.value && !conflict.value
      && !recovery.value && !hasSaveToRetry.value && !unavailable.value), update, persist, save, review, confirm, reload, reapply }
}
