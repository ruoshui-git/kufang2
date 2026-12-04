import { createHash, randomInt } from 'node:crypto'
import { expect, test } from '@playwright/test'
import type { Page, Response } from '@playwright/test'
import type { Draft, LoginResult, Session } from '../src/wire'
import {
  bowlName, connectFixtureDb, fixtureOrigin, gateClass, lampName, receiptNote,
  seedReport, seedScenario, transferNote, wire,
} from './fixtures'

type Credentials = { login: string; password: string }

function isResponse(response: Response, path: string, method: string) {
  return new URL(response.url()).pathname === path && response.request().method() === method
}

async function privateResponse(response: Response | null) {
  expect(response).not.toBeNull()
  const directives = (await response!.headerValue('cache-control') ?? '').split(',').map(value => value.trim())
  expect(directives).toEqual(expect.arrayContaining(['private', 'no-store']))
}

async function inertiaResponse(response: Response | null) {
  await privateResponse(response)
  const vary = (await response!.headerValue('vary') ?? '').toLowerCase().split(',').map(value => value.trim())
  expect(vary).toContain('x-inertia')
}

async function pageShot(page: Page, name: string) {
  await page.screenshot({ path: test.info().outputPath(`${name}.png`), fullPage: true })
}

async function signIn(page: Page, credentials: Credentials) {
  const response = await page.goto('/login')
  expect(response?.status()).toBe(200)
  await expect(page.getByRole('heading', { name: 'Sign in to Kufang' })).toBeVisible()
  await page.getByLabel('Username').fill(credentials.login)
  await page.getByLabel('Password').fill(credentials.password)

  const loginResponse = page.waitForResponse(result => isResponse(result, '/api/v1/session', 'POST'))
  await page.getByRole('button', { name: 'Sign in' }).click()
  const login = await loginResponse
  expect(login.status()).toBe(200)
  await privateResponse(login)
  const cookie = await login.headerValue('set-cookie')
  expect(cookie).toMatch(/kufang_session=/)
  expect(cookie).toMatch(/;\s*secure(?:;|$)/i)
  expect(cookie).toMatch(/;\s*httponly(?:;|$)/i)
  expect(cookie).toMatch(/;\s*samesite=lax(?:;|$)/i)
  await expect(page).toHaveURL(/\/holdings$/)
  const current = await wire<Session>(page.request, '/session')
  const csrfToken = await page.evaluate(() => {
    const stored = sessionStorage.getItem('kufang.p3b.csrf')
    return stored ? JSON.parse(stored).csrfToken : null
  })
  expect(csrfToken).toMatch(/^[A-Za-z0-9_-]{43}$/)
  return { ...current, csrfToken: csrfToken as string }
}

async function filter(page: Page, value: string) {
  await page.getByLabel('Item name or code').fill(value)
  await page.getByRole('button', { name: 'Apply filters' }).click()
}

