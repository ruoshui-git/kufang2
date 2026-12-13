import type { AdminPlace, PageRows, PlaceKind, PlaceScope } from './wire'

export const warehouseMetrics = { available: '可用', damaged: '损坏', loaned: '借出', total: '合计' } as const
export type WarehouseRollup = {
  itemCount: string
  byUnit: { baseUnit: string; quantities: Record<keyof typeof warehouseMetrics, string> }[]
}
export type WarehouseRow = {
  id: string
  parentId: string | null
  code: string
  label: string
  pathSegments: { code: string; label: string }[]
  type: PlaceKind
  active: boolean
  storable: boolean
  roomPhase?: 'commissioning' | 'live' | null
  childCount: number
  own: WarehouseRollup
  subtree: WarehouseRollup
  actions: {
    stockHref: string
    countHref: string | null
    goLiveHref: string | null
    canCreateChild: boolean
    canEdit: boolean
    canRetire: boolean
  }
}
export type WarehousePage = PageRows<WarehouseRow> & { asOf: string; canCreateRoot: boolean }
export type StructurePlace = AdminPlace & { moveTargets: string[] }
export type StructureScope = PlaceScope & { editable: boolean; stockHref: string }
