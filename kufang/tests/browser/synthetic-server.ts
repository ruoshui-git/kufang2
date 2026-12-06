// A disposable Inertia/wire fixture for running the UI suite before the engine is available.
import { createHash, randomBytes, randomUUID } from 'node:crypto'
import { readFile, stat } from 'node:fs/promises'
import { createServer, type IncomingMessage, type ServerResponse } from 'node:http'
import { extname, resolve, sep } from 'node:path'
import { setTimeout } from 'node:timers/promises'
import type {
  Count, Draft, HoldingRow, ItemOption, Loan, LoginResult, PlaceOption, Posted, ReportData, Session,
} from '../../resources/js/wire.ts'
import type { LoanAllocationOption } from '../../resources/js/loanCount.ts'
import { bowlName, boxUnit, destinationLabel, lampName, roomLabel, type makeIdentities } from './fixtures.ts'

if (process.env.BROWSER_SYNTHETIC !== '1') throw new Error('Enable BROWSER_SYNTHETIC to serve test fixtures.')
const baseURL = 'http://127.0.0.1:8311'
const publicRoot = resolve('public')
const manifestText = await readFile(resolve(publicRoot, 'build/manifest.json'), 'utf8')
const entry = JSON.parse(manifestText)['resources/js/app.ts'] as { file: string; css: string[] }
const version = createHash('sha256').update(manifestText).digest('hex')
const instant = '2026-12-04T17:00:00.000000Z'
const reportCsv = '"合成报表"\n'

type Identity = ReturnType<typeof makeIdentities>
type Scenario = {
  seed: Identity
  items: ItemOption[]
  places: PlaceOption[]
  holdings: HoldingRow[]
  drafts: Map<string, Draft>
  loans: Map<string, Loan>
  counts: Map<string, Count>
  events: Map<string, Posted>
  reports: Map<string, ReportData>
  receipts: Map<string, unknown>
  denyOrigin: boolean
  nextEvent: number
}
const scenarios: Scenario[] = []
const sessions = new Map<string, { login: LoginResult; scenario: Scenario }>()
const barriers = new Map<string, { release: boolean }>()

function scenario(seed: Identity): Scenario {
  const items = [
    { id: seed.bowl, name: bowlName, code: `SYN-BOWL-${seed.tag}`, baseUnit: 'ea', entryUnits: ['ea', boxUnit] },
    { id: seed.lamp, name: lampName, code: `SYN-LAMP-${seed.tag}`, baseUnit: 'ea', entryUnits: ['ea'] },
  ]
  const places = [
    { id: seed.temple, label: roomLabel, code: 'SYN', parentId: null, selectable: false },
    { id: seed.origin, label: '合成起始库位', code: 'ORIGIN', parentId: seed.temple, selectable: true },
    { id: seed.destination, label: destinationLabel, code: 'DESTINATION', parentId: seed.temple, selectable: true },
    { id: seed.countPlace, label: '合成盘点库位', code: 'COUNT', parentId: seed.temple, selectable: true },
  ]
  return {
    seed, items, places, holdings: [], drafts: new Map(), loans: new Map(), counts: new Map(),
    events: new Map(), reports: new Map(), receipts: new Map(), denyOrigin: false, nextEvent: 0,
  }
}

function send(res: ServerResponse, status: number, text = '', headers = {}) {
  res.writeHead(status, headers).end(text)
}

function json(res: ServerResponse, status: number, data: unknown, headers = {}) {
  send(res, status, JSON.stringify(data), { 'Content-Type': 'application/json', ...headers })
}

function error(res: ServerResponse, status: number, code: string, field: string | null = null) {
  json(res, status, { error: { code, field } })
}

async function readBody(req: IncomingMessage) {
  let content = ''
  for await (const chunk of req) content += chunk
  return content ? JSON.parse(content) : {}
}