test('scoped pages, partial and versioned visits, validation and posting', async ({ page, request, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const fixture = await seedScenario(origin, true)
  const { seed, receipt, draft, workflows } = fixture
  if (!workflows) throw new Error('Workflow fixtures missing')
  const { transfer, loan, count } = workflows

  const session = await test.step('initial HTML and password login', async () => {
    const guest = await page.goto('/holdings')
    expect(guest?.status()).toBe(200)
    await expect(page).toHaveURL(/\/login$/)
    await expect(page.locator('body')).not.toContainText(lampName)

    await page.getByLabel('Username').fill(seed.principal.login)
    await page.getByLabel('Password').fill('synthetic-intentionally-wrong')
    const denial = page.waitForResponse(result => isResponse(result, '/api/v1/session', 'POST'))
    await page.getByRole('button', { name: 'Sign in' }).click()
    expect((await denial).status()).toBe(401)
    await expect(page.getByRole('alert')).toHaveText('The username or password is incorrect.')
    await expect(page.getByLabel('Password')).toHaveValue('')

    const initialDocument = page.waitForResponse(result =>
      isResponse(result, '/holdings', 'GET') && result.request().isNavigationRequest())
    const login = await signIn(page, seed.principal)
    expect(login.accountId).toBe(seed.principal.accountId)
    const initial = await initialDocument
    await inertiaResponse(initial)
    expect(await initial.headerValue('content-type')).toContain('text/html')
    const html = await initial.text()
    expect(html).toContain('/build/p3b.js')
    expect(html).toContain('/build/p3b.css')
    expect(html).toContain(lampName)
    await expect(page.getByRole('heading', { name: 'Holdings' })).toBeVisible()
    await expect(page.getByRole('rowheader', { name: new RegExp(lampName) })).toBeVisible()
    expect(await page.locator('#app').getAttribute('data-page')).toBeNull()
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
    await pageShot(page, 'holdings')
    return login
  })

  await test.step('holdings partial reload requests only data', async () => {
    const partial = page.waitForResponse(result =>
      isResponse(result, '/holdings', 'GET') && !result.request().isNavigationRequest())
    await filter(page, 'browser lamp')
    const response = await partial
    expect(response.status()).toBe(200)
    await inertiaResponse(response)
    expect(await response.headerValue('x-inertia')).toBe('true')
    const headers = await response.request().allHeaders()
    expect(headers['x-inertia']).toBe('true')
    expect(headers['x-inertia-partial-component']).toBe('Holdings')
    expect(headers['x-inertia-partial-data']).toBe('data')
    expect(headers['x-inertia-version']).toMatch(/^[a-f0-9]{64}$/)
    const payload = await response.json()
    expect(payload.props.data.rows).toHaveLength(1)
    expect(payload.props.session).toBeUndefined()
    await expect(page.getByRole('rowheader', { name: new RegExp(bowlName) })).toHaveCount(0)
    await expect(page.getByRole('rowheader', { name: new RegExp(lampName) })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Sign out' })).toBeVisible()
    expect(await page.evaluate(() => history.state.page instanceof ArrayBuffer)).toBe(true)
  })

  await test.step('server rejects an old asset version and Inertia visits fresh HTML', async () => {
    const mismatch = (url: URL) => url.pathname === '/holdings' && url.searchParams.get('q') === 'browser bowl'
    await page.route(mismatch, route => {
      const headers = route.request().headers()
      return route.continue({
        headers: headers['x-inertia'] ? { ...headers, 'x-inertia-version': 'stale-synthetic-build' } : headers,
      })
    })
    const conflict = page.waitForResponse(result => mismatch(new URL(result.url())) && result.status() === 409)
    const document = page.waitForResponse(result =>
      mismatch(new URL(result.url())) && result.request().isNavigationRequest())
    await filter(page, 'browser bowl')
    const response = await conflict
    await inertiaResponse(response)
    const location = await response.headerValue('x-inertia-location')
    expect(location).toBeTruthy()
    expect(mismatch(new URL(location!, page.url()))).toBe(true)
    await inertiaResponse(await document)
    await expect(page.getByLabel('Item name or code')).toHaveValue('browser bowl')
    await expect(page.getByRole('rowheader', { name: new RegExp(bowlName) })).toHaveCount(2)
    await expect(page.getByRole('rowheader', { name: new RegExp(lampName) })).toHaveCount(0)
    await page.unroute(mismatch)
  })

  await test.step('receipt and transfer draft review', async () => {
    await inertiaResponse(await page.goto(`/drafts/${draft.id}`))
    await expect(page.getByRole('heading', { name: 'Review receipt draft' })).toBeVisible()
    await expect(page.getByText(receiptNote)).toBeVisible()
    await pageShot(page, 'receipt-review')
    const path = `/api/v1/drafts/${draft.id}/confirm`
    await page.route(path, async route => {
      const committed = await route.fetch({ maxRedirects: 0 })
      try {
        expect(committed.status()).toBe(201)
      } finally {
        await route.abort()
      }
    }, { times: 1 })
    const originalRequest = page.waitForRequest(result => new URL(result.url()).pathname === path)
    await page.getByRole('button', { name: 'Confirm and post' }).click()
    const retriedKey = (await (await originalRequest).allHeaders())['idempotency-key']
    await expect(page.getByRole('alert')).toContainText('The request outcome is unknown.')
    const posted = page.waitForResponse(result => isResponse(result, path, 'POST'))
    await page.getByRole('button', { name: 'Confirm and post' }).click()
    const posting = await posted
    expect(posting.status()).toBe(201)
    expect(retriedKey).toMatch(/^[a-f0-9-]{36}$/)
    expect((await posting.request().allHeaders())['idempotency-key']).toBe(retriedKey)
    expect(await posting.headerValue('idempotency-replayed')).toBe('true')
    expect(posting.request().postDataJSON()).toEqual({ expectedVersion: draft.version })
    await expect(page).toHaveURL(/\/events\/\d+\/print$/)
    await expect(page.getByRole('button', { name: 'Print record' })).toBeVisible()

    await inertiaResponse(await page.goto(`/drafts/${transfer.id}`))
    await expect(page.getByRole('heading', { name: 'Review transfer draft' })).toBeVisible()
    await expect(page.getByText(transferNote)).toBeVisible()
    await expect(page.getByText(seed.destination, { exact: true })).toBeVisible()
    await pageShot(page, 'transfer-review')
  })

  await test.step('settlement displays a wire validation error and accepts the corrected value', async () => {
    const url = `/loans/${loan.checkoutId}/settle`
    await inertiaResponse(await page.goto(url))
    await expect(page.getByRole('heading', { name: `Settle loan ${loan.checkoutId}` })).toBeVisible()
    const qty = page.getByLabel('Quantity in base units')
    await qty.fill('01')
    const rejected = page.waitForResponse(result => isResponse(result, '/api/v1/settlements', 'POST'))
    await page.getByRole('button', { name: 'Record settlement' }).click()
    const invalid = await rejected
    expect(invalid.status()).toBe(422)
    expect(await invalid.json()).toEqual({ error: { code: 'INVALID_FIELD', field: '/lines/0/qty' } })
    await expect(page).toHaveURL(new RegExp(`${url}$`))
    await expect(qty).toHaveValue('01')
    await expect(qty).toHaveAttribute('aria-invalid', 'true')
    await expect(page.getByRole('alert')).toBeFocused()
    await pageShot(page, 'settlement-validation')

    await qty.fill('1')
    const accepted = page.waitForResponse(result => isResponse(result, '/api/v1/settlements', 'POST'))
    await page.getByRole('button', { name: 'Record settlement' }).click()
    const settlement = await accepted
    expect(settlement.status()).toBe(201)
    expect((await settlement.request().allHeaders())['idempotency-key'])
      .not.toBe((await invalid.request().allHeaders())['idempotency-key'])
    await expect(page.getByRole('heading', { name: /^Record / })).toBeVisible()
  })

  await test.step('matching count confirms using the server review digest', async () => {
    await inertiaResponse(await page.goto(`/counts/${count.id}`))
    await expect(page.getByRole('heading', { name: 'Review count' })).toBeVisible()
    await expect(page.getByText('Synthetic matching observation')).toBeVisible()
    await pageShot(page, 'count-review')
    const confirmation = page.waitForResponse(result => isResponse(result, `/api/v1/counts/${count.id}/confirm`, 'POST'))
    await page.getByRole('button', { name: 'Confirm count' }).click()
    const response = await confirmation
    expect(response.status()).toBe(201)
    expect(response.request().postDataJSON()).toEqual({ reviewDigest: count.reviewDigest })
    await expect(page.getByRole('heading', { name: /^Record / })).toBeVisible()
  })

  await test.step('printable event and private report bytes are scoped', async () => {
    const printPath = `/events/${receipt.eventId}/print`
    await inertiaResponse(await page.goto(printPath))
    await expect(page.getByRole('heading', { name: `Record ${receipt.eventId}` })).toBeVisible()
    await page.emulateMedia({ media: 'print' })
    await expect(page.getByRole('button', { name: 'Print record' })).toBeHidden()
    await expect(page.getByRole('heading', { name: `Record ${receipt.eventId}` })).toBeVisible()
    await pageShot(page, 'printable-record')
    await page.emulateMedia({ media: 'screen' })

    const report = await seedReport(page.request, seed.origin, session, origin)
    const reportPath = `/reports/${report.id}`
    await inertiaResponse(await page.goto(reportPath))
    await expect(page.getByRole('heading', { name: 'Holdings report' })).toBeVisible()
    const download = page.getByRole('link', { name: 'Download CSV' })
    await expect(download).toHaveAttribute('href', `/api/v1/attachments/${report.attachmentId}/original`)
    const artifact = await download.getAttribute('href')
    if (!artifact || !report.manifest) throw new Error('Ready report manifest or download link missing')
    await expect(page.getByText(report.manifest.digest, { exact: true })).toBeVisible()
    const authorized = await page.request.get(artifact)
    expect(authorized.status()).toBe(200)
    const cache = (authorized.headers()['cache-control'] ?? '').toLowerCase().split(',').map(value => value.trim())
    expect(cache).toEqual(expect.arrayContaining(['private', 'no-store']))
    expect(cache.some(value => /^(?:s-)?max-age\s*=/.test(value))).toBe(false)
    expect(createHash('sha256').update(await authorized.body()).digest('hex')).toBe(report.manifest.digest)
    await pageShot(page, 'report')

    await wire<LoginResult>(request, '/session', {
      method: 'POST', origin,
      data: { login: seed.outsider.login, password: seed.outsider.password },
    })
    for (const path of [printPath, reportPath, artifact, `/drafts/${draft.id}`]) {
      const denied = await request.get(path, { maxRedirects: 0 })
      expect(denied.status(), path).toBe(404)
      expect(await denied.text()).not.toContain(receiptNote)
      expect(await denied.text()).not.toContain(report.manifest.digest)
    }
  })
})

test('logout overtakes a database-blocked draft confirmation', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed, draft } = await seedScenario(origin, false)
  const session = await signIn(page, seed.principal)
  const view = `/drafts/${draft.id}`
  const routePath = `/api/v1${view}/confirm`
  await inertiaResponse(await page.goto(view))
  await expect(page.getByText(receiptNote)).toBeVisible()

  const db = await connectFixtureDb()
  const gateKey = randomInt(1, 2_147_483_647)
  const gate = [gateClass, gateKey]
  try {
    await db.query('SELECT pg_advisory_lock($1, $2)', gate)
    await page.route(routePath, route => route.continue({
      headers: {
        ...route.request().headers(),
        'X-P3A-Gate-Before-Account-Lock': String(gateKey),
      },
    }))
    const pending = page.waitForResponse(result => isResponse(result, routePath, 'POST'))
    void pending.catch(() => undefined)
    await page.getByRole('button', { name: 'Confirm and post' }).click()
    await expect.poll(async () => {
      const result = await db.query<{ waiting: boolean }>(
        `SELECT EXISTS (SELECT FROM pg_locks WHERE locktype = 'advisory'
          AND classid = $1 AND objid = $2 AND objsubid = 2 AND NOT granted) AS waiting`, gate,
      )
      return result.rows[0]?.waiting
    }, { timeout: 10_000, message: 'Engine write arrived at its before-account-lock database barrier' }).toBe(true)
    await expect(page.getByRole('button', { name: 'Posting…' })).toBeDisabled()

    await wire(page.request, '/session', { method: 'DELETE', csrf: session.csrfToken, origin })
    expect(await wire(page.request, '/session', { status: 401 })).toEqual({
      code: 'UNAUTHENTICATED', field: null,
    })
    await db.query('SELECT pg_advisory_unlock($1, $2)', gate)
    const denied = await pending
    expect(denied.status()).toBe(401)
    const key = (await denied.request().allHeaders())['idempotency-key']
    expect(key).toMatch(/^[a-f0-9-]{36}$/)
    const receipts = await db.query(
      'SELECT 1 FROM kufang.request_receipt WHERE actor_id = $1 AND request_key = $2', [session.accountId, key],
    )
    expect(receipts.rowCount).toBe(0)

    await expect(page).toHaveURL(/\/login$/)
    await expect(page.getByRole('heading', { name: 'Sign in to Kufang' })).toBeVisible()
    await expect(page.locator('body')).not.toContainText(receiptNote)
    expect(await page.evaluate(() => sessionStorage.getItem('kufang.p3b.csrf'))).toBeNull()
    await pageShot(page, 'write-revoked')

    const back = page.waitForResponse(result =>
      isResponse(result, '/holdings', 'GET') && result.request().isNavigationRequest())
    await page.goBack()
    expect([302, 303]).toContain((await back).status())
    await expect(page).toHaveURL(/\/login$/)
    await expect(page.locator('body')).not.toContainText(lampName)

    await signIn(page, seed.principal)
    const unchanged = await wire<Draft>(page.request, view)
    expect(unchanged).toMatchObject({ status: 'draft', version: draft.version, eventId: null })
  } finally {
    await db.end()
  }
})

