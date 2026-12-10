export type PrintJob = { id: string; status: 'queued' | 'ready' | 'failed'; errorCode?: string | null }

function key(account: string) {
  return `kufang.print-jobs.${account}`
}

export function printJobIds(account: string): string[] {
  try {
    const value: unknown = JSON.parse(sessionStorage.getItem(key(account)) ?? '[]')
    return Array.isArray(value) ? value.filter(id => typeof id === 'string' && /^[0-9a-f-]{36}$/i.test(id)).slice(0, 8) : []
  } catch {
    return []
  }
}

export function rememberPrintJob(account: string, id: string) {
  try {
    const ids = [...new Set([id, ...printJobIds(account)])].slice(0, 8)
    sessionStorage.setItem(key(account), JSON.stringify(ids))
  } catch {
    // Queued jobs still work if browser storage is unavailable.
  }
}

export function forgetPrintJob(account: string, id: string) {
  try {
    sessionStorage.setItem(key(account), JSON.stringify(printJobIds(account).filter(candidate => candidate !== id)))
  } catch {
    // This browser session may have storage disabled.
  }
}
