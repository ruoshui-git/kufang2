import type { Cover } from '../media/itemImageViewer'
import { unitName } from '../../locale'
import { headers, type BrowseResult, type Cell, type GroupKey, type ReportQuery, type ReportRow, type Totals } from '../../reportBrowse'

export type BrowseLayout = 'table' | 'list' | 'card'
export type { GroupKey } from '../../reportBrowse'
export type PrefixGroup = { key: GroupKey; parentKey: GroupKey | null; label: string; totals: Totals; childCount: string }
export type { Cover } from '../media/itemImageViewer'
export type OperatorEndpoint = {
  role: 'place' | 'custody' | 'outside' | 'none'
  placeId: string | null
  codePath: string | null
  label: string | null
  conditionFrom: 'fit' | 'damaged' | null
  conditionTo: 'fit' | 'damaged' | null
}
type OperatorCell = Cell | number | { first: number; last: number } | OperatorEndpoint[]
export type OperatorRow = Omit<ReportRow, 'cells'> & {
  cells: Record<string, OperatorCell>
  operator?: { thumbnail: Cover | null; links: ReportRow['links'] }
}
export type OperatorResult = Omit<BrowseResult, 'rows'> & {
  rows: OperatorRow[]
  operator: { prefixGroups: PrefixGroup[]; matchedItemCount: string | null; facets: Record<string, unknown> }
}
export type StockQuery = ReportQuery
export type StockUi = { catalog: boolean; createItem: boolean; createOperations?: string[]; export: boolean; selection: string[]; unitLabels: Record<string, string> }
type Role = 'cover' | 'identity' | 'amount' | 'meta' | 'field'
export type BrowseColumn = {
  label: string
  roles: Record<BrowseLayout, Role>
  width: number
  min: number
  max: number
  exportKeys: string[]
  fields: string[]
  numeric?: boolean
  flex?: boolean
  date?: 'day' | 'minute'
  pin?: boolean
  sortable?: boolean
  group?: string
  grain?: string
  format?: (row: OperatorRow, layout: BrowseLayout) => string
  href?: (row: OperatorRow) => string | undefined
}

const field = { table: 'field', list: 'field', card: 'field' } as const
export function column(key: string, options: Partial<BrowseColumn> = {}): BrowseColumn {
  return {
    label: headers[key] ?? key, roles: field, width: 130, min: 80, max: 320,
    exportKeys: [key], fields: [key], ...options,
  }
}

export function decimal(value: string) {
  return value.replace(/^-/, '−')
}

export function movementQuantity(value: string, code?: string, labels?: Record<string, string>) {
  const amount = `${decimal(value)}${code ? ` ${unitName(code, labels)}` : ''}`
  if (value.startsWith('-')) return `${amount} ↓`
  return value === '0' ? `${amount} →` : `+${amount} ↑`
}

function amount(value: OperatorCell | undefined, unit: OperatorCell | undefined, withUnit: boolean): string {
  if (Array.isArray(value)) return value.flatMap(part => 'quantity' in part ? [`${decimal(part.quantity)} ${unitName(part.baseUnit)}`] : []).join('、')
  if (typeof value !== 'string') return '—'
  return withUnit && typeof unit === 'string' ? `${decimal(value)} ${unitName(unit)}` : decimal(value)
}

export function quantity(key: string, primary = false) {
  const roles = primary ? { table: 'field', list: 'amount', card: 'amount' } as const : field
  return column(key, {
    roles,
    numeric: true,
    fields: [key, 'baseUnit'],
    format: (row, layout) => amount(row.cells[key], row.cells.baseUnit, layout !== 'table'),
  })
}

export const stockColumns = {
  cover: column('cover', { label: '图片', roles: { table: 'cover', list: 'cover', card: 'cover' }, width: 44, min: 32, max: 72, exportKeys: [], fields: [] }),
  itemName: column('itemName', { roles: { table: 'identity', list: 'identity', card: 'identity' }, width: 152, min: 112, max: 420, pin: true, sortable: true }),
  itemCode: column('itemCode', { roles: { table: 'field', list: 'field', card: 'meta' }, sortable: true, group: 'itemCode' }),
  available: quantity('available', true),
  baseUnit: column('baseUnit', {
    width: 86, min: 68, max: 180, sortable: true, group: 'baseUnit',
    format: row => typeof row.cells.baseUnit === 'string' ? unitName(row.cells.baseUnit) : '—',
  }),
  category: column('category', { label: '分类', roles: { table: 'field', list: 'field', card: 'meta' }, sortable: true, group: 'category' }),
  place: column('place', {
    label: '位置', fields: ['placeCodePath', 'placeLabel'], exportKeys: ['placeCodePath', 'placeLabel'],
    sortable: true, group: 'place', grain: 'locationDetail', width: 190,
    format: row => String(row.cells.placeCodePath ?? row.cells.placeLabel ?? row.cells.place ?? '—'),
    href: row => Array.isArray(row.id) && row.id[0] ? `/places/${row.id[0]}` : undefined,
  }),
  lot: column('lot', { grain: 'lotDetail', sortable: true, group: 'lot',
    href: row => Array.isArray(row.id) && row.id[2] ? `/lots/${row.id[2]}` : undefined }),
  locationCount: column('locationCount', {
    label: '位置', grain: 'item', fields: ['locationCount', 'placeCodePath'], exportKeys: ['locationCount', 'placeCodePath'],
    format: row => typeof row.cells.locationCount === 'string'
      ? (row.cells.locationCount === '1' && typeof row.cells.placeCodePath === 'string' ? row.cells.placeCodePath : `${row.cells.locationCount} 个库位`)
      : '—',
  }),
  lotCount: column('lotCount', { label: '批次', grain: 'item', numeric: true }),
  serial: column('serial', { grain: 'serialDetail', sortable: true,
    href: row => Array.isArray(row.id) && row.id[3] ? `/units/tracked/${row.id[3]}` : undefined }),
  loaned: quantity('loaned'),
  damaged: quantity('damaged'),
  total: quantity('total'),
  note: column('note', { width: 180, max: 480 }),
} satisfies Record<string, BrowseColumn>