test('browser-back reauthorizes before displaying an earlier Inertia page', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  const session = await signIn(page, seed.principal)
  await expect(page.getByRole('rowheader', { name: new RegExp(lampName) })).toBeVisible()
  await filter(page, 'synthetic absent stock')
  await expect(page.getByRole('status')).toHaveText('0 holdings on this page.')
  await expect(page).toHaveURL(/q=synthetic[+%\w]*absent[+%\w]*stock/)

  await page.evaluate(canary => {
    const root = document.getElementById('app')!
    const checkExposure = () => {
      if (!root.hidden && root.textContent?.includes(canary)) {
        sessionStorage.setItem('p3b-test-stale-exposure', 'yes')
      }
    }
    new MutationObserver(checkExposure).observe(root, { childList: true, subtree: true, attributes: true })
    window.addEventListener('pageshow', checkExposure)
  }, lampName)
  await wire(page.request, '/session', { method: 'DELETE', csrf: session.csrfToken, origin })
  const reconsidered = page.waitForResponse(result =>
    isResponse(result, '/holdings', 'GET') && result.request().isNavigationRequest())
  await page.goBack()
  const response = await reconsidered
  expect([302, 303]).toContain(response.status())
  await expect(page).toHaveURL(/\/login$/)
  await expect(page.getByRole('heading', { name: 'Sign in to Kufang' })).toBeVisible()
  await expect(page.locator('body')).not.toContainText(lampName)
  expect(await page.evaluate(() => sessionStorage.getItem('kufang.p3b.csrf'))).toBeNull()
  expect(await page.evaluate(() => sessionStorage.getItem('p3b-test-stale-exposure'))).toBeNull()
  await pageShot(page, 'browser-back-revoked')
})

