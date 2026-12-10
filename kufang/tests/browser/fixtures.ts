import { execFile } from 'node:child_process'
import { argon2Sync, randomBytes, randomUUID } from 'node:crypto'
import { isAbsolute } from 'node:path'
import { promisify } from 'node:util'
import { expect, request } from '@playwright/test'
import type { APIRequestContext, Locator, Page } from '@playwright/test'
import { Client } from 'pg'
import type { BrowserEndpoint } from './endpoints.ts'
import type { Count, Draft, Loan, LoginResult, Posted, ReportData } from '../../resources/js/wire.ts'

const execFileAsync = promisify(execFile)
export const gateClass = 1345536257
export const lampName = '合成测试灯具'
export const bowlName = '合成测试碗'
export const receiptNote = '合成入库审核备注'
export const transferNote = '合成调拨审核备注'
export const roomLabel = '合成测试库房'
export const destinationLabel = '合成入库库位'
export const countNote = '合成盘点相符'
export const boxUnit = 'syn-box'
export const synthetic = process.env.BROWSER_SYNTHETIC === '1'
let browserEndpoint: BrowserEndpoint | undefined

export function setBrowserEndpoint(endpoint?: BrowserEndpoint) {
  browserEndpoint = endpoint
}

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
  const dsn = browserEndpoint?.seedDsn ?? process.env.SEED_DSN
  if (!dsn) throw new Error('Set SEED_DSN to the disposable engine fixture-owner PostgreSQL URL.')
  const url = new URL(dsn)
  if (!['postgres:', 'postgresql:'].includes(url.protocol)
      || !['127.0.0.1', 'localhost', '[::1]'].includes(url.hostname)
      || !url.port || url.pathname.length < 2 || url.search || url.hash) {
    throw new Error('The fixture database URL requires a loopback host, explicit port and database.')
  }

  const client = new Client({
    connectionString: dsn,
    application_name: 'kufang-m1-browser-fixture',
    connectionTimeoutMillis: 4_000,
    statement_timeout: 6_000,
  })
  await client.connect()
  return client
}

export async function wire<T>(context: APIRequestContext, path: string, options: {
  method?: 'GET' | 'POST' | 'PUT' | 'DELETE'
  origin?: string
  csrf?: string
  data?: object
  status?: number
} = {}): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' }
  if (options.origin) headers.Origin = options.origin
  if (options.csrf) headers['X-CSRF-Token'] = options.csrf
  if (['PUT', 'POST'].includes(options.method ?? '') && path !== '/session') headers['Idempotency-Key'] = randomUUID()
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

export function makeIdentities() {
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
  return { tag, principal, outsider, temple, origin, destination, countPlace, lamp, bowl, memberId }
}

