import { ApiError, api } from '../../api'
import { reportPath, type ReportQuery, type ReportRow, type View } from '../../reportBrowse'
import type { HoldingKey } from '../../wire'

export const selectionLabels = {
  receipt: '入库', issue: '出库', transfer: '调拨', lend: '借出',
  repair: '修复', dispose: '报废', settle: '结算',
} as const

export type SelectionAction = keyof typeof selectionLabels
export type SelectionRowId = ReportRow['id']

export interface SelectionOption {
  itemId: string
  holdingKey: HoldingKey | null
  loanAllocationId: string | null
  damageDeltaId: string | null
  remaining: string | null
  baseUnit: string
  mode: 'direct' | 'approval'
}

export interface SelectionRow {
  rowId: string
  status: 'eligible' | 'unavailable'
  options: SelectionOption[]
}

export interface StageHandoff {
  kind: 'exact-entry' | 'editor'
  action: SelectionAction
  href: string
  options: SelectionOption[]
}

const stockActions = ['receipt', 'issue', 'transfer', 'lend'] as const

export function selectionActions(view: View, query?: ReportQuery): readonly SelectionAction[] {
  if (query?.asOf != null || query?.asOfDay != null) return []
  if (view === 'stock' && query?.stockless === true) return ['receipt']
  if (view === 'stock' || view === 'expiry') return stockActions
  if (view === 'damage') return ['repair', 'dispose']
  if (view === 'loans') return ['settle']
  return []
}

export function encodeSelectionId(id: SelectionRowId) {
  // Stock tuples contain only ASCII UUIDs and null; document IDs are already comma-free.
  return typeof id === 'string' ? id : btoa(JSON.stringify(id)).replaceAll('+', '-').replaceAll('/', '_').replace(/=+$/, '')
}

const endpoint = '/operator/eligible-selection'
const queryBytes = 6 * 1024
const rowLimit = 50

export function selectionPaths(view: View, action: SelectionAction, query: ReportQuery, ids: string[]) {
  const filters = { ...query }
  delete filters.cursor
  delete filters.limit
  const path = (rowIds: string[]) => reportPath(endpoint, { ...filters, view, action, rowIds })
  // reportPath percent-encodes the whole comma-separated value, so this substring is ASCII.
  const fits = (url: string) => url.length - endpoint.length - 1 <= queryBytes
  const paths: string[] = []
  let batch: string[] = []
  for (const id of new Set(ids)) {
    if (batch.length === rowLimit || (batch.length && !fits(path([...batch, id])))) {
      paths.push(path(batch))
      batch = []
    }
    batch.push(id)
    if (batch.length === 1 && !fits(path(batch))) throw new ApiError(413, 'LIMIT')
  }
  if (batch.length) paths.push(path(batch))
  return paths
}

export async function preflightSelection(view: View, action: SelectionAction, query: ReportQuery, ids: string[], signal: AbortSignal) {
  const expected = new Set(ids)
  const rows = new Map<string, SelectionRow>()
  for (const path of selectionPaths(view, action, query, ids)) {
    signal.throwIfAborted()
    const result = await api<{ rows: SelectionRow[] }>(path, { signal })
    for (const row of result.rows) {
      if (!expected.has(row.rowId) || rows.has(row.rowId) || (row.status === 'eligible') !== (row.options.length > 0)) {
        throw new ApiError(502, 'RESPONSE_UNREADABLE')
      }
      rows.set(row.rowId, row)
    }
  }
  if (rows.size !== expected.size) throw new ApiError(502, 'RESPONSE_UNREADABLE')
  return rows
}

const editorRoutes = {
  receipt: '/movements/new/receipt', issue: '/movements/new/issue', transfer: '/movements/new/transfer',
  lend: '/loans/new', settle: '/settlements/new', repair: '/movements/new/damage', dispose: '/movements/new/damage',
}

export function stageHandoff(action: SelectionAction, rows: Iterable<SelectionRow>): StageHandoff {
  const options = new Map<string, SelectionOption>()
  for (const row of rows) {
    for (const option of row.options) {
      const key = option.holdingKey
      const identity = option.loanAllocationId ?? option.damageDeltaId ??
        (key ? JSON.stringify([key.placeId, key.itemId, key.condition, key.lotId, key.unitId]) : option.itemId)
      options.set(identity, option)
    }
  }
  const selected = [...options.values()]
  const href = editorRoutes[action]
  if (action === 'repair' || action === 'dispose') {
    // The native starter re-reads each arrival, and accepts at most 100 IDs.
    const arrivals = selected.flatMap(option => option.damageDeltaId ?? [])
    if (arrivals.length > 0 && arrivals.length <= 100 && arrivals.length === selected.length) {
      return { kind: 'exact-entry', action, href: reportPath(href, { action, arrival: arrivals }), options: selected }
    }
    return { kind: 'editor', action, href: reportPath(href, { action }), options: selected }
  }
  return { kind: 'editor', action, href, options: selected }
}
