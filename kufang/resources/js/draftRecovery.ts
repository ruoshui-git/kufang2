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
