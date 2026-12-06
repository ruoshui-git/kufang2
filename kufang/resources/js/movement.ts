import { siteZone } from './locale'
import type { Display, HoldingKey, HoldingRow, PageRows, PlaceOption, PlaceSummary } from './wire'

export type MovementKind = 'issue' | 'transfer' | 'damage' | 'repair'
export type DamageAction = 'repair' | 'loss' | 'dispose'
export type ArrivalUse = { deltaId: string; qty: string }
export type MovementAllocation = {
  lotId: string | null
  unitId: string | null
  qty: string
  damageFrom?: ArrivalUse[]
}
export type MovementLine = {
  itemId: string
  from: string
  to?: string
  condition?: HoldingKey['condition']
  entryUnit: string
  qty: string
  allocations: MovementAllocation[]
  confirmExpired?: boolean
}

export type MovementOptions = {
  places: (PlaceOption & PlaceSummary)[]
  display: Display
  conversions: Record<string, { entryUnit: string; factor: string }[]>
  unitScales: Record<string, number>
  lotExpiries: Record<string, string | null>
}

export type Arrival = {
  key: HoldingKey
  arrivalDeltaId: string
  arrivalEventId: string
  remaining: string
  baseUnit: string
}

export type MovementSourceRow = HoldingKey & {
  remaining: string
  baseUnit: string
  expiry: HoldingRow['expiry']
  itemName: string
  itemCode: string
  trace: string
  arrivalId?: string
}

export type DamageOptions = {
  places: MovementOptions['places']
  display: Display
  actions: Record<string, DamageAction[]>
  available: DamageAction[]
}

export const damageActions = { repair: '修复入库', loss: '登记盘亏', dispose: '登记处置' }
export const movementTitle = { issue: '出库', transfer: '调拨', damage: '登记损坏', repair: '修复入库', loss: '登记盘亏', dispose: '登记处置' }
export const approvalCommands = { dispose: '处置', stock_loss: '盘亏', count_confirm: '盘点调整', correction: '凭证更正' }
export type ApprovalSummary = {
  id: string
  command: keyof typeof approvalCommands
  basisDigest: string
  status: 'pending' | 'approved'
}
export type ApprovalPage = PageRows<ApprovalSummary>
export type ApprovalDetail = ApprovalSummary & { eventId: string | null }
export type ApprovalReviewData = {
  effectiveAt: string
  rows: { key: HoldingKey; delta: string; baseUnit: string; reason: string | null; damageFrom: ArrivalUse[] }[]
  totals: { baseUnit: string; increase: string; decrease: string; net: string; touched: string }[]
  display: Display
  reason: string | null
  canApprove: boolean
}
export type GoLiveStatus = {
  room: { id: string; codePath: string; label: string; revision: number; phase: 'live' | 'commissioning'; liveAt: string | null }
  hasOpening: boolean
  canGoLive: boolean
}

export function traceLabel(display: Display, value: Pick<HoldingKey, 'lotId' | 'unitId'>) {
  if (value.lotId) return display.lots[value.lotId] ?? '批次'
  if (value.unitId) return display.units[value.unitId] ?? '单件'
  return ''
}

const siteParts = new Intl.DateTimeFormat('sv-SE', {
  timeZone: siteZone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit',
  hourCycle: 'h23',
})

export function siteInput(instant: string) {
  return siteParts.format(new Date(instant)).replace(' ', 'T')
}

// Try the offsets on both sides of the civil day to handle DST. Require an
// explicit offset when the same local time occurs twice.
export function localInstants(value: string) {
  const local = value.length === 16 ? value + ':00' : value
  const timestamp = Date.parse(local + 'Z')
  if (!Number.isFinite(timestamp)) return []
  const matches = new Set<string>()
  for (const step of [-86400000, 86400000]) {
    const sample = timestamp + step
    const offset = Date.parse(siteInput(new Date(sample).toISOString()) + 'Z') - sample
    const candidate = new Date(timestamp - offset).toISOString()
    if (siteInput(candidate) === local) matches.add(candidate)
  }
  return [...matches].sort()
}
