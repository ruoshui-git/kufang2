import { queryPath } from './admin'
import { ApiError, api } from './api'
import { holdingIdentity, quantityLessThan } from './loanCount'
import type { Arrival, MovementSourceRow } from './movement'
import type { PickerRow } from './operatorPicker'
import type { PageRows, ReceiptItem } from './wire'

export async function movementPickerSources(row: PickerRow, signal: AbortSignal) {
  if (typeof row.key === 'string' || row.remaining === null) throw new ApiError(502, 'RESPONSE_UNREADABLE')
  const { key, remaining } = row
  const { itemId, lotId, unitId } = key
  const [item, lot, unit] = await Promise.all([
    api<ReceiptItem>(`/items/${itemId}`, { signal }),
    lotId ? api<{ code: string; last: string | null }>(`/lots/${lotId}`, { signal }) : null,
    unitId ? api<{ assetTag: string }>(`/units/tracked/${unitId}`, { signal }) : null,
  ])
  if (item.retired || item.baseUnit !== row.baseUnit) throw new ApiError(409, 'PICKER_UNAVAILABLE')
  const source: MovementSourceRow = {
    ...key, itemName: item.name, itemCode: item.code, baseUnit: item.baseUnit,
    remaining, trace: lot?.code ?? unit?.assetTag ?? '', expiry: 'none',
  }
  if (key.condition === 'fit') return [{ source, item, expiry: lot?.last ?? null }]
  const arrivals: Arrival[] = []
  let cursor: string | null = null
  do {
    const page: PageRows<Arrival> = await api(queryPath('/damage/pending', {
      placeId: key.placeId, itemId, cursor, limit: '200',
    }), { signal })
    arrivals.push(...page.rows.filter(arrival => holdingIdentity(arrival.key) === holdingIdentity(key)))
    cursor = page.nextCursor
  } while (cursor)
  if (!arrivals.length) throw new ApiError(409, 'PICKER_UNAVAILABLE')
  return arrivals.map(arrival => ({
    source: { ...source, remaining: quantityLessThan(arrival.remaining, remaining) ? arrival.remaining : remaining, arrivalId: arrival.arrivalDeltaId },
    item, expiry: lot?.last ?? null,
  }))
}
