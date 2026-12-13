import { readFileSync } from 'node:fs'

export type BrowserEndpoint = {
  baseURL: string
  seedDsn: string
  stack: string
  httpPort: string
  dbPort: string
}

export function browserEndpoints(): BrowserEndpoint[] | undefined {
  const path = process.env.BROWSER_WORKER_CONFIG
  if (!path) return undefined
  const endpoints: BrowserEndpoint[] = JSON.parse(readFileSync(path, 'utf8'))
  if (!Array.isArray(endpoints) || endpoints.length < 2
      || new Set(endpoints.map(endpoint => endpoint.baseURL)).size !== endpoints.length
      || new Set(endpoints.map(endpoint => endpoint.seedDsn)).size !== endpoints.length
      || new Set(endpoints.map(endpoint => endpoint.stack)).size !== endpoints.length) {
    throw new Error('Each browser worker requires a distinct disposable endpoint.')
  }
  for (const endpoint of endpoints) {
    if (!/^kufang2-m[78]-[a-z0-9_-]+$/.test(endpoint.stack)
        || !/^838[0-9]$/.test(endpoint.httpPort) || !/^838[0-9]$/.test(endpoint.dbPort)
        || endpoint.baseURL !== `http://127.0.0.1:${endpoint.httpPort}`) {
      throw new Error('Browser workers require milestone loopback fixture endpoints.')
    }
    const dsn = new URL(endpoint.seedDsn)
    if (dsn.protocol !== 'postgresql:' || dsn.hostname !== '127.0.0.1'
        || dsn.port !== endpoint.dbPort || dsn.username !== 'fixture_owner'
        || dsn.pathname !== '/kufang' || dsn.search || dsn.hash) {
      throw new Error('Browser worker fixture credentials must target its own database port.')
    }
  }
  return endpoints
}
