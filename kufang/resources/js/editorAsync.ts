import { readonly, ref } from 'vue'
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
  const notice = ref('')

  function bind(check: () => string | undefined = () => undefined) {
    if (locked.value) return
    pending.value++
    let finished = false
    function finish() {
      if (finished) return
      finished = true
      pending.value--
    }
    function valid() {
      if (finished || locked.value) return false
      const message = check()
      if (message) notice.value = message
      return !message
    }
    return { valid, finish, cancel(message: string) {
      if (valid()) notice.value = message
      finish()
    } }
  }

  async function run(action: (navigate: EditorNavigate) => Promise<void>) {
    if (locked.value || pending.value) return
    locked.value = true
    let leaving = false
    try {
      await action((url, replace = false) => {
        if (replace) window.location.replace(url)
        else window.location.assign(url)
        leaving = true
      })
    } finally {
      // A full navigation keeps this document interactive until its replacement is ready.
      if (!leaving) locked.value = false
    }
  }

  return { locked: readonly(locked), pending: readonly(pending), notice, bind, run }
}

export type EditorAsync = ReturnType<typeof useEditorAsync>
