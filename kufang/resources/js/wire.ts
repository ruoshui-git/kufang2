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

export type HoldingsData = PageRows<HoldingRow> & { display?: Display }
export type HoldingsFilter = Partial<Record<'placeId' | 'itemId' | 'lotId' | 'unitId'
  | 'condition' | 'expiry' | 'q' | 'asOf', string | null>>

type DamageUse = { deltaId: string; qty: string }
type Allocation = Pick<HoldingKey, 'lotId' | 'unitId'> & { qty: string; damageFrom?: DamageUse[] }
type Line = { itemId: string; entryUnit: string; qty: string; allocations: Allocation[] }
type At = OperationAttribution & { effectiveAt: string | null; note?: string | null; replacesCorrectionId?: string | null }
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
  retired?: boolean
  tracking: 'none' | 'lot' | 'serial'
  conversions: { entryUnit: string; factor: string }[]
}

export type PlaceOption = {
  id: string
  parentId: string | null
  code: string
  label: string
  codePath?: string
  selectable: boolean
}

export type PageRows<T> = { rows: T[]; nextCursor: string | null }
export type PlaceSummary = Pick<PlaceOption, 'id' | 'parentId' | 'code' | 'label'> & {
  codePath: string
  storable: boolean
  retired: boolean
}
export type PlaceKind = 'temple' | 'area' | 'room' | 'shelf'
export type AdminPlace = PlaceSummary & {
  kind: PlaceKind
  revision: number
  phase: 'commissioning' | 'live' | null
  barcodes: string[]
  printCode: string
}
export type PlaceScope = PlaceSummary & Pick<AdminPlace, 'kind'> & {
  manageable: boolean
  retirable: boolean
  active: boolean
}
export type Display = {
  items: Record<string, { name: string; code: string; baseUnit: string }>
  places: Record<string, PlaceSummary>
  lots: Record<string, string>
  units: Record<string, string>
}
export type Category = { id: string; parentId: string | null; label: string; version: number }
export type UnitCategory = { code: string; label: string }
export type CatalogUnit = UnitCategory & { categoryCode: string; scale: number }
export type CatalogOptions = { categories: Category[]; units: CatalogUnit[]; unitCategories: UnitCategory[] }
export type CatalogItem = ReceiptItem & {
  version: number
  aliases: string[]
  description: string
  category: string | null
  categoryId: string | null
  variant: string | null
  isSet: boolean
  compositionNote: string | null
  retired: boolean
  printCode: string
  barcodes: string[]
}
export type Account = { id: string; login: string; enabled: boolean }
export type Grant = { name: string; placeId: string | null; mode: 'direct' | 'approval' | 'deny' }
export type Member = { id: string; displayName: string; active: boolean; version: number }
export type AttributionRole = 'recorder' | 'handler' | 'witness'
export type Attribution = Member & { scopes: { placeId: string; role: AttributionRole }[] }
export type ActivityType = { id: string; label: string; position: number; active: boolean; version: number }
export type Activity = {
  id: string; typeId: string; label: string; startsOn: string | null; endsOn: string | null
  archived: boolean; placeIds: string[]; version: number
}
export type ScanType = 'item' | 'place' | 'lot' | 'unit'
export type ScanMatch = {
  type: ScanType; id: string; itemId: string | null; code: string; label: string; codePath: string | null
}
export type LotEvidence = {
  manufacturedOn: string | null; precision: 'day' | 'month' | 'range' | 'unknown'
  first: string | null; last: string | null; sourceNote: string | null
}
export type NewDraftLot = LotEvidence & { lineIndex: number; allocationIndex: number }
export type TransferInput = Extract<Draft, { kind: 'transfer' }>['input']

export type GeneratedLotGroup = { lineIndex: number; allocationIndex: number; lotId: string }

export type OperationAttribution = Partial<Record<'activityId' | 'recorderId' | 'handlerId' | 'witnessId', string | null>>
