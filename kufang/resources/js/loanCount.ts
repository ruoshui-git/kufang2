import { onScopeDispose, ref, shallowRef, watch } from 'vue'
import { queryPath } from './admin'
import { ApiError, api, errorMessage, handleAccessError } from './api'
import type { EditorAsync } from './editorAsync'
import type { PageRows } from './wire'
import type { useDraftEditor } from './draftEditor'
import { siteInput, localInstants } from './movement'
import type { HoldingKey, HoldingRow, PlaceOption, PlaceSummary } from './wire'

export type LoanCountWorkflow = ReturnType<typeof useDraftEditor>
export type LoanCountOptions = { places: (PlaceOption & PlaceSummary)[] }
export type LoanStatus = 'outstanding' | 'settled'
export const loanStatuses = { outstanding: '待结算', settled: '已结算', all: '全部' } as const
export type LoanStatusFilter = keyof typeof loanStatuses
type Activity = { id: string; label: string }

export type LoanSummary = {
  checkoutId: string; memberId: string; activity: Activity | null; dueOn: string | null; status: LoanStatus
}
export type LoanFilters = { members: Record<string, string>; activities: Record<string, string>; places: PlaceSummary[] }
export type LoanContext = {
  memberName: string; activity: Activity | null; effectiveAt: string; settlements: { eventId: string; effectiveAt: string }[]
}

export type LoanAllocationOption = {
  id: string; checkoutId: string | null; memberId: string; memberName: string; activity: Activity | null;
  itemId: string; itemName: string; itemCode: string; baseUnit: string; origin: PlaceSummary;
  lotId: string | null; lotCode: string | null; unitId: string | null; assetTag: string | null;
  remaining: string; eligible: boolean
}

export type EditorHolding = HoldingRow & { lotCode: string | null; assetTag: string | null }
export type CountContext = {
  places: PlaceSummary[]; binding: { id: string; version: number; current: boolean } | null; approvalId: string | null;
  eventId: string | null; explicitBackdate: boolean; differences: (string | null)[]; serialChanges: ('found' | 'missing' | null)[];
  summaries: { baseUnit: string; increases: string; decreases: string; net: string; touched: string }[];
  unchanged: number; blank: number
}

export const settlementOutcomes = { returned: '完好归还', damaged: '损坏归还', lost: '遗失' } as const

export function holdingKey({ placeId, itemId, condition, lotId, unitId }: HoldingKey): HoldingKey {
  return { placeId, itemId, condition, lotId, unitId }
}

export function holdingIdentity(key: HoldingKey) {
  return JSON.stringify(holdingKey(key))
}

export function editorTime(instant: string | null) {
  const utc = instant ? new Date(instant).toISOString() : ''
  return { civil: instant ? siteInput(instant) : '', offset: utc ? `${utc.slice(0, 19)}.000Z` : '' }
}

export function effectiveTime(civil: string, offset: string, original: string | null) {
  if (!civil) return null
  if (original) {
    const stored = editorTime(original)
    // The offset choices use whole seconds. Preserve the original wire precision when that choice is retained.
    if (civil === stored.civil && (offset === stored.offset || offset === new Date(original).toISOString())) return original
  }
  const matches = localInstants(civil)
  return matches.length === 1 ? matches[0] : matches.find(match => match === offset)
}

export function validQuantity(quantity: string, allowZero = false) {
  return /^(?:0|[1-9]\d{0,14})(?:\.\d{1,6})?$/.test(quantity) && (allowZero || /[1-9]/.test(quantity))
}


export function useEditorPage<Row>(
  path: string, params: () => Record<string, string | null | undefined>, editor: EditorAsync,
  options: { cancelOnDispose?: string; read?: (url: string, signal: AbortSignal) => Promise<PageRows<Row>> } = {},
) {
  const page = shallowRef<PageRows<Row>>({ rows: [], nextCursor: null })
  const busy = ref(false)
  const message = ref('')
  let active: ReturnType<EditorAsync['bind']>
  const context = () => queryPath(path, params())
  const changed = '筛选条件已变更，请重新查找。'
  watch(context, () => {
    active?.cancel(changed)
    page.value = { rows: [], nextCursor: null }
    message.value = ''
  }, { flush: 'sync' })

  async function load(cursor: string | null = null) {
    active?.cancel('已取消上一次查找。')
    const requested = context()
    const controller = new AbortController()
    const binding = editor.bind(() => requested === context() ? undefined : changed, {
      abort: () => {
        controller.abort()
        busy.value = false
      },
    })
    if (!binding) return
    active = binding
    busy.value = true
    message.value = ''
    try {
      const url = queryPath(path, { ...params(), cursor })
      const result = options.read ? await options.read(url, controller.signal) : await api<PageRows<Row>>(url, { signal: controller.signal })
      if (!binding.valid()) return
      page.value = result
      if (!result.rows.length) message.value = '没有符合条件的记录。'
    } catch (failure) {
      const error = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
      if (error.status === 401 && handleAccessError(error)) return
      if (!binding.valid()) return
      page.value = { rows: [], nextCursor: null }
      message.value = errorMessage(error)
    } finally {
      if (active === binding) {
        active = undefined
        busy.value = false
      }
      binding.finish()
    }
  }

  onScopeDispose(() => active?.cancel(options.cancelOnDispose))
  return { page, busy, message, load }
}

export function quantityLessThan(left: string, right: string) {
  if (!validQuantity(left, true) || !validQuantity(right, true)) return false
  const millionths = (value: string) => {
    const [whole, fraction = ''] = value.split('.')
    return BigInt(whole + fraction.padEnd(6, '0'))
  }
  return millionths(left) < millionths(right)
}
