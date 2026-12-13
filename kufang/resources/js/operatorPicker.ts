import { onScopeDispose, ref, shallowRef, watch } from 'vue'
import { queryPath } from './admin'
import { ApiError, api, errorMessage, handleAccessError } from './api'
import type { SelectionAction, SelectionOption, StageHandoff } from './components/browse/stageSelection'
import type { Cover } from './components/browse/stockRegistry'
import { holdingIdentity, type EditorHolding } from './loanCount'
import type { HoldingKey, PageRows, PlaceSummary } from './wire'

export type PickerMode = SelectionAction | 'damage' | 'count'
type Filters = {
  mode: PickerMode; placeId?: string | null; placeIds?: string; observedAt?: string | null;
  itemId?: string; lotId?: string | null; unitId?: string | null; allocationId?: string;
  damageDeltaId?: string; q?: string; cursor?: string | null; limit?: string;
}
export type PickerRow = {
  key: HoldingKey | string;
  item: { id: string; code: string; name: string; tracking: 'none' | 'lot' | 'serial' };
  place: PlaceSummary | null;
  baseUnit: string;
  entryUnits: string[];
  remaining: string | null;
  eligibility: 'direct' | 'approval';
  thumbnail: Cover | null;
  checkoutId?: string | null;
}

export type PickerPage = PageRows<PickerRow> & { observedAt?: string }

export function pickerPath(filters: Filters) {
  return queryPath('/operator/picker', filters)
}

export function readPicker(filters: Filters, signal?: AbortSignal) {
  return api<PickerPage>(pickerPath(filters), { signal })
}

export async function recheckPickerOption(mode: PickerMode, option: SelectionOption, signal: AbortSignal) {
  const holding = option.holdingKey
  const filters: Filters = option.loanAllocationId ? { mode, allocationId: option.loanAllocationId }
    : option.damageDeltaId ? { mode, damageDeltaId: option.damageDeltaId }
    : { mode, itemId: option.itemId, placeId: holding?.placeId, lotId: holding?.lotId, unitId: holding?.unitId }
  const match = (row: PickerRow) => holding && !option.damageDeltaId
    ? typeof row.key !== 'string' && holdingIdentity(row.key) === holdingIdentity(holding)
    : row.key === (option.loanAllocationId ?? option.damageDeltaId ?? option.itemId)
  let cursor: string | null = null
  do {
    const page = await readPicker({ ...filters, cursor }, signal)
    const row = page.rows.find(match)
    if (row) return row
    cursor = page.nextCursor
  } while (cursor)
  throw new ApiError(409, 'PICKER_UNAVAILABLE')
}

export function pickerError(failure: unknown) {
  if (!(failure instanceof ApiError)) return '无法读取当前选项，请重试。'
  if (failure.status === 401) handleAccessError(failure)
  if (failure.status === 403) return '当前账号无权办理此作业。请重新选择。'
  if (failure.status === 404) return '所选来源或库位已不可查看。请重新选择。'
  if (failure.code === 'PICKER_UNAVAILABLE') return '所选来源已不可用。请重新选择。'
  return errorMessage(failure)
}

export function useStagedOptions<T>(
  seed: StageHandoff | null,
  ready: () => boolean,
  prepare: (option: PickerRow, signal: AbortSignal) => Promise<T>,
  apply: (rows: T[]) => void,
) {
  const busy = ref(!!seed)
  const message = ref('')
  const resolved = shallowRef<T[]>([])
  const controller = new AbortController()
  onScopeDispose(() => controller.abort())
  let started = false
  watch(ready, async canStart => {
    if (!seed || !canStart || started) return
    started = true
    try {
      const rows: T[] = []
      for (let index = 0; index < seed.options.length; index += 8) {
        const batch = await Promise.all(seed.options.slice(index, index + 8).map(async option =>
          prepare(await recheckPickerOption(seed.action, option, controller.signal), controller.signal),
        ))
        rows.push(...batch)
      }
      if (!controller.signal.aborted) resolved.value = rows
    } catch (failure) {
      if (!controller.signal.aborted) message.value = pickerError(failure)
      controller.abort()
    } finally {
      busy.value = false
    }
  }, { immediate: true })
  function cancel() {
    resolved.value = []
    controller.abort()
  }
  function accept() {
    const rows = resolved.value
    cancel()
    if (rows.length) apply(rows)
  }
  return { busy, message, resolved, accept, cancel }
}

type CountPickerHolding = EditorHolding & { thumbnail: Cover | null }

export async function pickerHolding(row: PickerRow, signal: AbortSignal): Promise<EditorHolding> {
  if (typeof row.key === 'string' || row.remaining === null) throw new ApiError(502, 'RESPONSE_UNREADABLE')
  const key = row.key
  const [lot, unit] = await Promise.all([
    key.lotId ? api<{ code: string }>(`/lots/${key.lotId}`, { signal }) : null,
    key.unitId ? api<{ assetTag: string }>(`/units/tracked/${key.unitId}`, { signal }) : null,
  ])
  return {
    ...key, holdingId: [key.placeId, key.itemId, key.condition, key.lotId, key.unitId].join('-'),
    qty: row.remaining, baseUnit: row.baseUnit, itemName: row.item.name, itemCode: row.item.code,
    expiry: 'none', lotCode: lot?.code ?? null, assetTag: unit?.assetTag ?? null,
  }
}

export async function readPickerHoldings(url: string, signal: AbortSignal) {
  const page = await api<PickerPage>(url, { signal })
  const rows: CountPickerHolding[] = []
  for (let index = 0; index < page.rows.length; index += 8) {
    const batch = await Promise.all(page.rows.slice(index, index + 8).map(async row => ({
      ...await pickerHolding(row, signal), thumbnail: row.thumbnail,
    })))
    rows.push(...batch)
  }
  return { ...page, rows }
}
