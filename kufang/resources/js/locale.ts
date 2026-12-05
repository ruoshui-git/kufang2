export const siteZone = 'America/New_York'

const dateTime = new Intl.DateTimeFormat(['zh-CN', 'en'], {
  timeZone: siteZone,
  dateStyle: 'medium',
  timeStyle: 'medium',
  hourCycle: 'h23',
})

export function siteTime(instant: string) {
  return dateTime.format(new Date(instant))
}

export const units: Record<string, string> = { ea: '个' }
export const conditions = { fit: '完好', damaged: '损坏' }
export const expiries = { none: '无批次', valid: '有效', expired: '已过期', uncertain: '可能过期', unknown: '日期未知' }
export const kinds: Record<string, string> = {
  receipt: '入库', issue: '出库', transfer: '调拨', checkout: '借出', settlement: '借用结算',
  damage: '损坏登记', repair: '修复', count: '盘点', count_confirm: '盘点确认',
  opening: '期初库存', go_live: '库房启用', reverse: '冲销', correction: '更正',
  provenance: '凭证更正', custody_recovery: '收回物品', distribution: '发放', dispose: '处置', loss: '盘亏',
}

export function unitName(code: string) {
  return Object.hasOwn(units, code) ? units[code] : code
}

export function kindName(kind: string) {
  return Object.hasOwn(kinds, kind) ? kinds[kind] : '库存操作'
}
