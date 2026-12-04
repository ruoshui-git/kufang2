import { execFile } from 'node:child_process'
import { argon2Sync, randomBytes, randomUUID } from 'node:crypto'
import { isAbsolute } from 'node:path'
import { promisify } from 'node:util'
import { expect, request } from '@playwright/test'
import type { APIRequestContext } from '@playwright/test'
import { Client } from 'pg'
import type { Count, Draft, Loan, LoginResult, Posted, ReportData } from '../src/wire'

const execFileAsync = promisify(execFile)
export const gateClass = 1345536257
export const lampName = 'Synthetic browser lamp'
export const bowlName = 'Synthetic browser bowl'
export const receiptNote = 'Synthetic receipt review canary'
export const transferNote = 'Synthetic transfer review canary'

function passwordHash(password: string) {
  const salt = randomBytes(16)
  const hash = argon2Sync('argon2id', {
    message: password,
    nonce: salt,
    parallelism: 1,
    tagLength: 32,
    memory: 19 * 1024,
    passes: 2,
  })
  const base64 = (bytes: Buffer) => bytes.toString('base64').replace(/=+$/, '')
  return `$argon2id$v=19$m=19456,t=2,p=1$${base64(salt)}$${base64(hash)}`
}

export async function connectFixtureDb() {
  const dsn = process.env.P3B_BROWSER_SEED_DSN
  if (!dsn) throw new Error('Set P3B_BROWSER_SEED_DSN to the disposable engine fixture-owner PostgreSQL URL.')
  const url = new URL(dsn)
  if (!['postgres:', 'postgresql:'].includes(url.protocol)
      || !['127.0.0.1', 'localhost', '[::1]'].includes(url.hostname)
      || !url.port || url.pathname.length < 2 || url.search || url.hash) {
    throw new Error('The fixture database URL requires a loopback host, explicit port and database.')
  }

  const client = new Client({
    connectionString: dsn,
    application_name: 'kufang-p3b-browser-fixture',
    connectionTimeoutMillis: 4_000,
    statement_timeout: 6_000,
  })
  await client.connect()
  return client
}

export async function wire<T>(context: APIRequestContext, path: string, options: {
  method?: 'GET' | 'POST' | 'DELETE'
  origin?: string
  csrf?: string
  data?: object
  status?: number
} = {}): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' }
  if (options.origin) headers.Origin = options.origin
  if (options.csrf) headers['X-CSRF-Token'] = options.csrf
  if (options.method === 'POST' && path !== '/session') headers['Idempotency-Key'] = randomUUID()
  const response = await context.fetch(`/api/v1${path}`, {
    method: options.method ?? 'GET',
    data: options.data,
    headers,
    maxRedirects: 0,
    timeout: 10_000,
  })
  expect(response.status(), `${options.method ?? 'GET'} ${path}`).toBe(options.status ?? 200)
  const payload = await response.json()
  return options.status && options.status >= 400 ? payload.error : payload.data
}

async function seedIdentities() {
  const tag = randomBytes(6).toString('hex')
  const principal = {
    accountId: randomUUID(),
    login: `synthetic-browser-${tag}`,
    password: `synthetic-${randomBytes(18).toString('base64url')}`,
  }
  const outsider = {
    accountId: randomUUID(),
    login: `synthetic-outsider-${tag}`,
    password: `synthetic-${randomBytes(18).toString('base64url')}`,
  }
  const temple = randomUUID()
  const origin = randomUUID()
  const destination = randomUUID()
  const countPlace = randomUUID()
  const lamp = randomUUID()
  const bowl = randomUUID()
  const memberId = randomUUID()
  const owner = await connectFixtureDb()
  try {
    await owner.query('BEGIN')
    await owner.query("INSERT INTO kufang.unit VALUES ('ea', 'Each', 0) ON CONFLICT DO NOTHING")
    for (const actor of [principal, outsider]) {
      await owner.query('INSERT INTO kufang.account (id,login,password_hash) VALUES ($1,$2,$3)',
        [actor.accountId, actor.login, passwordHash(actor.password)])
    }
    await owner.query(
      "INSERT INTO kufang.place (id,code,label,kind,storable) VALUES ($1,$2,'Synthetic browser temple','temple',false)",
      [temple, `SYN-BROWSER-${tag}`],
    )
    for (const [room, label] of [[origin, 'Origin'], [destination, 'Destination'], [countPlace, 'Count']] as const) {
      await owner.query(
        `INSERT INTO kufang.place (id,parent_id,room_id,code,label,kind,storable,phase,live_at)
         VALUES ($1,$2,$1,$3,$4,'room',true,'live','2026-08-01T00:00:00Z')`,
        [room, temple, label, `Synthetic ${label.toLowerCase()} room`],
      )
    }
    await owner.query(
      `INSERT INTO kufang.capability (account_id,name,place_id,mode)
       SELECT $1,name,$2,'direct' FROM unnest($3::text[]) AS name`,
      [principal.accountId, temple, ['read', 'receipt', 'transfer', 'lend', 'settle', 'count', 'report']],
    )
    await owner.query("INSERT INTO kufang.capability VALUES ($1,'catalog_read',NULL,'direct')", [principal.accountId])
    for (const [item, name, code] of [[lamp, lampName, 'LAMP'], [bowl, bowlName, 'BOWL']]) {
      await owner.query("INSERT INTO kufang.item (id,name,base_unit,tracking) VALUES ($1,$2,'ea','none')", [item, name])
      await owner.query('INSERT INTO kufang.item_code VALUES ($1,$2,true)', [`SYN-${code}-${tag.toUpperCase()}`, item])
    }
    await owner.query("INSERT INTO kufang.member (id,display_name) VALUES ($1,'Synthetic browser borrower')", [memberId])
    await owner.query('COMMIT')
  } finally {
    await owner.end()
  }
  return { principal, outsider, origin, destination, countPlace, lamp, bowl, memberId }
}

