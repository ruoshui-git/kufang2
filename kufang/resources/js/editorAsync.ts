import { onScopeDispose, readonly, ref, shallowRef } from 'vue'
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
  const notice = ref('')
  const navigation = shallowRef<{ url: string; replace: boolean }>()
  const navigationRetry = ref(false)
  const optional = new Set<() => void>()
  let navigationTimer: number | undefined

  function bind(check: () => string | undefined = () => undefined, abort?: () => void) {
    if (locked.value) return
    pending.value++
    if (!abort) blocking.value++
    let finished = false
    function finish() {
      if (finished) return
      finished = true
      optional.delete(cancelOptional)
      pending.value--
      if (!abort) blocking.value--
    }
    function valid() {
      if (finished || locked.value) return false
      const message = check()
      if (message) notice.value = message
      return !message
    }
    function cancel(message: string) {
      if (finished) return
      notice.value = message
      abort?.()
      finish()
    }
    function cancelOptional() {
      cancel('已取消活动或业务署名查找。')
    }
    if (abort) optional.add(cancelOptional)
    return { valid, finish, cancel }
  }

  function navigate() {
    const target = navigation.value
    if (!target) return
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

  onScopeDispose(() => window.clearTimeout(navigationTimer))
  return { locked: readonly(locked), pending: readonly(pending), blocking: readonly(blocking), notice,
    navigationRetry: readonly(navigationRetry), retryNavigation: navigate, bind, run }
}

export type EditorAsync = ReturnType<typeof useEditorAsync>
