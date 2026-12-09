import { onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import { api, ApiError, handleAccessError } from './api'
import { queryPath } from './admin'
import type { PageRows } from './wire'

export function usePrivatePages<Row>(path: string) {
  const rows = shallowRef<Row[]>([])
  const next = ref<string | null>(null)
  const busy = ref(false)
  const failed = ref(false)
  const request = new AbortController()

  async function load() {
    if (busy.value) return
    busy.value = true
    failed.value = false
    try {
      const page = await api<PageRows<Row>>(queryPath(path, { cursor: next.value }), { signal: request.signal })
      rows.value = [...rows.value, ...page.rows]
      next.value = page.nextCursor
    } catch (error) {
      if (request.signal.aborted) return
      if (error instanceof ApiError && [401, 403, 404].includes(error.status)) {
        rows.value = []
        next.value = null
        handleAccessError(error)
      } else {
        if (error instanceof ApiError && error.field === '/cursor') {
          rows.value = []
          next.value = null
        }
        failed.value = true
      }
    } finally {
      busy.value = false
    }
  }

  onMounted(load)
  onBeforeUnmount(() => request.abort())
  return { rows, next, busy, failed, load }
}