async function generateReport(reportId: string) {
  const wrapper = process.env.P3B_ENGINE_RUN
  if (!wrapper || !isAbsolute(wrapper)) {
    throw new Error('Set P3B_ENGINE_RUN to the absolute disposable engine wrapper supporting worker-once JOB_ID.')
  }

  const owner = await connectFixtureDb()
  let jobId: string
  try {
    const result = await owner.query<{ id: string }>(
      'SELECT id::text AS id FROM kufang.outbox WHERE report_id = $1', [reportId],
    )
    const job = result.rows[0]
    if (result.rows.length !== 1 || !job) throw new Error('Expected one report export job for the fixture.')
    jobId = job.id
  } finally {
    await owner.end()
  }
  await execFileAsync(wrapper, ['worker-once', jobId], { timeout: 25_000 })
}

export async function seedReport(context: APIRequestContext, placeId: string, login: LoginResult, origin: string) {
  const queued = await wire<{ id: string; status: 'queued' }>(context, '/reports', {
    method: 'POST', data: { filters: { placeId } }, status: 202, csrf: login.csrfToken, origin,
  })
  await generateReport(queued.id)
  const report = await wire<ReportData>(context, `/reports/${queued.id}`)
  expect(report.status, 'The report is ready after worker-once').toBe('ready')
  return report
}

export async function seedScenario(baseURL: string, includeWorkflows: boolean) {
  const seed = await seedIdentities()
  const context = await request.newContext({ baseURL })
  try {
    const { csrfToken } = await wire<LoginResult>(context, '/session', {
      method: 'POST', origin: baseURL, data: { login: seed.principal.login, password: seed.principal.password },
    })
    function post<T>(path: string, data: object, status = 201) {
      return wire<T>(context, path, { method: 'POST', data, status, csrf: csrfToken, origin: baseURL })
    }
    function line(itemId: string, qty: string) {
      return { itemId, entryUnit: 'ea', qty, allocations: [{ lotId: null, unitId: null, qty }] }
    }
    const { origin, destination, countPlace, lamp, bowl, memberId } = seed
    const receipt = await post<Posted>('/receipts', {
      effectiveAt: null, lines: [
        { ...line(lamp, '8'), to: origin },
        { ...line(bowl, '3'), to: origin },
        { ...line(bowl, '2'), to: countPlace },
      ],
    })
    const draft = await post<Draft>('/drafts', {
      id: randomUUID(), kind: 'receipt',
      input: { effectiveAt: null, note: receiptNote, lines: [{ ...line(lamp, '2'), to: origin }] },
    })
    if (!includeWorkflows) return { seed, receipt, draft, workflows: null }

    const transfer = await post<Draft>('/drafts', {
      id: randomUUID(), kind: 'transfer',
      input: {
        effectiveAt: null, note: transferNote,
        lines: [{ ...line(lamp, '1'), condition: 'fit', from: origin, to: destination }],
      },
    })
    const checkout = await post<Posted>('/loans', {
      effectiveAt: null, memberId,
      lines: [{ ...line(lamp, '3'), from: origin, loanAllocationIds: [randomUUID()] }],
    })
    const loan = await wire<Loan>(context, `/loans/${checkout.eventId}`)
    const count = await post<Count>('/counts', {
      id: randomUUID(), observedAt: null, placeIds: [countPlace],
      observations: [{
        key: { placeId: countPlace, itemId: bowl, lotId: null, unitId: null, condition: 'fit' },
        qty: '2', reason: 'Synthetic matching observation',
      }],
    })
    return { seed, receipt, draft, workflows: { transfer, loan, count } }
  } finally {
    await context.dispose()
  }
}

export function fixtureOrigin(baseURL?: string) {
  if (!baseURL) throw new Error('Playwright baseURL is missing.')
  return new URL(baseURL).origin
}
