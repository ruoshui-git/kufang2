import type { Cover } from './components/media/itemImageViewer'
export const views = {
  stock: '库存', expiry: '效期', locations: '库位', damage: '损坏', loans: '借用',
  movements: '流动记录', counts: '盘点', activities: '活动', reconciliation: '库存收支',
}
export type View = keyof typeof views
export const operatorTitles = { ...views, movements: '货物流动', counts: '盘点记录' }
export type QueryValue = string | boolean | number | string[] | null
export type ReportQuery = Record<string, QueryValue>
export type Restriction = { key: string; label: string; value: string }
export type UnitTotals = { baseUnit: string; quantities: Record<string, string> }
export interface Totals {
  rowCount: string
  recordCount?: string
  lineCount?: string
  itemCount?: string
  placeCount?: string
  movementCount?: string
  loanCount?: string
  byUnit: UnitTotals[]
}
export type GroupKey = (string | boolean | null | GroupKey)[]
type Quantity = { baseUnit: string; quantity: string }
export type Cell = string | boolean | Quantity[] | null
export interface ReportColumn {
  key: string
  label: string
  type: 'text' | 'quantity' | 'date' | 'instant' | 'boolean' | 'count'
}
export interface ReportRow {
  id: string | (string | null)[]
  cells: Record<string, Cell>
  links: { label: string; href: string }[]
  groupKey?: GroupKey
}
export interface BrowseResult {
  view: View
  query: ReportQuery
  asOf: string
  columns: ReportColumn[]
  restrictions: Restriction[]
  rows: ReportRow[]
  totals: Totals
  groups: { key: GroupKey; label: string; totals: Totals }[]
  nextCursor: string | null
}
export type DashboardBucket = { key: string | null; label: string; itemCount: string; quantities: UnitTotals[]; href: string }
export type DashboardEmptyPlace = { placeId: string; codePath: string; href: string }
export type DashboardDistribution = {
  dimension: 'category' | 'place'; count: string; allHref: string; buckets: DashboardBucket[]
}
export type DashboardList = { asOf: string; count: string; nextCursor: string | null } & (
  { panel: 'category' | 'place'; rows: DashboardBucket[] }
  | { panel: 'empty'; rows: DashboardEmptyPlace[] }
)
export interface DashboardData {
  asOf: string
  restrictions: Restriction[]
  cards: { label: string; destination: string; filters: ReportQuery; totals: Totals }[]
  actions: { label: string; href: string }[]
  operator?: {
    restrictions: Restriction[]
    distribution: DashboardDistribution[]
    emptyPlaces: { count: string; allHref: string; rows: DashboardEmptyPlace[] }
    kindCounts: { kind: string; count: string; href: string }[]
    recentEvents: DashboardRow[]
    expiryPreview: DashboardRow[]
    outstandingPreview: DashboardRow[]
  }
}
export type DashboardRow = {
  id: ReportRow['id']; title: string; href: string; effectiveAt: string | null; dueOn: string | null; expiryLast: string | null;
  byUnit: UnitTotals[]; thumbnail: Cover | null
}
export type RecentMovementDisplay = {
  eventId: string
  kind: string
  itemCount: string
  itemName: string | null
  thumbnail: DashboardRow['thumbnail']
}
export interface SavedView {
  id: string
  name: string
  version: number
  view: View
  query: ReportQuery
  relativePeriod: { days: number } | null
}
export interface SavedList { rows: SavedView[]; nextCursor: string | null }