async function control(req: IncomingMessage, res: ServerResponse, url: URL) {
  if (url.pathname === '/__fixture/ready') return send(res, 200)
  if (url.pathname === '/__fixture/seed' && req.method === 'POST') {
    scenarios.push(scenario(await readBody(req)))
    return send(res, 201)
  }
  if (url.pathname === '/__fixture/deny-origin' && req.method === 'POST') {
    const { accountId } = await readBody(req)
    const data = scenarios.find(test => test.seed.principal.accountId === accountId)
    if (!data) return send(res, 404)
    data.denyOrigin = true
    return send(res, 204)
  }
  if (url.pathname === '/__fixture/barrier') {
    const barrier = barriers.get(url.searchParams.get('gate') ?? '')
    if (!barrier) return send(res, 404)
    if (req.method === 'POST') barrier.release = true
    return send(res, 200)
  }
  send(res, 404)
}

function postEvent(data: Scenario, kind: string, placeIds: string[], lineCount: number): Posted {
  const eventId = String(++data.nextEvent)
  const event = {
    eventId, kind, placeIds, lineCount, businessDate: '2026-12-04', effectiveAt: instant, recordedAt: instant,
    originalId: null, loanAllocationIds: [], expiredLotIds: [], attachmentIds: [],
  }
  data.events.set(eventId, event)
  return event
}

function browse(data: Scenario, query: URLSearchParams) {
  const q = query.get('q')?.toLowerCase() ?? ''
  const placeId = query.get('placeId')
  const rows = data.holdings.filter(row =>
    (!data.denyOrigin || row.placeId !== data.seed.origin)
    && (!placeId || placeId === row.placeId || placeId === data.seed.temple)
    && (row.itemName.toLowerCase().includes(q) || row.itemCode.toLowerCase().includes(q)))
  const by = query.get('sort')
  const direction = query.get('direction') === 'desc' ? -1 : 1
  function compare(a: string, b: string) {
    return a < b ? -1 : a > b ? 1 : 0
  }
  rows.sort((a, b) => {
    let order = 0
    if (by === 'qty') order = Number(a.qty) - Number(b.qty)
    if (by === 'itemCode' || by === 'itemName') order = compare(a[by], b[by])
    return direction * order || compare(a.placeId, b.placeId) || compare(a.itemId, b.itemId)
  })
  const limit = Number(query.get('limit') ?? 50)
  const start = Number(query.get('cursor') ?? 0)
  const end = start + limit
  return { rows: rows.slice(start, end), nextCursor: rows.length > end ? String(end) : null }
}

function placeSummary(place: PlaceOption) {
  return { ...place, codePath: place.parentId ? `SYN/${place.code}` : place.code, storable: place.selectable, retired: false }
}

function eligibleLoans(data: Scenario, query: URLSearchParams) {
  const allocationId = query.get('allocationId')
  const placeId = query.get('placeId')
  const rows: LoanAllocationOption[] = []
  for (const loan of data.loans.values()) {
    for (const line of loan.allocations) {
      if (allocationId && allocationId !== line.id || placeId && placeId !== line.origin
        || data.denyOrigin && line.origin === data.seed.origin || !allocationId && line.remaining === '0') continue
      const item = data.items.find(item => item.id === line.itemId)!
      rows.push({ id: line.id, checkoutId: loan.checkoutId, memberId: loan.memberId, memberName: '合成借用人',
        activity: null, itemId: item.id, itemName: item.name, itemCode: item.code, baseUnit: item.baseUnit,
        origin: placeSummary(data.places.find(place => place.id === line.origin)!),
        lotId: line.lotId, lotCode: null, unitId: line.unitId, assetTag: null, remaining: line.remaining,
        eligible: line.remaining !== '0' })
    }
  }
  return { rows, nextCursor: null }
}

function privateData(data: Scenario, resource: string, id: string) {
  if (resource === 'drafts') {
    const draft = data.drafts.get(id)
    if (data.denyOrigin && draft && 'lines' in draft.input && draft.input.lines.some(line =>
      ('to' in line && line.to === data.seed.origin) || ('from' in line && line.from === data.seed.origin))) return
    return draft
  }
  if (resource === 'counts') return data.counts.get(id)
  if (resource === 'loans') return data.loans.get(id)
  if (resource === 'events') return data.events.get(id)
  if (resource === 'reports') return data.reports.get(id)
}

