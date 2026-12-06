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
export type NotificationPreferences = { pushEvents: boolean; dailyExpiryDigest: boolean }
export type PushDevice = { id: string; label: string; enabled: boolean }
export type PushConfiguration = { available: boolean; publicKey: string | null }