async function seedIdentities() {
  const seed = makeIdentities()
  const { tag, principal, outsider, temple, origin, destination, countPlace, lamp, bowl, memberId } = seed
  const owner = await connectFixtureDb()
  try {
    await owner.query('BEGIN')
    await owner.query("INSERT INTO kufang.unit VALUES ('ea', '个', 0), ($1, '箱', 0) ON CONFLICT DO NOTHING", [boxUnit])
    for (const actor of [principal, outsider]) {
      await owner.query('INSERT INTO kufang.account (id,login,password_hash) VALUES ($1,$2,$3)',
        [actor.accountId, actor.login, passwordHash(actor.password)])
    }
    await owner.query(
      "INSERT INTO kufang.place (id,code,label,kind,storable) VALUES ($1,$2,$3,'temple',false)",
      [temple, `SYN-BROWSER-${tag}`, roomLabel],
    )
    for (const [room, code, label] of [[origin, 'ORIGIN', '合成起始库位'], [destination, 'DESTINATION', destinationLabel], [countPlace, 'COUNT', '合成盘点库位']] as const) {
      await owner.query(
        `INSERT INTO kufang.place (id,parent_id,room_id,code,label,kind,storable,phase,live_at)
         VALUES ($1,$2,$1,$3,$4,'room',true,'live','2026-08-01T00:00:00Z')`,
        [room, temple, code, label],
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
    await owner.query('INSERT INTO kufang.conversion VALUES ($1,$2,10)', [bowl, boxUnit])
    await owner.query("INSERT INTO kufang.member (id,display_name) VALUES ($1,'合成借用人')", [memberId])
    await owner.query('COMMIT')
  } finally {
    await owner.end()
  }
  return seed
}

export async function runFixtureWorker(jobId: string) {
  const wrapper = process.env.ENGINE_RUN
  if (!wrapper || !isAbsolute(wrapper)) {
    throw new Error('Set ENGINE_RUN to the absolute disposable engine wrapper supporting worker-once JOB_ID.')
  }
  const env = { ...process.env }
  if (browserEndpoint) {
    env.KUFANG_STACK = browserEndpoint.stack
    env.P3A_HTTP_PORT = browserEndpoint.httpPort
    env.P3A_DB_PORT = browserEndpoint.dbPort
    env.KUFANG_PUBLIC_ORIGIN = browserEndpoint.baseURL
    // The launcher derives these from the worker's port and Compose project.
    delete env.KUFANG_NETWORK_PREFIX
    delete env.KUFANG_TRUSTED_PROXIES
    delete env.KUFANG_PROXY_PORT
    delete env.KUFANG_TLS_PROXY_PORT
  }
  await execFileAsync(wrapper, ['worker-once', jobId], { env, timeout: 25_000 })
}

async function generateReport(reportId: string) {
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
  await runFixtureWorker(jobId)
}

export async function seedReport(context: APIRequestContext, placeId: string, login: LoginResult, origin: string) {
  const queued = await wire<{ id: string; status: 'queued' }>(context, '/reports', {
    method: 'POST', data: { filters: { placeId } }, status: 202, csrf: login.csrfToken, origin,
  })
  if (!synthetic) await generateReport(queued.id)
  const report = await wire<ReportData>(context, `/reports/${queued.id}`)
  expect(report.status, 'The report is ready after worker-once').toBe('ready')
  return report
}

export async function seedScenario(baseURL: string, includeWorkflows: boolean) {
  const seed = synthetic ? makeIdentities() : await seedIdentities()
  if (synthetic) {
    const registration = await request.newContext({ baseURL })
    try {
      expect((await registration.post('/__fixture/seed', { data: seed })).status()).toBe(201)
    } finally {
      await registration.dispose()
    }
  }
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
        { ...line(bowl, '2'), to: origin },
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
        qty: '2', reason: countNote,
      }],
    })
    return { seed, receipt, draft, workflows: { transfer, loan, count } }
  } finally {
    await context.dispose()
  }
}

export async function chooseMenuOption(page: Page, menu: Locator, name: string | RegExp) {
  await menu.click()
  const id = await menu.getAttribute('aria-controls')
  if (!id) throw new Error('Editor menu has no controlled listbox.')
  await page.locator(`[id="${id}"]`).getByRole('option', { name, exact: typeof name === 'string' }).click()
}

export async function openEditorDisclosure(page: Page, name: string | RegExp) {
  const disclosure = page.getByRole('button', { name, exact: typeof name === 'string' })
  if (await disclosure.getAttribute('aria-expanded') === 'false') await disclosure.click()
  await expect(disclosure).toHaveAttribute('aria-expanded', 'true')
  const id = await disclosure.getAttribute('aria-controls')
  if (!id) throw new Error('Editor disclosure has no controlled section.')
  return page.locator(`[id="${id}"]`)
}

export async function showSupplementaryRecords(page: Page) {
  return openEditorDisclosure(page, /^补充记录/)
}

export function fixtureOrigin(baseURL?: string) {
  if (!baseURL) throw new Error('Playwright baseURL is missing.')
  return new URL(baseURL).origin
}

export function pdfFixture() {
  const objects = [
    '<< /Type /Catalog /Pages 2 0 R >>',
    '<< /Type /Pages /Count 1 /Kids [3 0 R] >>',
    '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 160 80] /Resources << >> /Contents 4 0 R /Annots [5 0 R] >>',
    '<< /Length 20 >>\nstream\n0 0 50 30 re 0.5 g f\nendstream',
    '<< /Type /Annot /Subtype /Link /Rect [0 0 50 30] /A << /S /URI /URI (https://example.invalid/media-preview) >> >>',
  ]
  let bytes = '%PDF-1.7\n'
  const offsets = [0]
  for (const [i, object] of objects.entries()) {
    offsets.push(bytes.length)
    bytes += `${i + 1} 0 obj\n${object}\nendobj\n`
  }
  const xref = bytes.length
  bytes += `xref\n0 ${offsets.length}\n0000000000 65535 f \n`
  for (const offset of offsets.slice(1)) bytes += `${String(offset).padStart(10, '0')} 00000 n \n`
  return Buffer.from(bytes + `trailer\n<< /Size ${offsets.length} /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`)
}
