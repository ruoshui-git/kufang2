import { onScopeDispose, readonly, ref, shallowRef, type InjectionKey } from 'vue'
import type { ScanMatch } from './wire'

export type ScanSession = {
  valid: () => boolean
  finish: () => void
  cancel: (message: string) => void
  apply: (match: ScanMatch, signal: AbortSignal) => boolean | Promise<boolean>
  needsSelection?: (match: ScanMatch) => boolean
}

export type EditorNavigate = (url: string, replace?: boolean) => void

export function useEditorAsync() {
  const locked = ref(false)
  const pending = ref(0)
  const blocking = ref(0)
  const overlayTarget = shallowRef<HTMLElement | null>(null)
  const notice = ref('')
  const navigation = shallowRef<{ url: string; replace: boolean }>()
  const navigationRetry = ref(false)
  const optional = new Set<() => void>()
  let navigationTimer: number | undefined
  let overlayObserver: MutationObserver | undefined

  function hasOpenOverlay() {
    return Boolean(overlayTarget.value?.querySelector('[data-slot="content"][data-state="open"]'))
  }

  function bind(check: () => string | undefined = () => undefined, options: {
    abort?: () => void; cancelOnWrite?: string
  } = {}) {
    if (locked.value) return
    pending.value++
    if (!options.cancelOnWrite) blocking.value++
    let finished = false
    function finish() {
      if (finished) return
      finished = true
      optional.delete(cancelOptional)
      pending.value--
      if (!options.cancelOnWrite) blocking.value--
    }
    function valid() {
      if (finished || locked.value) return false
      const message = check()
      if (message) notice.value = message
      return !message
    }
    function cancel(message?: string) {
      if (finished) return
      if (message) notice.value = message
      options.abort?.()
      finish()
    }
    function cancelOptional() {
      cancel(options.cancelOnWrite)
    }
    if (options.cancelOnWrite) optional.add(cancelOptional)
    return { valid, finish, cancel }
  }

  function navigate() {
    const target = navigation.value
    if (!target) return
    const portal = overlayTarget.value
    if (target.replace && portal && hasOpenOverlay()) {
      if (!overlayObserver) {
        overlayObserver = new MutationObserver(navigate)
        overlayObserver.observe(portal, { subtree: true, childList: true, attributes: true, attributeFilter: ['data-state'] })
      }
      return
    }
    overlayObserver?.disconnect()
    overlayObserver = undefined
    navigationRetry.value = false
    window.clearTimeout(navigationTimer)
    navigationTimer = window.setTimeout(() => { navigationRetry.value = true }, 1200)
    if (target.replace) window.location.replace(target.url)
    else window.location.assign(target.url)
  }

  async function run(action: (navigate: EditorNavigate) => Promise<void>) {
    if (locked.value || blocking.value) return
    for (const cancel of optional) cancel()
    locked.value = true
    try {
      await action((url, replace = false) => {
        navigation.value = { url, replace }
        navigate()
      })
    } finally {
      if (!navigation.value) locked.value = false
    }
  }

  onScopeDispose(() => {
    overlayObserver?.disconnect()
    window.clearTimeout(navigationTimer)
  })
  return { locked: readonly(locked), pending: readonly(pending), blocking: readonly(blocking), overlayTarget, notice,
    navigationRetry: readonly(navigationRetry), retryNavigation: navigate, hasOpenOverlay, bind, run }
}

export type EditorAsync = ReturnType<typeof useEditorAsync>
export const draftEditorKey: InjectionKey<EditorAsync> = Symbol('draft editor')
