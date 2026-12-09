import type { DraftKind } from './wire'

const prefix = 'kufang.draft.'
export const recoveryAccountKey = prefix + 'account'

export function draftRecoveryKey(account: string, kind: string, id: string) {
  return `${prefix}${account}.${kind}.${id}`
}

export function clearDraftRecovery() {
  try {
    for (const key of Object.keys(localStorage)) {
      if (key.startsWith(prefix)) localStorage.removeItem(key)
    }
  } catch {
    // The browser can disable site storage.
  }
}

export function setDraftRecoveryAccount(account: string | null) {
  try {
    if (localStorage.getItem(recoveryAccountKey) === account) return
    clearDraftRecovery()
    if (account) localStorage.setItem(recoveryAccountKey, account)
  } catch {
    // A storage restriction does not prevent server drafts.
  }
}

export function recoverDraft(key: string): unknown {
  try {
    return JSON.parse(localStorage.getItem(key) ?? 'null')
  } catch {
    return null
  }
}

export function storeDraftRecovery(key: string, value: unknown) {
  try {
    if (value === undefined) localStorage.removeItem(key)
    else localStorage.setItem(key, JSON.stringify(value))
  } catch {
    // Server saves remain available when the browser storage quota is exhausted.
  }
}

const newEditor: Partial<Record<DraftKind, string>> = {
  receipt: '/movements/new/receipt',
  transfer: '/movements/new/transfer',
  issue: '/movements/new/issue',
  damage: '/movements/new/damage',
  checkout: '/loans/new',
  settlement: '/settlements/new',
  count: '/counts/new',
}

export function draftRecoveryEntries(account: string, kinds: readonly DraftKind[]) {
  const entries: { id: string; kind: DraftKind; href: string; saved: boolean }[] = []
  try {
    if (localStorage.getItem(recoveryAccountKey) !== account) return entries
    const keys = Object.keys(localStorage)
    for (const kind of kinds) {
      const base = draftRecoveryKey(account, kind, '')
      for (const key of keys) {
        if (!key.startsWith(base)) continue
        const id = key.slice(base.length)
        if (!/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(id)) continue
        const candidate = recoverDraft(key) as { id?: string; baseVersion?: number } | null
        if (candidate?.id !== id) continue
        if (Number.isInteger(candidate.baseVersion) && candidate.baseVersion! > 0) {
          entries.push({ id, kind, href: `/drafts/${id}`, saved: true })
          continue
        }
        if (candidate.baseVersion !== 0) continue
        const pointer = keys.find(entry => (entry === base + 'new' || entry.startsWith(base + 'new.')) && recoverDraft(entry) === id)
        if (!pointer) continue
        const source = pointer.slice((base + 'new.').length)
        const event = /^(?:checkout\.)?([1-9][0-9]{0,18})$/.exec(source)?.[1]
        const href = !source ? newEditor[kind]
          : kind === 'correction' && event ? `/events/${event}/correct`
            : kind === 'settlement' && event ? `/loans/${event}/settle` : undefined
        if (href) entries.push({ id, kind, href, saved: false })
      }
    }
  } catch {
    // Recovery is optional when browser storage is restricted.
  }
  return entries
}