async function apiRoute(req: IncomingMessage, res: ServerResponse, url: URL, cookie: string) {
  const [, , , resource, id, action] = url.pathname.split('/')
  const body = await readBody(req)
  const plain = req.method === 'GET'
  const active = sessions.get(cookie)
  if (resource === 'session' && req.method === 'POST') {
    const scenario = scenarios.find(data => [data.seed.principal, data.seed.outsider].some(user => user.login === body.login))
    const account = scenario && [scenario.seed.principal, scenario.seed.outsider].find(user =>
      user.login === body.login && user.password === body.password)
    if (!scenario || !account || req.headers.origin !== baseURL) return error(res, 401, 'UNAUTHENTICATED')
    const token = randomBytes(32).toString('base64url')
    const login = { accountId: account.accountId, csrfToken: randomBytes(32).toString('base64url'), expiresAt: '2099-12-04T23:00:00.000000Z' }
    sessions.delete(cookie)
    sessions.set(token, { login, scenario })
    return json(res, 200, { data: login }, { 'Set-Cookie': `kufang_session=${token}; Path=/; Secure; HttpOnly; SameSite=Lax` })
  }
  if (!active) return error(res, 401, 'UNAUTHENTICATED')
  const { scenario: data, login } = active
  if (!plain && req.headers['x-csrf-token'] !== login.csrfToken) return error(res, 403, 'CSRF')
  if (resource === 'session') {
    if (plain) return json(res, 200, { data: { accountId: login.accountId, expiresAt: login.expiresAt } })
    sessions.delete(cookie)
    return json(res, 200, { data: { signedOut: true } }, { 'Set-Cookie': 'kufang_session=; Path=/; Max-Age=0; Secure; HttpOnly; SameSite=Lax' })
  }
  if (login.accountId !== data.seed.principal.accountId) return error(res, 404, 'NOT_FOUND')

  if (plain && resource === 'loans' && id === 'eligible') {
    const result = eligibleLoans(data, url.searchParams)
    return url.searchParams.has('allocationId') && !result.rows.length
      ? error(res, 404, 'NOT_FOUND') : json(res, 200, { data: result })
  }
  if (plain && id) {
    if (resource === 'items') {
      const item = data.items.find(item => item.id === id)
      return item ? json(res, 200, { data: { ...item, tracking: 'none',
        conversions: id === data.seed.bowl ? [{ entryUnit: boxUnit, factor: '10' }] : [],
      } }) : error(res, 404, 'NOT_FOUND')
    }
    if (resource === 'attachments' && [...data.reports.values()].some(report => report.attachmentId === id)) {
      return send(res, 200, reportCsv, { 'Content-Type': 'text/csv' })
    }
    const found = privateData(data, resource, id)
    return found ? json(res, 200, { data: found }) : error(res, 404, 'NOT_FOUND')
  }

  if (resource === 'receipts') {
    const lines = body.lines as Extract<Draft, { kind: 'receipt' }>['input']['lines']
    for (const line of lines) {
      const item = data.items.find(item => item.id === line.itemId)!
      data.holdings.push({
        holdingId: String(data.holdings.length + 1), placeId: line.to, itemId: line.itemId, condition: 'fit',
        lotId: null, unitId: null, qty: line.qty, baseUnit: 'ea', itemCode: item.code, itemName: item.name, expiry: 'none',
      })
    }
    return json(res, 201, { data: postEvent(data, 'receipt', [...new Set(lines.map(line => line.to))], lines.length) })
  }
  if (resource === 'drafts' && !id) {
    const draft = { ...body, version: 1, status: 'draft', eventId: null } as Draft
    data.drafts.set(draft.id, draft)
    return json(res, 201, { data: draft })
  }
  if (resource === 'drafts' && id) {
    const key = String(req.headers['idempotency-key'])
    if (data.receipts.has(key)) {
      return json(res, 201, { data: data.receipts.get(key) }, { 'Idempotency-Replayed': 'true' })
    }
    const gate = req.headers['x-p3a-gate-before-account-lock']
    if (typeof gate === 'string') {
      const held = { release: false }
      barriers.set(gate, held)
      const until = Date.now() + 12_000
      while (!held.release && Date.now() < until) await setTimeout(25)
      barriers.delete(gate)
      if (!sessions.has(cookie)) return error(res, 401, 'UNAUTHENTICATED')
    }
    const draft = data.drafts.get(id)
    if (!draft) return error(res, 404, 'NOT_FOUND')
    if (draft.version !== body.expectedVersion || draft.status === 'posted') return error(res, 409, 'STALE_VERSION')
    if (req.method === 'PUT') {
      draft.input = body.input
      draft.version++
      return json(res, 200, { data: draft })
    }
    if (action === 'confirm') {
      const kind = draft.kind === 'settlement' ? 'settle' : draft.kind
      const event = postEvent(data, kind, [data.seed.origin], 'lines' in draft.input ? draft.input.lines.length : 0)
      draft.eventId = event.eventId
      draft.status = 'posted'
      data.receipts.set(key, event)
      return json(res, 201, { data: event })
    }
  }
  if (resource === 'loans') {
    const line = body.lines[0]
    const checkout = postEvent(data, 'checkout', [line.from], 1)
    data.loans.set(checkout.eventId, { checkoutId: checkout.eventId, memberId: body.memberId, dueOn: null,
      allocations: [{ id: line.loanAllocationIds[0], itemId: line.itemId, lotId: null, unitId: null,
        origin: line.from, lent: line.qty, remaining: line.qty }] })
    const holding = data.holdings.find(row => row.itemId === line.itemId && row.placeId === line.from)!
    holding.qty = String(Number(holding.qty) - Number(line.qty))
    return json(res, 201, { data: checkout })
  }
  if (resource === 'settlements') {
    if (!/^[1-9]\d*$/.test(body.lines[0].qty)) return error(res, 422, 'INVALID_FIELD', '/lines/0/qty')
    return json(res, 201, { data: postEvent(data, 'settle', [data.seed.origin], 1) })
  }
  if (resource === 'counts' && !id) {
    const count = { id: body.id, reviewDigest: 'd'.repeat(64), observedAt: instant,
      rows: body.observations.map(({ key, qty, reason }: { key: HoldingRow; qty: string; reason: string }) =>
        ({ key, baseline: qty, observed: qty, reason, damageFrom: [] })) } as Count
    data.counts.set(count.id, count)
    return json(res, 201, { data: count })
  }
  if (resource === 'counts' && action === 'confirm') {
    if (data.counts.get(id)?.reviewDigest !== body.reviewDigest) return error(res, 409, 'REVIEW_REQUIRED', '/reviewDigest')
    return json(res, 201, { data: postEvent(data, 'count', [data.seed.countPlace], 1) })
  }
  if (resource === 'reports' && !id) {
    const report: ReportData = {
      id: randomUUID(), status: 'ready', attachmentId: randomUUID(),
      manifest: { asOf: instant, query: body.filters, digest: createHash('sha256').update(reportCsv).digest('hex'), rowCount: '1' },
    }
    data.reports.set(report.id, report)
    return json(res, 202, { data: { id: report.id, status: 'queued' } })
  }
  error(res, 404, 'NOT_FOUND')
}

