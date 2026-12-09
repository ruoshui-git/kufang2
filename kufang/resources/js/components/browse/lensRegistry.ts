import { listDate, unitName } from '../../locale'
import { reportDefaults, type ReportQuery, type View } from '../../reportBrowse'
import type { ColumnPreference } from './browseDisplay'
import { column, decimal, quantity, stockColumns, type BrowseColumn, type BrowseLayout, type OperatorEndpoint, type OperatorRow } from './stockRegistry'

type Lens = Exclude<View, 'stock'>
type LayoutFields = Record<BrowseLayout, string[]>
const title = (key: string) => column(key, { pin: true, width: 170, min: 108, roles: { table: 'identity', list: 'identity', card: 'identity' } })
const status = (key: string) => column(key, { roles: { table: 'field', list: 'meta', card: 'meta' } })
const count = (key: string, label: string) => column(key, { label, numeric: true, width: 98 })
const date = (key: string, precision: 'day' | 'minute' = 'day') => column(key, {
  date: precision,
  format: row => typeof row.cells[key] === 'string' ? listDate(row.cells[key], precision === 'minute') : '—',
})
const time = date('effectiveAt', 'minute')
export function documentHref(row: OperatorRow) {
  return row.links.find(link => /^\/(events|loans|counts|activities)\//.test(link.href))?.href
}

const record = { ...title('recordId'), href: documentHref }
const item = { ...stockColumns.itemName, grain: undefined }
const place = { ...stockColumns.place, fields: ['placeCodePath', 'placeLabel'], grain: undefined }
const lot = { ...stockColumns.lot, grain: undefined }
const serial = { ...stockColumns.serial, grain: undefined }
const cover = stockColumns.cover
const expiryDays = column('remainingDays', {
  label: '剩余天数', exportKeys: ['first', 'last'], numeric: true,
  format: row => {
    const value = row.cells.remainingDays
    if (typeof value === 'number') return decimal(String(value))
    if (value && typeof value === 'object' && 'first' in value) return `${decimal(String(value.first))} 至 ${decimal(String(value.last))}`
    return '—'
  },
})

export function endpointName(endpoint: OperatorEndpoint) {
  const condition = { fit: '完好', damaged: '损坏' }
  const path = endpoint.role === 'place' ? [endpoint.codePath, endpoint.label].filter(Boolean).join(' · ')
    : { outside: '库外', custody: '借用保管', none: '—' }[endpoint.role]
  const state = [endpoint.conditionFrom, endpoint.conditionTo].flatMap(value => value ? [condition[value]] : [])
  return state.length ? `${path}（${[...new Set(state)].join(' → ')}）` : path
}

function endpoint(key: string, label: string) {
  return column(key, {
    label, width: 175,
    format: (row, layout) => {
      const value = row.cells[key]
      if (!Array.isArray(value)) return typeof value === 'string' ? value : '—'
      const endpoints = value.filter((entry): entry is OperatorEndpoint => 'role' in entry)
      if (!endpoints.length) return '—'
      const selected = layout === 'table' ? endpoints.slice(0, 2) : endpoints
      return selected.map(endpointName).join('；') + (selected.length < endpoints.length ? ` +${endpoints.length - selected.length}` : '')
    },
  })
}

const fields: Record<string, BrowseColumn> = {
  ...stockColumns, cover, place, lot, serial, itemName: item, recordId: record,
  effectiveAt: time, activity: { ...title('activity'), href: row => row.links.find(link => link.href.startsWith('/activities/'))?.href },
  kind: status('kind'), state: status('state'), archived: status('archived'),
  from: date('from'), through: date('through'), first: date('first'), last: date('last'), dueOn: date('dueOn'),
  expiry: status('expiry'), remainingDays: expiryDays, expiryMonth: column('expiryMonth', { label: '效期月份' }),
  sourcePlace: endpoint('sourcePlace', '来源'), destinationPlace: endpoint('destinationPlace', '去向'), origin: endpoint('origin', '借出库位'),
  itemCount: count('itemCount', '物品种数'), lineCount: count('lineCount', '观察数'),
  movementCount: count('movementCount', '流动记录数'), loanCount: count('loanCount', '借用记录数'),
  netAvailable: quantity('netAvailable', true), availableIn: { ...quantity('availableIn'), label: '可用增加' },
  availableOut: { ...quantity('availableOut'), label: '可用减少' }, touched: quantity('touched'),
  lent: quantity('lent', true), outstanding: quantity('outstanding', true), damaged: quantity('damaged', true),
  total: quantity('total', true), onHand: quantity('onHand', true), difference: quantity('difference', true),
  increase: { ...quantity('increase'), label: '盘盈' }, decrease: { ...quantity('decrease'), label: '盘亏' },
  opening: quantity('opening'), incoming: quantity('incoming'), outgoing: quantity('outgoing'), adjustments: quantity('adjustments'), closing: quantity('closing', true),
}

const documentWidths: Record<string, number> = {
  itemCode: 108, itemName: 148, recordId: 76, kind: 100, effectiveAt: 144,
  sourcePlace: 154, destinationPlace: 154, origin: 148, serial: 92,
  activity: 105, member: 110, state: 86, dueOn: 115, itemCount: 106,
  netAvailable: 104, touched: 104, outstanding: 94, lent: 88,
}
const flexibleDocumentFields = ['itemName', 'sourcePlace', 'destinationPlace', 'origin']

const lensDefaults: Record<Lens | 'movementLines' | 'loanLines', { table: string; list: string; card: string; extra?: string }> = {
  locations: { table: 'cover itemName itemCode place lot serial total baseUnit', list: 'cover itemName total itemCode place lot serial', card: 'cover itemCode itemName total place lot serial', extra: 'category available loaned damaged' },
  expiry: { table: 'cover itemName itemCode category lot serial first last remainingDays onHand baseUnit place', list: 'cover itemName onHand itemCode category lot serial first last remainingDays place', card: 'cover category itemCode itemName onHand lot serial first last remainingDays place', extra: 'expiry expiryMonth' },
  damage: { table: 'cover itemName itemCode damaged baseUnit lot serial', list: 'cover itemName damaged itemCode lot serial', card: 'cover itemCode itemName damaged lot serial', extra: 'place category' },
  reconciliation: { table: 'itemCode itemName place lot serial baseUnit opening incoming outgoing adjustments closing', list: 'itemName closing itemCode place lot serial opening incoming outgoing adjustments', card: 'itemCode itemName closing place lot serial opening incoming outgoing adjustments', extra: 'category' },
  movements: { table: 'recordId kind effectiveAt netAvailable itemCount sourcePlace destinationPlace', list: 'recordId kind effectiveAt netAvailable itemCount sourcePlace destinationPlace', card: 'recordId kind netAvailable effectiveAt itemCount sourcePlace destinationPlace', extra: 'activity touched availableIn availableOut note' },
  movementLines: { table: 'itemCode cover itemName recordId kind effectiveAt sourcePlace destinationPlace serial netAvailable', list: 'cover itemName netAvailable kind itemCode recordId effectiveAt sourcePlace destinationPlace serial', card: 'cover itemCode itemName netAvailable kind recordId effectiveAt sourcePlace destinationPlace serial', extra: 'activity lot category touched availableIn availableOut baseUnit note' },
  loans: { table: 'recordId member activity effectiveAt outstanding lent itemCount origin state', list: 'recordId state member activity effectiveAt outstanding lent itemCount origin', card: 'recordId state outstanding member activity effectiveAt lent itemCount origin', extra: 'dueOn dueState note' },
  loanLines: { table: 'itemCode cover itemName recordId effectiveAt activity member state origin serial outstanding lent', list: 'cover itemName lent state itemCode recordId effectiveAt activity member origin serial outstanding', card: 'cover itemCode itemName lent state recordId effectiveAt activity member origin serial outstanding', extra: 'dueOn dueState lot category baseUnit note' },
  counts: { table: 'recordId increase decrease difference effectiveAt', list: 'recordId increase decrease difference effectiveAt', card: 'recordId difference increase decrease effectiveAt', extra: 'lineCount note' },
  activities: { table: 'activity type from through archived movementCount loanCount', list: 'activity archived type from through movementCount loanCount', card: 'activity archived type from through movementCount loanCount' },
}

const groups: Record<Lens, string[]> = {
  locations: ['place', 'itemCode', 'lot', 'baseUnit', 'category', 'placeCodePath', 'placeLabel'],
  expiry: ['place', 'itemCode', 'lot', 'baseUnit', 'expiry', 'category', 'expiryMonth', 'placeCodePath', 'placeLabel'],
  damage: ['place', 'itemCode', 'lot', 'baseUnit', 'category', 'placeCodePath', 'placeLabel'],
  reconciliation: ['place', 'itemCode', 'lot', 'baseUnit', 'category', 'placeCodePath', 'placeLabel'],
  movements: ['siteDay', 'kind', 'activity', 'siteMonth'],
  loans: ['siteDay', 'state', 'dueState', 'member', 'activity', 'siteMonth'],
  counts: ['siteDay'], activities: ['type', 'archived'],
}

const groupLabels: Record<string, string> = {
  siteDay: '业务日期', siteMonth: '业务月份', place: '库位', placeCodePath: '库位路径', placeLabel: '库位名称',
}

export function lensDisplayKeys(view: Lens) {
  const variants = [lensDefaults[view], ...(view === 'loans' ? [lensDefaults.loanLines] : view === 'movements' ? [lensDefaults.movementLines] : [])]
  return [...new Set(variants.flatMap(variant => Object.values(variant).flatMap(list => list.split(' '))))]
}

export function lensSpec(view: Lens, query: ReportQuery) {
  const lines = query.layout === 'lines'
  const spec = lensDefaults[lines && view === 'loans' ? 'loanLines' : lines && view === 'movements' ? 'movementLines' : view]
  const document = ['loans', 'movements', 'counts', 'activities'].includes(view)
  const grain = { place: 'locationDetail', lot: 'lotDetail', serial: 'serialDetail' } as Record<string, string>
  const admitted = (key: string) => document || !grain[key] || query[grain[key]] === true
  const defaults: LayoutFields = {
    table: spec.table.split(' ').filter(admitted), list: spec.list.split(' ').filter(admitted), card: spec.card.split(' ').filter(admitted),
  }
  const keys = [...new Set([...defaults.table, ...defaults.list, ...defaults.card, ...(spec.extra?.split(' ') ?? []).filter(admitted)])]
  const registry = Object.fromEntries(keys.map(key => {
    const definition = fields[key] ?? column(key)
    const width = view === 'movements' || view === 'loans' ? documentWidths[key] : undefined
    return [key, {
      ...definition,
      ...(width === undefined ? {} : { width, min: Math.min(width, definition.min), flex: flexibleDocumentFields.includes(key) }),
      fields: document && !lines ? definition.fields.filter(field => field !== 'baseUnit') : definition.fields,
    }]
  }))
  const sortKeys = view === 'counts' ? ['effectiveAt', 'recordId'] : view === 'activities' ? ['from', 'activity', 'type']
    : keys.flatMap(key => key === 'place' ? ['place'] : key === 'cover' ? [] : [key])
      .filter(key => !['sourcePlace', 'destinationPlace', 'origin', 'remainingDays'].includes(key)
        && (!registry[key]?.numeric || ['itemCount', 'lineCount'].includes(key) || (Array.isArray(query.baseUnits) && query.baseUnits.length === 1 && (!document || lines))))
  const groupKeys = [...groups[view], ...(lines ? (view === 'loans' ? ['origin', 'category', 'itemCode', 'baseUnit']
    : ['sourcePlace', 'destinationPlace', 'category', 'itemCode', 'baseUnit']) : [])]
    .filter(key => admitted(key) && (!['placeCodePath', 'placeLabel'].includes(key) || query.locationDetail === true))
  const identity = view === 'activities' ? 'activity' : document && !lines ? 'recordId' : 'itemName'

  return {
    registry, defaults, keys, identity, sorts: sortKeys.map(key => ({ value: key, label: registry[key]?.label ?? key })),
    groups: groupKeys.map(key => ({ value: key, label: groupLabels[key] ?? fields[key]?.label ?? column(key).label })),
  }
}

export function lensColumns(view: Lens, query: ReportQuery, layout: BrowseLayout, preference: ColumnPreference<string>) {
  const spec = lensSpec(view, query)
  const defaults = spec.defaults[layout]
  return [...new Set([...preference.order, ...defaults, ...spec.keys])].filter(key => spec.keys.includes(key)
    && (key === spec.identity || (!preference.hidden.includes(key) && (defaults.includes(key) || preference.shown.includes(key)))))
}

export function lensQuery(view: Lens, query: ReportQuery): ReportQuery {
  const next = { ...reportDefaults(view), ...query }
  if (!next.q) next.searchFields = null
  if (next.placeIds) next.placeId = null
  if (next.kind && next.kinds) next.kind = null
  if (Array.isArray(next.kinds) && next.kinds.some(kind => kind !== 'issue')) next.purpose = null
  if (['locations', 'expiry', 'damage', 'reconciliation'].includes(view)) {
    if (next.lotId) next.lotDetail = true
    if (next.unitId) next.serialDetail = true
  }
  const spec = lensSpec(view, next)
  const defaults = reportDefaults(view)
  if (!spec.sorts.some(sort => sort.value === next.sort)) {
    next.sort = defaults.sort
    next.direction = defaults.direction
  }
  next.groupBy = Array.isArray(next.groupBy) ? next.groupBy.filter(key => spec.groups.some(group => group.value === key)).slice(0, 2) : []
  const fields = new Set(Object.values(spec.registry).flatMap(column => column.fields))
  next.columns = Array.isArray(next.columns) ? next.columns.filter(key => fields.has(key)) : null
  return next
}

export function lensCell(row: OperatorRow, definition: BrowseColumn, layout: BrowseLayout, key: string, units: Record<string, string>) {
  const value = row.cells[key]
  if (key === 'baseUnit' && typeof value === 'string') return units[value] ?? unitName(value)
  if (key === 'netAvailable') {
    const directed = (quantity: string, code?: string) => {
      const amount = `${decimal(quantity)}${code ? ` ${units[code] ?? unitName(code)}` : ''}`
      if (/^-/.test(quantity)) return `${amount} ↓`
      return quantity === '0' ? `${amount} →` : `+${amount} ↑`
    }
    if (Array.isArray(value) && value.every(part => 'quantity' in part)) return value.map(part => directed(part.quantity, part.baseUnit)).join('、')
    if (typeof value === 'string') return directed(value, typeof row.cells.baseUnit === 'string' ? row.cells.baseUnit : undefined)
  }
  if (Array.isArray(value) && value.every(part => 'quantity' in part)) return value.map(part => `${decimal(part.quantity)} ${units[part.baseUnit] ?? unitName(part.baseUnit)}`).join('、')
  if (typeof value === 'boolean') return value ? '是' : '否'
  if (definition.numeric === true && typeof value === 'string') {
    const unit = row.cells.baseUnit
    if (layout !== 'table' && typeof unit === 'string' && definition.fields.includes('baseUnit')) return `${decimal(value)} ${units[unit] ?? unitName(unit)}`
  }
  return definition.format?.(row, layout) ?? String(value ?? '—')
}