export const headers: Record<string, string> = {
  itemCode: '物品编号', itemName: '物品名称', place: '库位', lot: '批次', serial: '序列号', baseUnit: '单位',
  available: '可用', loaned: '借出', damaged: '损坏', total: '合计', onHand: '在库',
  first: '有效期起', last: '有效期止', expiry: '效期状态', recordId: '单号', effectiveAt: '生效时间',
  member: '借用人', dueOn: '应还日期', state: '状态', lent: '借出', outstanding: '未归还', kind: '类型',
  activity: '活动', touched: '流动数量', netAvailable: '可用变化', lineCount: '观察数', difference: '盘点差异',
  type: '类型', from: '开始日期', through: '结束日期', archived: '归档', movementCount: '流动记录数',
  loanCount: '借用记录数', opening: '期初', incoming: '入库', outgoing: '出库', adjustments: '调整',
  closing: '期末', line: '行号', allocation: '分配号', siteDay: '业务日期', dueState: '到期状态', note: '备注',
  increase: '盘盈', decrease: '盘亏', availableIn: '可用增加', availableOut: '可用减少',
}
export const filterLabels: Record<string, string> = {
  placeId: '库位范围', q: '搜索', itemId: '物品编号标识', lotId: '批次标识', unitId: '序列号标识',
  asOf: '生效截止', asOfDay: '截止日期', from: '起始日期', through: '结束日期',
  stockStatus: '库存状态', expiry: '效期状态', layout: '显示方式', state: '借用状态', due: '应还状态',
  memberId: '借用人标识', activityId: '活动标识', recordId: '单据号', kind: '业务类型', purpose: '出库用途',
  typeId: '活动类型标识', includeArchived: '包含已归档', locationDetail: '库位明细', lotDetail: '批次明细',
  serialDetail: '序列号明细', columns: '显示列', groupBy: '分组', sort: '排序字段', direction: '排序方向',
}
export const periodViews: View[] = ['loans', 'movements', 'counts', 'activities', 'reconciliation']
const stockViews: View[] = ['stock', 'expiry', 'locations', 'damage', 'reconciliation']
const stockColumns = ['itemCode', 'itemName', 'place', 'lot', 'serial', 'baseUnit']
const traceColumns = ['line', 'allocation', 'itemCode', 'itemName', 'lot', 'serial', 'baseUnit']
const grain: Record<string, string> = { place: 'locationDetail', lot: 'lotDetail', serial: 'serialDetail' }
const quantities: Partial<Record<View, string[]>> = {
  stock: ['available', 'loaned', 'damaged', 'total'], locations: ['available', 'loaned', 'damaged', 'total'],
  expiry: ['onHand'], damage: ['damaged'], loans: ['lent', 'outstanding'], movements: ['touched', 'netAvailable'],
  counts: ['difference'], reconciliation: ['opening', 'incoming', 'outgoing', 'adjustments', 'closing'],
}
const columns: Record<View, string[]> = {
  stock: stockColumns, damage: stockColumns, reconciliation: stockColumns,
  expiry: ['itemCode', 'itemName', 'place', 'lot', 'first', 'last', 'expiry', 'baseUnit'],
  locations: ['place', 'itemCode', 'itemName', 'lot', 'serial', 'baseUnit'],
  loans: ['recordId', 'effectiveAt', 'member', 'dueOn', 'state'], movements: ['recordId', 'effectiveAt', 'kind', 'activity'],
  counts: ['recordId', 'effectiveAt', 'lineCount'],
  activities: ['activity', 'type', 'from', 'through', 'archived', 'movementCount', 'loanCount'],
}
const optional: Partial<Record<View, string[]>> = {
  stock: ['note'], loans: ['siteDay', 'dueState', 'note'], movements: ['siteDay', 'note'], counts: ['siteDay', 'note'],
}
const recordGroups: Partial<Record<View, string[]>> = {
  loans: ['siteDay', 'state', 'dueState'], movements: ['siteDay', 'kind', 'activity'],
  counts: ['siteDay'], activities: ['type', 'archived'],
}

export function reportDefaults(view: View): ReportQuery {
  const defaults: ReportQuery = { asOf: null, asOfDay: null, placeId: null, q: null }
  if (view !== 'activities') Object.assign(defaults, { itemId: null, lotId: null, unitId: null })
  if (periodViews.includes(view)) Object.assign(defaults, { from: null, through: null })
  if (stockViews.includes(view)) {
    Object.assign(defaults, { locationDetail: ['locations', 'expiry'].includes(view), lotDetail: view === 'expiry', serialDetail: false })
  }
  if (['loans', 'movements', 'counts'].includes(view)) defaults.recordId = null
  if (['loans', 'movements'].includes(view)) Object.assign(defaults, { layout: 'records', activityId: null })
  if (view === 'stock') defaults.stockStatus = 'all'
  if (view === 'expiry') defaults.expiry = 'all'
  if (view === 'loans') Object.assign(defaults, { state: 'outstanding', due: 'all', memberId: null })
  if (view === 'movements') Object.assign(defaults, { kind: null, purpose: null })
  if (view === 'activities') Object.assign(defaults, { typeId: null, includeArchived: false })
  const sort = { locations: 'place', expiry: 'last', activities: 'from', loans: 'effectiveAt', movements: 'effectiveAt', counts: 'effectiveAt' }[view as string]
  return { ...defaults, groupBy: [], sort: sort ?? 'itemCode', direction: ['from', 'effectiveAt'].includes(sort ?? '') ? 'desc' : 'asc' }
}

