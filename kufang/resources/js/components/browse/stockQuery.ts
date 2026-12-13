import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import { ApiError, api } from '../../api'
import { requireLogin } from '../../privacy'
import { periodViews, reportPath } from '../../reportBrowse'
import type { PeriodMode } from '../../reportPeriods'
import { lensQuery } from './lensRegistry'
import { columnsFor, stockColumns, stockFilterLabels, type GroupKey, type OperatorResult, type StockQuery } from './stockRegistry'

const stockPath = '/browse/stock'
const arrays = new Set(['placeIds', 'categoryIds', 'baseUnits', 'tracking', 'groupBy', 'searchFields', 'columns'])
const booleanKeys = new Set(['uncategorized', 'stockless', 'locationDetail', 'lotDetail', 'serialDetail'])
export const filterKeys = Object.keys(stockFilterLabels)
const inputKeys = [...filterKeys, 'q', 'searchFields', 'sort', 'direction', 'groupBy', 'columns', 'limit']

export function readStockQuery(search: string): StockQuery {
  const params = new URLSearchParams(search)
  const query: StockQuery = {}
  for (const key of inputKeys) {
    const value = params.get(key)
    if (!value) continue
    if (arrays.has(key)) query[key] = value.split(',')
    else if (booleanKeys.has(key)) query[key] = value === 'true'
    else query[key] = value
  }
  return query
}

export function groupsFor(query: StockQuery) {
  return columnsFor(query).flatMap(key => {
    const { group, label } = stockColumns[key]
    return group ? [{ value: group, label }] : []
  })
}

export function sortsFor(query: StockQuery) {
  return columnsFor(query).filter(key => stockColumns[key].sortable)
    .map(key => ({ value: key, label: stockColumns[key].label }))
}

export function cleanStockQuery(source: StockQuery): StockQuery {
  const query = Object.fromEntries(inputKeys.map(key => [key, source[key] ?? null])) as StockQuery
  if (!query.q) query.searchFields = null
  if (query.placeId && Array.isArray(query.placeIds) && query.placeIds.length) query.placeId = null
  if (query.lotId) query.lotDetail = true
  if (query.unitId) query.serialDetail = true
  if (query.stockless === true) {
    for (const key of ['stockStatus', 'locationDetail', 'lotDetail', 'serialDetail', 'lotId', 'unitId']) query[key] = null
  }
  if (query.stockStatus === 'all') query.stockStatus = null
  if (query.itemStatus === 'all') query.itemStatus = null
  for (const key of booleanKeys) if (query[key] === false) query[key] = null
  if (Array.isArray(query.groupBy)) {
    const allowed = groupsFor(query).map(option => option.value)
    query.groupBy = [...new Set(query.groupBy)].filter(key => allowed.includes(key)).slice(0, 2)
  }
  if (!sortsFor(query).some(option => option.value === query.sort)) {
    query.sort = null
    query.direction = null
  }
  if (query.sort === 'itemCode' && query.direction !== 'desc') {
    query.sort = null
    query.direction = null
  }
  // Drop columns bound to a grain that was just removed; visibility alone never changes grain.
  if (Array.isArray(query.columns)) {
    const allowed = columnsFor(query).flatMap(key => stockColumns[key].fields)
    query.columns = [...new Set(query.columns)].filter(key => allowed.includes(key))
  }
  return query
}

export function stockUrl(query: StockQuery) {
  return reportPath(stockPath, { profile: 'operator', ...query, cursor: null })
}

export const identity = (key: string | GroupKey | null) => JSON.stringify(key)

