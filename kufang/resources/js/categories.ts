import { onBeforeUnmount, ref } from 'vue'
import { ApiError, api } from './api'
import { requireLogin } from './privacy'
import { reportPath, type ReportQuery } from './reportBrowse'
import type { Category, OperatorCategory, PageRows } from './wire'

export const uncategorized = 'uncategorized'
export const topCategory = 'root'

export function categoryFilter(query: ReportQuery): string[] {
  return [
    ...(Array.isArray(query.categoryIds) ? query.categoryIds : []),
    ...(query.uncategorized === true ? [uncategorized] : []),
  ]
}

export function categoryCriteria(selection: string[]): ReportQuery {
  const ids = selection.filter(id => id !== uncategorized)
  return { categoryIds: ids.length ? ids : null, uncategorized: selection.includes(uncategorized) || null }
}

export function categoryForest(rows: Category[]) {
  const byId = new Map(rows.map(row => [row.id, row]))
  function ancestors(id: string) {
    const parents: Category[] = []
    let parent = byId.get(id)?.parentId
    while (parent && byId.has(parent)) {
      const row = byId.get(parent)!
      parents.push(row)
      parent = row.parentId
    }
    return parents
  }
  function path(id: string): string {
    if (id === uncategorized) return '未分类'
    if (id === topCategory) return '顶级'
    const row = byId.get(id)
    return row ? [...ancestors(id).reverse(), row].map(entry => entry.label).join(' › ') : '分类'
  }
  function roots(ids: string[]) {
    const chosen = new Set(ids)
    return [...chosen].filter(id => !ancestors(id).some(parent => chosen.has(parent.id)))
  }
  return { path, ancestors, roots }
}

export function useCategories() {
  const rows = ref<OperatorCategory[]>([])
  const status = ref<'idle' | 'loading' | 'ready' | 'denied' | 'error'>('idle')
  let request: AbortController | undefined

  async function load(refresh = false) {
    if (!refresh && (status.value === 'loading' || status.value === 'ready')) return
    request?.abort()
    const { signal } = (request = new AbortController())
    status.value = 'loading'
    try {
      const entries = new Map<string, OperatorCategory>()
      let cursor: string | null = null
      do {
        const page: PageRows<OperatorCategory> = await api(reportPath('/operator/catalog/categories', { cursor, limit: 100 }), { signal })
        if (signal.aborted) return
        for (const row of page.rows) entries.set(row.id, row)
        cursor = page.nextCursor
      } while (cursor)
      rows.value = [...entries.values()]
      status.value = 'ready'
    } catch (error) {
      if (signal.aborted) return
      rows.value = []
      if (error instanceof ApiError && error.status === 401) requireLogin()
      status.value = error instanceof ApiError && [403, 404].includes(error.status) ? 'denied' : 'error'
    }
  }
  onBeforeUnmount(() => request?.abort())
  return { rows, status, load }
}

export type CategorySource = ReturnType<typeof useCategories>
