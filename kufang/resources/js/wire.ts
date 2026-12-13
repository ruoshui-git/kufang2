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
  source?: string | null
  receiptPurpose?: string | null
  donorId?: string | null
  declared?: { amount: string; currency: string } | null
  evidence?: { uploadId: string; filename: string; required: boolean }[]
  lines: (Line & { to: string })[]
}
export type IssueInput = At & {
  purpose: 'distribution' | 'dispose' | 'loss'
  lines: (Line & Pick<HoldingKey, 'condition'> & { from: string; confirmExpired?: boolean })[]
}
type Transfer = At & {
  lines: (Line & Pick<HoldingKey, 'condition'> & { from: string; to: string })[]
}

export type ConditionMoveInput = At & { lines: (Line & { from: string; to: string })[] }
export type CheckoutInput = At & {
  memberId: string
  dueOn: string | null
  lines: (Line & { from: string; loanAllocationIds: string[] })[]
}
export type SettlementInput = At & {
  lines: (Pick<HoldingKey, 'lotId' | 'unitId'> & {
    loanAllocationId: string; memberId: string; qty: string; outcome: 'returned' | 'damaged' | 'lost'; to: string | null
  })[]
}
export type CountDraftInput = {
  placeIds: string[]
  observedAt: string | null
  observations: { key: HoldingKey; qty: string; reason?: string | null; damageFrom?: DamageUse[] }[]
}
export type CorrectionInput = {
  originalId: string
  correction: At & {
    reason: string
    mode: 'reverse' | 'adjust' | 'provenance'
    adjustments?: { key: HoldingKey; delta: string; damageFrom?: DamageUse[] }[]
  }
}

type DraftInputByKind = {
  receipt: Receipt; issue: IssueInput; transfer: Transfer; damage: ConditionMoveInput; repair: ConditionMoveInput
  checkout: CheckoutInput; settlement: SettlementInput; count: CountDraftInput; correction: CorrectionInput
}
export type DraftKind = keyof DraftInputByKind
export type DraftInput = DraftInputByKind[DraftKind]
export type DraftInitial = { [Kind in DraftKind]: { id: string; kind: Kind; input: DraftInputByKind[Kind] } }[DraftKind]
export type Draft = {
  id: string
  version: number
  status: 'draft' | 'posted'
  eventId: string | null
} & DraftInitial

export type DraftInfo = Pick<Draft, 'id' | 'kind' | 'version' | 'status' | 'eventId'> & { lastSavedAt: string }
export type CountDraftReview = { countId: string; reviewDigest: string }
export type ApprovalDraftReview = { approvalId: string; basisDigest: string }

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
export type OperatorCategory = Category & { archived: boolean; itemCount: string }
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

export type DisplayPreference = {
  displayDensity: 'xcompact' | 'compact' | 'balanced' | 'spacious'
  textSize: 100 | 125 | 150 | 175 | 200
}
export type RecordState = 'draft' | 'posted' | 'cancelled' | 'corrected'
export type PrintDocument = {
  id: string; kind: 'event' | 'draft' | 'count'; type: string; title: string; state: RecordState
  stateLabel: string; version: number | null; reviewDigest: string | null; effectiveAt: string | null
  details: Record<string, string>; headings: string[]; rows: string[][]
}
export type EventSummary = Posted & { state: RecordState }
export type EventRecord = {
  posted: Posted; state: RecordState
  actorId: string; approverId: string | null; reason: string | null; note: string | null
  source: string | null; receiptPurpose: string | null; donorId: string | null
  declared: { amount: string; currency: string } | null
  attribution: Record<string, { id: string; label: string } | null>
  places: { id: string; path: string[] }[]
  lines: {
    itemId: string; itemName: string; entryQty: string; entryUnit: string; factor: string; baseQty: string; baseUnit: string
    purpose: string; expiryConfirmed: boolean
    allocations: {
      qty: string; lotId: string | null; lotCode: string | null; lotRevision: number | null; expiryFirst: string | null
      expiryLast: string | null; unitId: string | null; assetTag: string | null
      legs: (Pick<HoldingKey, 'placeId' | 'condition'> & { delta: string })[]
      loan: { allocationId: string; borrowerId: string; sourcePlaceId: string; outcome: string; checkoutId: string | null
        activity: { id: string; label: string } | null } | null
    }[]
  }[]
  links: { id: string; relation: string; actorId: string; effectiveAt: string; reason: string | null }[]
  attachments: { id: string; filename: string; digest: string; actorId: string | null; attachedAt: string | null; purpose: string }[]
  count: { observedAt: string; placeIds: string[]; rows: { key: HoldingKey; itemName: string; baseUnit: string
    baseline: string; observed: string | null; difference: string | null; reason: string | null }[] } | null
  opening: { roomId: string; before: { key: HoldingKey; qty: string }[]; target: { key: HoldingKey; qty: string }[]
    source: { planId: string; version: number; observations: { id: string; revision: number }[];
      evidence: { digest: string; filename: string }[] } | null } | null
  eligibleActions: CorrectionInput['correction']['mode'][]
  canAttachSignedCopy: boolean
}