export function useOperatorBrowse(initial: () => OperatorResult, projection: () => string[], rememberPosition?: () => void, inherited?: () => boolean) {
  const view = initial().view
  const path = `/browse/${view}`
  function initialMode(): PeriodMode {
    if (!periodViews.includes(view) || view === 'reconciliation') return null
    const search = new URLSearchParams(location.search)
    if (search.get('periodMode') === 'explicit' || search.has('from') || search.has('through')) return 'explicit'
    return inherited?.() ? 'default' : null
  }
  const periodMode = ref<PeriodMode>(initialMode())
  function url(query: StockQuery, mode = periodMode.value) {
    if (view === 'stock') return stockUrl(query)
    const browserQuery: StockQuery = { ...query, profile: 'operator', cursor: null, periodMode: mode }
    if (mode === 'default') browserQuery.from = browserQuery.through = null
    return reportPath(path, browserQuery)
  }
  const fromPage = (page: OperatorResult): StockQuery => view === 'stock'
    ? cleanStockQuery(readStockQuery(window.location.search))
    : lensQuery(view, { ...page.query, limit: new URLSearchParams(location.search).get('limit') })
  const data = shallowRef<OperatorResult | null>(initial())
  const criteria = ref(fromPage(initial()))
  const appliedCriteria = shallowRef(criteria.value)
  const busy = ref(false)
  const moreBusy = ref(false)
  const failure = shallowRef<ApiError>()
  const moreFailure = shallowRef<ApiError>()
  const restarted = ref(false)
  const selected = ref(new Set<string>())
  const collapsed = ref(new Set<string>())
  const revision = ref(0)
  const historical = computed(() => Boolean(criteria.value.asOf || criteria.value.asOfDay))
  const focusKey = ref('')
  const pages = ref(1)
  let controller: AbortController | undefined

  function clearPrivate() {
    data.value = null
    selected.value = new Set()
    collapsed.value = new Set()
    focusKey.value = ''
    pages.value = 1
    revision.value++
  }

  watch(initial, next => {
    controller?.abort()
    clearPrivate()
    data.value = next
    periodMode.value = initialMode()
    criteria.value = fromPage(next)
    appliedCriteria.value = criteria.value
    failure.value = undefined
    moreFailure.value = undefined
    busy.value = moreBusy.value = restarted.value = false
  })

  async function request(append = false) {
    const previous = data.value
    const cursor = append ? previous?.nextCursor : undefined
    if (append && (!cursor || !previous || busy.value || moreBusy.value)) return
    controller?.abort()
    const current = new AbortController()
    const wanted = criteria.value
    controller = current
    busy.value = !append
    moreBusy.value = append
    failure.value = undefined
    moreFailure.value = undefined

    try {
      const query = append && previous
        ? { ...previous.query, profile: 'operator', limit: wanted.limit, cursor: cursor ?? null }
        : { ...wanted, profile: 'operator', columns: projection() }
      const next = await api<OperatorResult>(reportPath(path, query), { signal: current.signal })
      if (current.signal.aborted) return
      if (append && previous) {
        const rows = new Map(previous.rows.map(row => [identity(row.id), row]))
        for (const row of next.rows) rows.set(identity(row.id), row)
        const prefixes = new Map(previous.operator.prefixGroups.map(group => [identity(group.key), group]))
        for (const group of next.operator.prefixGroups) prefixes.set(identity(group.key), group)
        data.value = {
          ...next, rows: [...rows.values()],
          operator: { ...next.operator, prefixGroups: [...prefixes.values()] },
        }
        pages.value++
      } else {
        data.value = next
        appliedCriteria.value = wanted
        pages.value = 1
        const authorized = new Set(next.rows.map(row => identity(row.id)))
        selected.value = new Set([...selected.value].filter(id => authorized.has(id)))
        const prefixes = new Set(next.operator.prefixGroups.map(group => identity(group.key)))
        collapsed.value = new Set([...collapsed.value].filter(id => prefixes.has(id)))
      }
    } catch (error) {
      if (current.signal.aborted) return
      const problem = error instanceof ApiError ? error : new ApiError(0, 'NETWORK')
      if (problem.status === 401) {
        clearPrivate()
        requireLogin()
        return
      }
      if (append && problem.status === 422 && problem.field === '/cursor') {
        clearPrivate()
        restarted.value = true
        await request()
        return
      }
      if (append && ![403, 404].includes(problem.status)) {
        moreFailure.value = problem
        return
      }
      if ([403, 404].includes(problem.status)) clearPrivate()
      failure.value = problem
    } finally {
      if (current === controller) busy.value = moreBusy.value = false
    }
  }

  function apply(source: StockQuery, history: 'push' | 'replace' | 'keep' = 'push', periodEdited = false) {
    const previous = criteria.value
    const next = view === 'stock' ? cleanStockQuery(source) : lensQuery(view, source)
    const dated = periodViews.includes(view) && view !== 'reconciliation'
    const historicalNext = Boolean(next.asOf || next.asOfDay)
    if (periodMode.value === 'default' && historicalNext && !periodEdited) {
      next.from = next.through = null
    }
    const changedPeriod = periodEdited || previous.from !== next.from || previous.through !== next.through
    const nextMode = dated && changedPeriod ? 'explicit' : periodMode.value
    if (url(previous) === url(next, nextMode)) return
    if (history === 'push') rememberPosition?.()
    if (grainChanged(previous, next)) {
      selected.value = new Set()
      focusKey.value = ''
    }
    if (historical.value !== Boolean(next.asOf || next.asOfDay)) selected.value = new Set()
    if (previous.layout !== next.layout) {
      selected.value = new Set()
      focusKey.value = ''
    }
    if (url({ groupBy: previous.groupBy }) !== url({ groupBy: next.groupBy })) collapsed.value = new Set()
    periodMode.value = nextMode
    criteria.value = next
    restarted.value = false
    if (history === 'push') window.history.pushState(window.history.state, '', url(next))
    if (history === 'replace') window.history.replaceState(window.history.state, '', url(next))
    void request()
  }

  onBeforeUnmount(() => controller?.abort())
  return { data, criteria, appliedCriteria, busy, moreBusy, failure, moreFailure, restarted, selected, collapsed, revision, historical, focusKey, pages, request, apply, periodMode }
}

function grainChanged(first: StockQuery, second: StockQuery) {
  return ['locationDetail', 'lotDetail', 'serialDetail', 'stockless'].some(key => first[key] !== second[key])
}
