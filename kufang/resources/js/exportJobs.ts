import { ApiError, errorMessage } from './api'

export type ExportFormat = 'xlsx' | 'csv' | 'pdf'
export type ExportStatus = 'queued' | 'running' | 'ready' | 'failed'
export type ExportTotals = {
  rowCount: string
  recordCount?: string
  lineCount?: string
  itemCount?: string
  placeCount?: string
  movementCount?: string
  loanCount?: string
  byUnit: Array<{ baseUnit: string; quantities: Record<string, string> }>
}

export type ExportJob = {
  id: string
  status: ExportStatus
  progress: number
  attempt: number
  errorCode: string | null
  manifest: {
    query: { view: string; query: Record<string, unknown>; format: ExportFormat; archive: object | null }
    asOf: string
    rowCount: string
    digest: string
    summaryDigest?: string
  } | null
  totals: ExportTotals | null
  downloadUrl: string | null
  summaryUrl: string | null
  retryOf: string | null
}
export type ExportListData = { rows: ExportJob[]; nextCursor: string | null }
export type ExportPreview = {
  asOf: string
  query: Record<string, string | boolean | number | string[] | null>
  columns: { key: string; label: string; type: string }[]
  restrictions: { key: string; label: string; value: unknown }[]
  rows: { id: unknown; cells: Record<string, string | boolean | number | null> }[]
  totals: ExportTotals
  formatLimits?: Record<ExportFormat, number>
  scopeNarrower?: boolean
}
export const exportStatuses: Record<ExportStatus, string> = {
  queued: '等待生成', running: '正在生成', ready: '可下载', failed: '生成失败',
}
export const exportMetrics: Record<string, string> = {
  available: '可用', loaned: '借出', damaged: '损坏', total: '合计', onHand: '在库',
  lent: '借出', outstanding: '未归还', touched: '流动数量', netAvailable: '可用变化',
  difference: '盘点差异', opening: '期初', incoming: '入库', outgoing: '出库',
  adjustments: '调整', closing: '期末',
  availableIn: '可用增加', availableOut: '可用减少', increase: '盘盈', decrease: '盘亏',
}
export const exportViews: Record<string, string> = {
  stock: '库存', expiry: '效期', locations: '库位', damage: '损坏', loans: '借用',
  movements: '流动记录', counts: '盘点', activities: '活动', reconciliation: '库存对账',
}

export function exportError(code: string) {
  if (code === 'LIMIT') return '超出导出大小或精度限制。请缩小范围，或选用 CSV 或 PDF 保留精确数量。'
  if (code === 'UNAUTHENTICATED') return '发起导出的会话已失效。请重新登录后再试。'
  return errorMessage(new ApiError(0, code))
}

export function pendingExport(job: ExportJob) {
  return job.status === 'queued' || job.status === 'running'
}

export function restrictionText(value: unknown): string {
  if (Array.isArray(value)) return value.map(restrictionText).join('、')
  if (typeof value === 'boolean') return value ? '是' : '否'
  return typeof value === 'string' || typeof value === 'number' ? String(value) : '—'
}
