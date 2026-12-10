export type InboxEntry = {
  id: string
  kind: 'movement' | 'correction' | 'count' | 'export' | 'digest'
  createdAt: string
  readAt: string | null
  title: string
  body: string
  href: string
}

export type InboxPage = { rows: InboxEntry[]; nextCursor: string | null; unreadCount: number }
export type OperatorInboxPage = InboxPage & { kindCounts: { kind: InboxEntry['kind']; count: number }[] }
export const inboxKinds: Record<InboxEntry['kind'], string> = {
  movement: '库存流动', correction: '库存更正', count: '盘点', export: '导出', digest: '效期提醒',
}
export type NotificationPreferences = { pushEvents: boolean; dailyExpiryDigest: boolean }
export type PushDevice = { id: string; label: string; enabled: boolean }
export type PushConfiguration = { available: boolean; publicKey: string | null }