export function presentation(view: View, query: ReportQuery) {
  const lines = query.layout === 'lines'
  const stock = stockViews.includes(view)
  const defaults = [
    ...columns[view].filter(key => !stock || !grain[key] || query[grain[key]] === true),
    ...(lines ? traceColumns : []), ...(quantities[view] ?? []),
  ]
  const available = [...defaults, ...(optional[view] ?? [])]
  const groups = stock ? ['place', 'itemCode', 'lot', 'baseUnit', 'expiry'].filter(key => defaults.includes(key))
    : [...(recordGroups[view] ?? []), ...(lines ? ['itemCode', 'baseUnit'] : [])]
  const sorts = view === 'counts' ? ['effectiveAt', 'recordId'] : view === 'activities' ? ['from', 'activity', 'type']
    : available.filter(key => query.layout !== 'records' || !quantities[view]?.includes(key))
  return { defaults, available, groups, sorts }
}

export function adaptQuery(view: View, source: ReportQuery, priorView = view) {
  const base = reportDefaults(view)
  const query: ReportQuery = { ...base }
  const dropped: string[] = []
  const reportChange = view !== priorView
  const searchDomain = (name: View) => name === 'locations' || name === 'activities' ? name : 'item'
  for (const [key, value] of Object.entries(source)) {
    if (key === 'columns' || key === 'groupBy' || key === 'sort' || key === 'direction') continue
    const incompatible = !Object.hasOwn(base, key) || (reportChange && key === 'recordId')
      || (key === 'q' && searchDomain(view) !== searchDomain(priorView))
    if (incompatible) {
      if (value !== null && value !== 'all' && (value !== false || key === 'includeArchived')) dropped.push(filterLabels[key] ?? key)
    } else {
      query[key] = value
    }
  }
  for (const [key, required] of Object.entries({
    locationDetail: view === 'locations', lotDetail: view === 'expiry' || Boolean(query.lotId), serialDetail: Boolean(query.unitId),
  })) {
    if (required && query[key] === false) {
      query[key] = true
      if (reportChange) dropped.push(filterLabels[key] ?? key)
    }
  }
  const setup = presentation(view, query)
  for (const [key, allowed] of [['columns', setup.available], ['groupBy', setup.groups]] as const) {
    const selected = source[key]
    if (!Array.isArray(selected)) continue
    const keep = selected.filter(name => allowed.includes(name))
    dropped.push(...selected.filter(name => !allowed.includes(name)).map(name => headers[name] ?? name))
    if (keep.length > 0) query[key] = keep
  }
  if (typeof source.sort === 'string' && setup.sorts.includes(source.sort)) {
    query.sort = source.sort
    query.direction = source.direction ?? base.direction ?? 'asc'
  } else if (typeof source.sort === 'string') {
    dropped.push(headers[source.sort] ?? source.sort)
  }
  return { query, dropped: [...new Set(dropped)] }
}

export function navigationCutoff(query: { asOf?: QueryValue; asOfDay?: QueryValue }, cutoff: string) {
  return query.asOf != null || query.asOfDay != null ? cutoff : null
}

export function reportPath(path: string, query: ReportQuery) {
  const params = new URLSearchParams()
  for (const [key, value] of Object.entries(query)) {
    if (value != null && value !== '' && (!Array.isArray(value) || value.length > 0)) {
      params.set(key, Array.isArray(value) ? value.join(',') : String(value))
    }
  }
  return params.size ? `${path}?${params}` : path
}