function inertiaPage(req: IncomingMessage, res: ServerResponse, url: URL, cookie: string) {
  res.setHeader('Vary', 'X-Inertia')
  const inertia = req.headers['x-inertia'] === 'true'
  const active = sessions.get(cookie)
  const session: Session | null = active ? { accountId: active.login.accountId, expiresAt: active.login.expiresAt } : null
  const [, resource, id] = url.pathname.split('/')
  const login = resource === 'login'
  if (!active && !login) {
    return inertia ? send(res, 409, '', { 'X-Inertia-Location': '/login' }) : send(res, 302, '', { Location: '/login' })
  }
  const components: Record<string, string> = {
    login: 'Login', holdings: 'Holdings', drafts: 'DraftReview', counts: 'CountReview',
    loans: 'LoanSettlement', events: 'PrintableRecord', reports: 'Report',
  }
  const component = components[resource]
  if (!component) return send(res, 404)
  const props: Record<string, unknown> = { session, data: null, errors: {} }
  if (active && !login) {
    const { scenario: data } = active
    const owner = session?.accountId === data.seed.principal.accountId
    props.data = resource === 'holdings' ? owner ? browse(data, url.searchParams) : { rows: [], nextCursor: null }
      : owner ? privateData(data, resource, id) : undefined
    if (!props.data) return send(res, 404)
    const visible = owner ? data.places.filter(place => !data.denyOrigin || place.id !== data.seed.origin) : []
    const placeOptions = visible.map(placeSummary)
    const display = {
      places: Object.fromEntries(placeOptions.map(place => [place.id, place])),
      items: Object.fromEntries((owner ? data.items : []).map(item => [item.id, item])),
      lots: {}, units: {},
    }
    if (resource === 'holdings') props.data = { ...(props.data as object), display }
    else props.display = display
    if (resource === 'events') {
      const event = props.data as Posted
      props.document = { id: event.eventId, kind: 'event', type: event.kind, state: 'posted', stateLabel: '已入账',
        title: '业务凭证', version: null, reviewDigest: null, effectiveAt: event.effectiveAt, details: {}, rows: [], headings: [] }
    }
    const draft = resource === 'drafts' ? props.data as Draft : undefined
    if (draft?.kind === 'transfer' || resource === 'loans') props.placeOptions = placeOptions.filter(place => place.selectable)
    if (draft?.kind === 'settlement') props.loanCountOptions = { places: placeOptions.filter(place => place.selectable) }
    if (inertia && draft?.kind === 'receipt' && draft.status === 'draft') {
      const q = url.searchParams.get('itemQ')?.toLowerCase() ?? ''
      props.itemOptions = data.items.filter(item => item.name.toLowerCase().includes(q) || item.code.toLowerCase().includes(q))
      props.placeOptions = placeOptions
    }
  }
  const destination = url.pathname + url.search
  if (inertia && req.headers['x-inertia-version'] !== version) {
    return send(res, 409, '', { 'X-Inertia-Location': destination })
  }
  const selected = req.headers['x-inertia-partial-data']
  if (inertia && req.headers['x-inertia-partial-component'] === component && typeof selected === 'string') {
    for (const key of Object.keys(props)) {
      if (key !== 'errors' && !selected.split(',').includes(key)) delete props[key]
    }
  }
  const payload = { component, props, url: destination, version, encryptHistory: true, clearHistory: false }
  if (inertia) return json(res, 200, payload, { 'X-Inertia': 'true' })
  const styles = entry.css.map(file => `<link rel="stylesheet" href="/build/${file}">`).join('')
  send(res, 200, `<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><title>库房</title>${styles}
<script type="module" src="/build/${entry.file}"></script></head><body>
<script type="application/json" data-page="app">${JSON.stringify(payload).replace(/</g, '\\u003c')}</script>
<div id="app"></div></body></html>`, { 'Content-Type': 'text/html; charset=utf-8' })
}

const mime: Record<string, string> = {
  '.js': 'application/javascript', '.png': 'image/png', '.webmanifest': 'application/manifest+json', '.css': 'text/css',
}
const server = createServer(async (req, res) => {
  const url = new URL(req.url ?? '/', baseURL)
  const path = resolve(publicRoot, `.${url.pathname}`)
  try {
    if (path.startsWith(publicRoot + sep) && mime[extname(path)] && (await stat(path).catch(() => null))?.isFile()) {
      res.writeHead(200, { 'Content-Type': mime[extname(path)] }).end(await readFile(path))
      return
    }
    res.setHeader('Cache-Control', 'private, no-store')
    if (url.pathname.startsWith('/__fixture/')) return await control(req, res, url)
    const cookie = req.headers.cookie?.match(/(?:^|; )kufang_session=([^;]*)/)?.[1] ?? ''
    if (url.pathname.startsWith('/api/v1/')) return await apiRoute(req, res, url, cookie)
    inertiaPage(req, res, url, cookie)
  } catch (failure) {
    console.error(failure)
    if (!res.headersSent) send(res, 500)
    else res.end()
  }
})
server.listen(8311, '127.0.0.1')
