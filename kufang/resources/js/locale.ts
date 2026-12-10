export const siteZone = 'America/New_York'

const dateTime = new Intl.DateTimeFormat(['zh-CN', 'en'], {
  timeZone: siteZone,
  dateStyle: 'medium',
  timeStyle: 'long',
  hourCycle: 'h23',
})

export function siteTime(instant: string) {
  return dateTime.format(new Date(instant))
}

const civilTime = new Intl.DateTimeFormat('sv-SE', {
  timeZone: siteZone, year: 'numeric', month: '2-digit', day: '2-digit',
  hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
})
const siteOffset = new Intl.DateTimeFormat('en-US', { timeZone: siteZone, timeZoneName: 'longOffset' })

export function siteCivil(instant: string) {
  return civilTime.format(new Date(instant)).replace(' ', 'T')
}

export function listDate(value: string, showTime: boolean | 'seconds' = false) {
  if (/^\d{4}-\d{2}-\d{2}$/.test(value)) return value
  const civil = siteCivil(value)
  if (!showTime) return civil.slice(0, 10)
  const end = showTime === 'seconds' && !civil.endsWith(':00') ? 19 : 16
  return civil.slice(0, end).replace('T', ' ')
}

export function siteCutoffTime(value: string) {
  const instant = Date.parse(value)
  if (!Number.isFinite(instant)) return '—'
  const repeated = siteCivilCandidates(siteCivil(value)).length > 1
  const offset = repeated ? siteOffset.formatToParts(instant).find(part => part.type === 'timeZoneName')?.value : undefined
  return `${listDate(value, 'seconds')}${offset ? ` ${offset.replace('GMT', 'UTC')}` : ''}（纽约时间）`
}

export function siteInstant(value: string) {
  const full = value.length === 16 ? `${value}:00` : value
  if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/.test(full)) return null

  return siteCivilCandidates(full)[0] ?? null
}

function siteCivilCandidates(full: string) {
  const target = Date.parse(`${full}Z`)
  if (!Number.isFinite(target)) return []
  const matches = new Set<string>()
  for (const days of [-1, 1]) {
    const sample = target + days * 86_400_000
    const offset = Date.parse(`${siteCivil(new Date(sample).toISOString())}Z`) - sample
    const result = new Date(target - offset).toISOString()
    if (siteCivil(result) === full) matches.add(result)
  }
  return [...matches]
}

export const units: Record<string, string> = { ea: '个' }
export const conditions = { fit: '完好', damaged: '损坏' }
export const expiries = { none: '无批次', valid: '有效', expired: '已过期', uncertain: '可能过期', unknown: '日期未知' }
export const kinds: Record<string, string> = {
  receipt: '入库', issue: '出库', transfer: '调拨', checkout: '借出', settle: '借用结算', settlement: '借用结算',
  damage: '损坏登记', repair: '修复', count: '盘点',
  opening: '期初库存', opening_declaration: '启用期初库存', reverse: '冲销', correction: '更正',
  provenance: '凭证更正', custody_recovery: '收回物品', distribution: '发放', dispose: '处置', loss: '盘亏',
}

export function unitName(code: string, labels?: Record<string, string>) {
  if (labels && Object.hasOwn(labels, code)) return labels[code]
  return Object.hasOwn(units, code) ? units[code] : code
}

export function kindName(kind: string) {
  return Object.hasOwn(kinds, kind) ? kinds[kind] : '库存操作'
}

export const recordStates = { draft: '草稿', posted: '已入账', cancelled: '已撤销', corrected: '已更正' }
