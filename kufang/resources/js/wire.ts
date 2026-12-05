export type Session = { accountId: string; expiresAt: string }
export type LoginResult = Session & { csrfToken: string }

export type HoldingKey = {
  placeId: string
  itemId: string
  condition: 'fit' | 'damaged'
  lotId: string | null
  unitId: string | null
}

export type HoldingRow = HoldingKey & {
  holdingId: string
  qty: string
  baseUnit: string
  itemCode: string
  itemName: string
  expiry: 'none' | 'valid' | 'expired' | 'uncertain' | 'unknown'
}

export type HoldingsData = { rows: HoldingRow[]; nextCursor: string | null }
export type HoldingsFilter = Partial<Record<'placeId' | 'itemId' | 'lotId' | 'unitId'
  | 'condition' | 'expiry' | 'q' | 'asOf', string | null>>

type DamageUse = { deltaId: string; qty: string }
type Allocation = Pick<HoldingKey, 'lotId' | 'unitId'> & { qty: string; damageFrom?: DamageUse[] }
type Line = { itemId: string; entryUnit: string; qty: string; allocations: Allocation[] }
type At = { effectiveAt: string | null; note?: string | null; replacesCorrectionId?: string | null }
type Receipt = At & {
  donorId?: string | null
  declared?: { amount: string; currency: string } | null
  evidence?: { uploadId: string; filename: string; required: boolean }[]
  lines: (Line & { to: string })[]
}
type Issue = At & {
  purpose: 'distribution' | 'dispose' | 'loss'
  lines: (Line & Pick<HoldingKey, 'condition'> & { from: string; confirmExpired?: boolean })[]
}
type Transfer = At & {
  lines: (Line & Pick<HoldingKey, 'condition'> & { from: string; to: string })[]
}

export type Draft = {
  id: string
  version: number
  status: 'draft' | 'posted'
  eventId: string | null
} & ({ kind: 'receipt'; input: Receipt } | { kind: 'transfer'; input: Transfer }
  | { kind: 'issue'; input: Issue })

export type Loan = {
  checkoutId: string
  memberId: string
  dueOn: string | null
  allocations: (Pick<HoldingKey, 'itemId' | 'lotId' | 'unitId'> & {
    id: string
    origin: string
    lent: string
    remaining: string
  })[]
}

export type Count = {
  id: string
  reviewDigest: string
  observedAt: string
  rows: { key: HoldingKey; baseline: string; observed: string | null; reason: string | null;
    damageFrom: DamageUse[] }[]
}

export type Posted = {
  eventId: string
  kind: string
  effectiveAt: string
  recordedAt: string
  businessDate: string
  lineCount: number
  placeIds: string[]
  originalId: string | null
  loanAllocationIds: string[]
  attachmentIds: string[]
  expiredLotIds: string[]
}

export type ReportData = {
  id: string
  status: 'queued' | 'ready' | 'failed'
  attachmentId: string | null
  manifest: { query: HoldingsFilter; asOf: string; rowCount: string; digest: string } | null
}

export type ReceiptInput = Extract<Draft, { kind: 'receipt' }>['input']
export type ReceiptLine = ReceiptInput['lines'][number]

export type ItemOption = {
  id: string
  code: string
  name: string
  baseUnit: string
  entryUnits: string[]
}

export type ReceiptItem = Pick<ItemOption, 'id' | 'code' | 'name' | 'baseUnit'> & {
  tracking: 'none' | 'lot' | 'serial'
  conversions: { entryUnit: string; factor: string }[]
}

export type PlaceOption = {
  id: string
  parentId: string | null
  code: string
  label: string
  selectable: boolean
}