test('browser-back drops revoked holdings props while the session stays valid', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  await page.addInitScript(({ name, itemId }) => {
    const key = 'p3b-test-grant-stale-exposure'
    const checkExposure = () => {
      if (sessionStorage.getItem(key) !== 'armed') return
      const root = document.getElementById('app')
      if (!root || root.hidden) return
      if (root.textContent?.includes(name) || root.getAttribute('data-page')?.includes(itemId)) {
        sessionStorage.setItem(key, 'exposed')
      }
    }
    new MutationObserver(checkExposure).observe(document, {
      childList: true, subtree: true, attributes: true, characterData: true,
    })
    window.addEventListener('pageshow', checkExposure)
  }, { name: lampName, itemId: seed.lamp })

  const session = await signIn(page, seed.principal)
  await expect(page.getByRole('rowheader', { name: new RegExp(lampName) })).toBeVisible()
  await filter(page, 'synthetic absent stock')
  await expect(page.getByRole('status')).toHaveText('0 holdings on this page.')
  await expect(page).toHaveURL(/q=synthetic[+%\w]*absent[+%\w]*stock/)
  await page.evaluate(() => sessionStorage.setItem('p3b-test-grant-stale-exposure', 'armed'))

  const db = await connectFixtureDb()
  try {
    await db.query('BEGIN')
    await db.query('UPDATE kufang.account SET auth_rev = auth_rev + 1 WHERE id = $1', [session.accountId])
    await db.query("INSERT INTO kufang.capability VALUES ($1, 'read', $2, 'deny')",
      [session.accountId, seed.origin])
    await db.query('COMMIT')
  } finally {
    await db.end()
  }
  const expectedSession = { accountId: session.accountId, expiresAt: session.expiresAt }
  expect(await wire<Session>(page.request, '/session')).toEqual(expectedSession)

  const revalidated = page.waitForResponse(result =>
    isResponse(result, '/holdings', 'GET') && result.request().isNavigationRequest())
  await page.goBack()
  const response = await revalidated
  expect(response.status()).toBe(200)
  await inertiaResponse(response)
  const html = await response.text()
  expect(html).not.toContain(lampName)
  expect(html).not.toContain(seed.lamp)
  await expect(page).toHaveURL(/\/holdings$/)
  await expect(page.getByRole('heading', { name: 'Holdings' })).toBeVisible()
  await expect(page.getByRole('status')).toHaveText(/^1 holdings? on this page\.$/)
  await expect(page.getByRole('rowheader', { name: new RegExp(bowlName) })).toBeVisible()
  await expect(page.locator('body')).not.toContainText(lampName)
  expect(await page.evaluate(() => sessionStorage.getItem('p3b-test-grant-stale-exposure'))).toBe('armed')
  expect(await wire<Session>(page.request, '/session')).toEqual(expectedSession)
  await pageShot(page, 'browser-back-read-scope-revoked')
})
