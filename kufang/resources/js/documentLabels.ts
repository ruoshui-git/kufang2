const documentNames: Record<string, string> = {
  receipt: '入库单', issue: '出库单', transfer: '调拨单', checkout: '借出单', distribution: '出库单',
  settle: '归还结算单', settlement: '归还结算单', count: '盘点单', damage: '损坏登记单',
  repair: '修复单', dispose: '处置单', loss: '盘亏单', stock_loss: '盘亏单',
  reverse: '撤销单', correction: '更正单', provenance: '补充说明单', custody_recovery: '收回单',
  opening: '期初单', opening_declaration: '期初单',
}

export function documentTitle(kind: string) {
  return documentNames[kind] ?? '业务单据'
}
