import type { Session } from '../../wire'

const historyKey = 'kufangStockPosition'
const restoreKey = 'kufangRestoreStockPosition'

export type StockPosition = {
  salt: string
  scope: string
  focus: string | null
  count: number
  left: number
  top: number
  pageTop: number
}

let initial: StockPosition | undefined

function stockPage() {
  return location.pathname === '/browse/stock' && new URLSearchParams(location.search).get('profile') === 'operator'
}

export function stockPosition(state: Record<string, unknown> | null): StockPosition | undefined {
  if (!stockPage()) return
  const value = state?.[historyKey] as StockPosition | undefined
  if (!value || typeof value.salt !== 'string' || typeof value.scope !== 'string'
    || (value.focus !== null && typeof value.focus !== 'string')) return
  if (![value.count, value.left, value.top, value.pageTop].every(number => Number.isFinite(number) && number >= 0)) return
  return value
}

export function collectStockPosition(backForward: boolean) {
  const state = window.history.state
  if (backForward || state?.[restoreKey] === true) initial = stockPosition(state)
  if (state?.[restoreKey] === true) window.history.replaceState(stateWithoutStockPosition(state), '')
}

export function takeStockPosition() {
  const position = initial
  initial = undefined
  return position
}

export function stateWithoutStockPosition(state: Record<string, unknown> | null) {
  const next = { ...state }
  delete next[historyKey]
  delete next[restoreKey]
  return next
}

export function saveStockPosition(position: StockPosition, restore = false) {
  if (!stockPage()) return
  const state = stateWithoutStockPosition(window.history.state)
  window.history.replaceState({ ...state, [historyKey]: position, ...(restore ? { [restoreKey]: true } : {}) }, '')
}

// Only geometry and salted proofs survive navigation. Resolve a focus target
// against the rows of the new authorized read, never against a saved row.
export async function stockPositionProof(session: Session, salt: string, target = '') {
  const bytes = new TextEncoder().encode(JSON.stringify([salt, session.accountId, session.expiresAt, target]))
  const digest = await crypto.subtle.digest('SHA-256', bytes)
  return Array.from(new Uint8Array(digest), byte => byte.toString(16).padStart(2, '0')).join('')
}
