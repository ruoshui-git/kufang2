import { unitName } from '../locale'

export const custodyStates = { never_stocked: '未入库', physical: '在库', on_loan: '借用保管', terminal: '已结束保管' }

export function detailUnitName(code: string, labels: Record<string, string>) {
  return Object.hasOwn(labels, code) ? labels[code] : unitName(code)
}
