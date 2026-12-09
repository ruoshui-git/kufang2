import type { Session } from '../../wire'

const positionsKey = 'kufang.stock.positions'
const restoreKey = 'kufang.stock.traversal'

export type StockPosition = {
  salt: string
  focus: string | null
  pages: number
  left: number
  top: number
  pageTop: number
}

let returning = false

function stockPage() {
  return location.pathname === '/browse/stock' && new URLSearchParams(location.search).get('profile') === 'operator'
}

export function noteStockTraversal() {
  if (stockPage()) sessionStorage.setItem(restoreKey, 'yes')
}

export function collectStockTraversal(backForward: boolean) {
  returning = stockPage() && (backForward || sessionStorage.getItem(restoreKey) === 'yes')
  sessionStorage.removeItem(restoreKey)
}

export function clearStockPositions() {
  sessionStorage.removeItem(positionsKey)
  sessionStorage.removeItem(restoreKey)
}

function positions(): Record<string, StockPosition> {
  try {
    return (JSON.parse(sessionStorage.getItem(positionsKey) ?? '{}') ?? {}) as Record<string, StockPosition>
  } catch {
    return {}
  }
}

export function takeStockPosition(key: string) {
  if (!returning) return
  returning = false
  return positions()[key]
}

export function saveStockPosition(key: string, position: StockPosition) {
  // Inertia owns history.state, including its scroll updates. Keep this bounded
  // UI state in the tab, keyed by the session and a hash of the browse URL.
  const current = positions()
  delete current[key]
  current[key] = position
  sessionStorage.setItem(positionsKey, JSON.stringify(Object.fromEntries(Object.entries(current).slice(-12))))
}

// Only geometry and salted proofs survive navigation. Resolve a focus target
// against the rows of the new authorized read, never against a saved row.
export async function stockPositionProof(session: Session, salt: string, target = '') {
  const bytes = new TextEncoder().encode(JSON.stringify([salt, session.accountId, session.expiresAt, target]))
  const digest = await crypto.subtle.digest('SHA-256', bytes)
  return Array.from(new Uint8Array(digest), byte => byte.toString(16).padStart(2, '0')).join('')
}