export type ColumnKey = keyof typeof stockColumns
export const columnKeys = Object.keys(stockColumns) as ColumnKey[]
export const layoutOptions = [
  { label: '表格', value: 'table', icon: 'i-lucide-table' },
  { label: '列表', value: 'list', icon: 'i-lucide-list' },
  { label: '卡片', value: 'card', icon: 'i-lucide-layout-grid' },
] as const
const layoutDefaults: Record<BrowseLayout, ColumnKey[]> = {
  table: ['cover', 'itemName', 'itemCode', 'available', 'baseUnit', 'category', 'place', 'locationCount', 'lot', 'lotCount', 'serial'],
  list: ['cover', 'itemName', 'available', 'category', 'itemCode', 'place', 'locationCount', 'lot', 'lotCount', 'serial'],
  card: ['cover', 'category', 'itemCode', 'itemName', 'available', 'place', 'locationCount', 'lot', 'lotCount', 'serial'],
}

export function columnsFor(query: StockQuery) {
  const itemGrain = !query.locationDetail && !query.lotDetail && !query.serialDetail
  return columnKeys.filter(key => {
    const grain = stockColumns[key].grain
    return !grain || (grain === 'item' ? itemGrain : query[grain] === true)
  })
}

export function arrangeColumns(layout: BrowseLayout, query: StockQuery, preference: { hidden: ColumnKey[]; shown: ColumnKey[]; order: ColumnKey[] }) {
  const allowed = columnsFor(query)
  const defaults = layoutDefaults[layout]
  const visible = allowed.filter(key => key === 'itemName' || (key === 'serial' && query.serialDetail === true)
    || (!preference.hidden.includes(key) && (defaults.includes(key) || preference.shown.includes(key))))
  const order = [...new Set([...preference.order, ...defaults, ...columnKeys])]
  return order.filter(key => visible.includes(key))
}

export function itemLink(row: OperatorRow) {
  return row.operator?.links.find(link => /^\/items\/[^/?#]+(?:\?.*)?$/.test(link.href))
}

export function cellText(row: OperatorRow, key: ColumnKey, layout: BrowseLayout) {
  return formatColumn(row, key, layout, stockColumns[key])
}

export function formatColumn(row: OperatorRow, key: string, layout: BrowseLayout, definition: BrowseColumn) {
  return definition.format?.(row, layout) ?? String(row.cells[key] ?? '—')
}

export const grainFields = [
  { key: 'locationDetail', label: '库位明细' },
  { key: 'lotDetail', label: '批次明细' },
  { key: 'serialDetail', label: '序列号明细' },
] as const
export const searchFields = [
  { value: 'item', label: '物品名称、编号及别名' },
  { value: 'lot', label: '批次' },
  { value: 'place', label: '库位' },
  { value: 'barcode', label: '条码（精确）' },
  { value: 'serial', label: '序列号（精确）' },
]
export const statusOptions = [
  { value: 'all', label: '全部库存' },
  { value: 'available', label: '有可用库存' },
  { value: 'loaned', label: '有借出库存' },
  { value: 'damaged', label: '有损坏库存' },
]
export const itemStatusOptions = [
  { value: 'all', label: '全部物品状态' }, { value: 'active', label: '启用' }, { value: 'retired', label: '停用' },
]
export const trackingOptions = [
  { value: 'none', label: '不跟踪' }, { value: 'lot', label: '批次' }, { value: 'serial', label: '序列号' },
]
export const stockFilterLabels: Record<string, string> = {
  placeId: '库位', placeIds: '库位', itemId: '物品', lotId: '批次', unitId: '序列号', categoryIds: '分类',
  baseUnits: '单位', tracking: '跟踪方式', itemStatus: '物品状态', stockStatus: '库存状态',
  uncategorized: '未分类', stockless: '所选范围无库存', asOfDay: '历史日期', asOf: '历史截止',
  locationDetail: '库位明细', lotDetail: '批次明细', serialDetail: '序列号明细',
}
