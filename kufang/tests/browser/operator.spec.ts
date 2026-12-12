import { createHash, randomInt } from 'node:crypto'
import AxeBuilder from '@axe-core/playwright'
import { expect, type Page, type Response } from '@playwright/test'
import { test } from './worker-fixture.ts'
import type { Draft, Session } from '../../resources/js/wire.ts'
import {
  bowlName, boxUnit, chooseMenuOption, connectFixtureDb, countNote, destinationLabel, fixtureOrigin, gateClass, lampName,
  receiptNote, roomLabel, seedReport, seedScenario, showSupplementaryRecords, synthetic, transferNote, wire,
} from './fixtures.ts'

function isResponse(response: Response, path: string, method: string) {
  return new URL(response.url()).pathname === path && response.request().method() === method
}

async function privateResponse(response: Response | null, inertia = false) {
  expect(response).not.toBeNull()
  const directives = (await response!.headerValue('cache-control') ?? '').split(',').map(value => value.trim().toLowerCase())
  expect(directives).toEqual(expect.arrayContaining(['private', 'no-store']))
  if (inertia) {
    const vary = (await response!.headerValue('vary') ?? '').toLowerCase().split(',').map(value => value.trim())
    expect(vary).toContain('x-inertia')
  }
}

async function capture(page: Page, name: string) {
  // Run accessibility checks with each screen in its test state, then save its evidence.
  const result = await new AxeBuilder({ page }).analyze()
  const blocking = result.violations.filter(issue => issue.impact === 'serious' || issue.impact === 'critical')
  expect(blocking, name).toEqual([])
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  const path = test.info().outputPath(`${name}.png`)
  await page.screenshot({ path, fullPage: true })
  await test.info().attach(name, { path, contentType: 'image/png' })
}

async function signIn(page: Page, credentials: { login: string; password: string }) {
  await privateResponse(await page.goto('/login'), true)
  await expect(page.getByRole('heading', { name: '登录库房' })).toBeVisible()
  await page.getByLabel('账号').fill(credentials.login)
  await page.getByLabel('密码').fill(credentials.password)
  const loggedIn = page.waitForResponse(result => isResponse(result, '/api/v1/session', 'POST'))
  await page.getByRole('button', { name: '登录', exact: true }).click()
  const login = await loggedIn
  expect(login.status()).toBe(200)
  await privateResponse(login)
  const cookie = await login.headerValue('set-cookie')
  expect(cookie).toMatch(/kufang_session=/)
  expect(cookie).toMatch(/;\s*secure(?:;|$)/i)
  expect(cookie).toMatch(/;\s*httponly(?:;|$)/i)
  expect(cookie).toMatch(/;\s*samesite=lax(?:;|$)/i)
  await expect(page).toHaveURL(/\/dashboard$/)
  const current = await wire<Session>(page.request, '/session')
  const csrfToken = await page.evaluate(() => JSON.parse(sessionStorage.getItem('kufang.csrf') ?? 'null')?.csrfToken)
  expect(csrfToken).toMatch(/^[A-Za-z0-9_-]{43}$/)
  return { ...current, csrfToken: csrfToken as string }
}

async function filter(page: Page, value: string) {
  const search = page.getByRole('searchbox', { name: '搜索库存' })
  await search.fill(value)
  await search.press('Enter')
}

async function assertPartial(result: Response, component: string, props: string[]) {
  expect(result.status()).toBe(200)
  await privateResponse(result, true)
  expect(await result.headerValue('x-inertia')).toBe('true')
  const headers = await result.request().allHeaders()
  expect(headers['x-inertia']).toBe('true')
  expect(headers['x-inertia-version']).toBeTruthy()
  expect(headers['x-inertia-partial-component']).toBe(component)
  expect(headers['x-inertia-partial-data'].split(',').sort()).toEqual([...props].sort())
}

test('login, operator stock filters, Inertia asset mismatch and ordered keyset pages', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  await page.goto('/holdings')
  await expect(page).toHaveURL(/\/login$/)
  await expect(page.locator('body')).not.toContainText(lampName)
  await expect(page.locator('html')).toHaveAttribute('lang', 'zh-CN')
  await capture(page, 'login')
  const size = await page.getByLabel('账号').boundingBox()
  expect(size?.height).toBeGreaterThanOrEqual(44)

  await page.getByLabel('账号').fill(seed.principal.login)
  await page.getByLabel('密码').fill('synthetic-intentionally-wrong')
  const denial = page.waitForResponse(result => isResponse(result, '/api/v1/session', 'POST'))
  await page.getByRole('button', { name: '登录', exact: true }).click()
  expect((await denial).status()).toBe(401)
  await expect(page.getByRole('alert')).toHaveText('账号或密码不正确。')
  await expect(page.getByLabel('密码')).toHaveValue('')

  const session = await signIn(page, seed.principal)
  expect(session.accountId).toBe(seed.principal.accountId)
  const stock = '/browse/stock?profile=operator&locationDetail=true'
  const initial = await page.goto(stock)
  if (!initial) throw new Error('Stock document response missing.')
  await privateResponse(initial, true)
  expect(await initial.headerValue('content-type')).toContain('text/html')
  expect(await initial.text()).toContain(seed.lamp)
  await expect(page.getByRole('heading', { name: '库存', exact: true })).toBeVisible()
  await expect(page.locator('[data-m7-result-row]').filter({ hasText: lampName }).first()).toBeVisible()
  await expect(page.locator('script[type="application/json"][data-page="app"]')).toHaveCount(0)
  expect(await page.locator('#app').getAttribute('data-page')).toBeNull()
  await capture(page, 'holdings')

  const initialProps = await page.request.get(stock, { headers: { 'X-Inertia': 'true' } })
  expect(initialProps.ok()).toBe(true)
  const { version } = await initialProps.json() as { version: string }
  const queryPath = (q: string) => stock + '&q=' + encodeURIComponent(q)
  const partial = page.waitForResponse(result => result.url() === origin + queryPath(lampName))
  const filteredProps = await page.evaluate(async ({ path, version }) => {
    const response = await fetch(path, { headers: {
      'X-Inertia': 'true', 'X-Inertia-Version': version,
      'X-Inertia-Partial-Component': 'OperatorBrowse', 'X-Inertia-Partial-Data': 'session,data',
    } })
    return await response.json()
  }, { path: queryPath(lampName), version })
  await assertPartial(await partial, 'OperatorBrowse', ['session', 'data'])
  expect(filteredProps.props.data.rows).toHaveLength(1)
  await filter(page, lampName)
  const rows = page.locator('[data-m7-result-row]')
  await expect(rows).toHaveCount(1)
  await expect(rows.first()).toContainText(lampName)
  await expect.poll(() => page.evaluate(() => history.state?.page instanceof ArrayBuffer)).toBe(true)

  const mismatch = page.waitForResponse(result => result.url() === origin + queryPath(bowlName) && result.status() === 409)
  await page.evaluate(async path => {
    await fetch(path, { headers: { 'X-Inertia': 'true', 'X-Inertia-Version': 'stale-synthetic-build' } })
  }, queryPath(bowlName))
  const response = await mismatch
  await privateResponse(response, true)
  const reload = new URL((await response.headerValue('x-inertia-location'))!, page.url())
  expect(reload.pathname + reload.search).toBe(queryPath(bowlName))
  await privateResponse(await page.goto(reload.href), true)
  await expect(page.getByRole('searchbox', { name: '搜索库存' })).toHaveValue(bowlName)
  await expect(rows.filter({ hasText: bowlName })).toHaveCount(2)

  await page.goto(stock + '&limit=1&sort=itemCode')
  const sortedPlaces = [seed.origin, seed.countPlace].sort()
  const ties = sortedPlaces.map(placeId => `/items/${seed.bowl}?placeId=${placeId}`)
  await expect(page.locator('main')).not.toContainText(sortedPlaces[0]!)
  await expect(rows.first().getByRole('link', { name: bowlName, exact: true })).toHaveAttribute('href', ties[0]!)
  await page.getByRole('button', { name: '加载更多', exact: true }).click()
  await expect(rows.filter({ hasText: bowlName })).toHaveCount(2)
  await expect(rows.nth(1).getByRole('link', { name: bowlName, exact: true })).toHaveAttribute('href', ties[1]!)
  const table = page.getByRole('tab', { name: '表格', exact: true })
  await table.click()
  await expect(page.getByRole('columnheader', { name: '物品编号' })).toHaveAttribute('aria-sort', 'ascending')
  await page.getByRole('button', { name: '物品编号', exact: true }).click()
  await expect(page).toHaveURL(url => url.searchParams.get('direction') === 'desc' && !url.searchParams.has('cursor'))
  await expect(rows.first()).toContainText(lampName)
  await page.getByRole('button', { name: '物品名称', exact: true }).click()
  await expect(page).toHaveURL(url => url.searchParams.get('sort') === 'itemName')
  await filter(page, lampName)
  await expect(rows.first()).toContainText(lampName)
  await expect(page).toHaveURL(url => !url.searchParams.has('cursor') && url.searchParams.get('sort') === 'itemName')
})

test('receipt editor, transfer, settlement, count, printable record and report', async ({ page, request, baseURL, isMobile }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed, draft, receipt, workflows } = await seedScenario(origin, true)
  if (!workflows) throw new Error('Workflow fixtures missing.')
  const { transfer, loan, count } = workflows
  const session = await signIn(page, seed.principal)
  const view = `/drafts/${draft.id}`

  await test.step('receipt lookup preserves draft lines, then saves a converted quantity', async () => {
    const fixtureCode = (item: 'LAMP' | 'BOWL') => `SYN-${item}-${seed.tag.toUpperCase()}`
    await privateResponse(await page.goto(`${view}?itemQ=${fixtureCode('LAMP')}`), true)
    await expect(page.getByRole('heading', { name: '审核入库草稿' })).toBeVisible()
    await showSupplementaryRecords(page)
    const note = page.getByLabel('备注', { exact: true })
    await expect(note).toHaveValue(receiptNote)
    const qty = page.getByLabel('数量', { exact: true })
    await qty.fill('3.')
    await page.getByRole('button', { name: lampName }).click()
    const picker = page.getByRole('dialog', { name: '选择入库物品' })
    const lookup = page.waitForResponse(result => {
      const url = new URL(result.url())
      return url.pathname === '/api/v1/operator/picker' && url.searchParams.get('q') === fixtureCode('BOWL')
    })
    await picker.getByRole('textbox', { name: '按名称或编码搜索物品' }).fill(fixtureCode('BOWL'))
    const response = await lookup
    expect(response.status()).toBe(200)
    expect((await response.json()).data.rows).toEqual([expect.objectContaining({
      key: seed.bowl, entryUnits: expect.arrayContaining(['ea', boxUnit]),
    })])
    await page.getByRole('list', { name: '物品搜索结果' }).getByRole('button', { name: new RegExp(bowlName) }).click()
    await expect(picker).toHaveCount(0)
    await expect(qty).toHaveValue('3.')
    await expect(note).toHaveValue(receiptNote)
    await chooseMenuOption(page, page.getByRole('button', { name: /^录入单位/ }), '箱')
    await page.getByRole('button', { name: '入库库位 合成起始库位', exact: true }).click()
    await expect(page.getByText(new RegExp(roomLabel))).toBeVisible()
    await page.getByRole('radio', { name: new RegExp(destinationLabel) }).check()
    await expect(page.getByRole('button', { name: '确认入账' })).toBeDisabled()
    await expect(qty).toHaveAttribute('inputmode', 'decimal')
    await qty.fill('01')
    await page.getByRole('button', { name: '保存草稿' }).click()
    await expect(qty).toHaveAttribute('aria-invalid', 'true')
    await expect(page.getByRole('alert')).toBeFocused()
    const saved = page.waitForResponse(result => isResponse(result, `/api/v1${view}`, 'PUT'))
    await qty.fill('3')
    await page.getByRole('button', { name: '保存草稿' }).click()
    const update = await saved
    expect(update.status()).toBe(200)
    expect((await update.request().allHeaders())['x-csrf-token']).toBe(session.csrfToken)
    expect(update.request().postDataJSON()).toMatchObject({
      expectedVersion: draft.version,
      input: { note: receiptNote, lines: [{
        itemId: seed.bowl, qty: '3', to: seed.destination, entryUnit: boxUnit,
        allocations: [{ qty: '30', lotId: null, unitId: null }],
      }] },
    })
    await expect(page).toHaveURL(url => url.pathname === view && !url.search)
    await expect(page.getByRole('button', { name: '确认入账' })).toBeEnabled()
    await capture(page, 'receipt-editor')
  })

  await test.step('lost success response retries with the same idempotency key', async () => {
    const path = `/api/v1${view}/confirm`
    let sentKey: string | undefined
    await page.route(path, async route => {
      const response = await route.fetch({ maxRetries: 0 })
      expect(response.status()).toBe(201)
      sentKey = route.request().headers()['idempotency-key']
      await route.abort()
    }, { times: 1 })
    await page.getByRole('button', { name: '确认入账' }).click()
    await expect(page.getByRole('alert')).toHaveText('无法确认请求结果，请使用相同的内容重试。')
    const posted = page.waitForResponse(result => isResponse(result, path, 'POST'))
    await page.getByRole('button', { name: '确认入账' }).click()
    const response = await posted
    expect(response.status()).toBe(201)
    expect(sentKey).toMatch(/^[a-f0-9-]{36}$/)
    expect((await response.request().allHeaders())['idempotency-key']).toBe(sentKey)
    expect(await response.headerValue('idempotency-replayed')).toBe('true')
    expect(response.request().postDataJSON()).toEqual({ expectedVersion: draft.version + 1 })
    await expect(page.getByRole('button', { name: '打印凭证' })).toBeVisible()
  })

  async function expectTransferNote(note: string) {
    const trigger = page.getByTestId('editor-summary-trigger')
    if (isMobile) await trigger.click()
    const summary = page.getByRole(isMobile ? 'dialog' : 'complementary', { name: '操作摘要' })
    await expect(summary.getByText(note, { exact: true })).toBeVisible()
    if (isMobile) {
      await summary.getByRole('button', { name: '关闭', exact: true }).last().click()
      await expect(summary).toHaveCount(0)
    }
  }

  await privateResponse(await page.goto(`/drafts/${transfer.id}`), true)
  await expect(page.getByRole('heading', { name: '审核调拨草稿' })).toBeVisible()
  await expectTransferNote(transferNote)
  await expect(page.getByRole('button', { name: '目标库位', exact: true })).toContainText(destinationLabel)
  await expect(page.locator('main')).not.toContainText(seed.destination)
  await capture(page, 'transfer-review')
  const transferPath = `/drafts/${transfer.id}`
  await wire(page.request, transferPath, {
    method: 'PUT', origin, csrf: session.csrfToken,
    data: { expectedVersion: transfer.version, input: { ...transfer.input, note: '合成调拨更新备注' } },
  })
  const staleTransfer = page.waitForResponse(result => isResponse(result, `/api/v1${transferPath}/confirm`, 'POST'))
  await page.getByRole('button', { name: '确认入账' }).click()
  const stale = await staleTransfer
  expect(stale.status()).toBe(409)
  expect(await stale.json()).toEqual({ error: { code: 'STALE_VERSION', field: null } })
  await expect(page.getByRole('alert')).toBeFocused()
  await page.getByRole('link', { name: '重新加载草稿' }).click()
  await expectTransferNote('合成调拨更新备注')
  await page.getByRole('button', { name: '确认入账' }).click()
  await expect(page.getByRole('heading', { name: /^业务凭证 / })).toBeVisible()


  await test.step('loan settlement saves its checkout allocation and resumes before posting', async () => {
    const checkoutPath = `/loans/${loan.checkoutId}`
    await privateResponse(await page.goto(`${checkoutPath}/settle`), true)
    const qty = page.getByLabel('第 1 项结算数量')
    const allocation = loan.allocations[0]!
    await expect(qty).toHaveValue(allocation.remaining)
    const save = page.getByRole('button', { name: '保存结算草稿' })
    await qty.fill('01')
    await expect(save).toBeDisabled()
    await expect(qty).toHaveValue('01')
    await capture(page, 'checkout-settlement-editor')
    await qty.fill('1')
    const saving = page.waitForResponse(result => isResponse(result, '/api/v1/drafts', 'POST'))
    await save.click()
    const saved = await saving
    expect(saved.status()).toBe(201)
    const submitted = saved.request().postDataJSON()
    expect(submitted).toMatchObject({
      kind: 'settlement', input: { lines: [{ loanAllocationId: allocation.id, memberId: loan.memberId, qty: '1' }] },
    })
    const path = `/drafts/${submitted.id}`
    await expect(page).toHaveURL(path)
    const draft = await wire<Draft>(page.request, path)
    expect(draft.status).toBe('draft')
    expect(await wire(page.request, checkoutPath)).toEqual(loan)
    await privateResponse(await page.reload(), true)
    await expect(qty).toHaveValue('1')
    await capture(page, 'resumed-checkout-settlement')
    const accepted = page.waitForResponse(result => isResponse(result, `/api/v1${path}/confirm`, 'POST'))
    await page.getByRole('button', { name: '确认入账' }).click()
    const settlement = await accepted
    expect(settlement.status()).toBe(201)
    expect(settlement.request().postDataJSON()).toEqual({ expectedVersion: draft.version })
    expect((await settlement.request().allHeaders())['idempotency-key'])
      .not.toBe((await saved.request().allHeaders())['idempotency-key'])
    await expect(page.getByRole('heading', { name: /^业务凭证 / })).toBeVisible()
  })

  await privateResponse(await page.goto(`/counts/${count.id}`), true)
  await expect(page.getByText(countNote)).toBeVisible()
  await capture(page, 'count-review')
  const confirmation = page.waitForResponse(result => isResponse(result, `/api/v1/counts/${count.id}/confirm`, 'POST'))
  await page.getByRole('button', { name: '确认盘点' }).click()
  const confirmed = await confirmation
  expect(confirmed.status()).toBe(201)
  expect(confirmed.request().postDataJSON()).toEqual({ reviewDigest: count.reviewDigest })
  await expect(page.getByRole('heading', { name: /^业务凭证 / })).toBeVisible()

  const printPath = `/events/${receipt.eventId}/print`
  await privateResponse(await page.goto(printPath), true)
  await page.emulateMedia({ media: 'print' })
  await expect(page.getByRole('button', { name: '打印凭证' })).toBeHidden()
  await expect(page.getByRole('heading', { name: `业务凭证 ${receipt.eventId}` })).toBeVisible()
  await capture(page, 'printable-record')
  await page.emulateMedia({ media: 'screen' })

  const report = await seedReport(page.request, seed.origin, session, origin)
  const reportPath = `/reports/${report.id}`
  await privateResponse(await page.goto(reportPath), true)
  const artifact = `/api/v1/attachments/${report.attachmentId}/original`
  await expect(page.getByRole('link', { name: '下载 CSV' })).toHaveAttribute('href', artifact)
  await expect(page.getByText(report.manifest!.digest, { exact: true })).toBeVisible()
  const authorized = await page.request.get(artifact)
  expect(authorized.status()).toBe(200)
  expect(authorized.headers()['cache-control']).toMatch(/private/)
  expect(authorized.headers()['cache-control']).toMatch(/no-store/)
  expect(createHash('sha256').update(await authorized.body()).digest('hex')).toBe(report.manifest!.digest)
  await capture(page, 'report')

  await wire(request, '/session', { method: 'POST', origin,
    data: { login: seed.outsider.login, password: seed.outsider.password } })
  for (const path of [printPath, reportPath, artifact, view]) {
    const denied = await request.get(path, { maxRedirects: 0 })
    expect(denied.status(), path).toBe(404)
    expect(await denied.text()).not.toContain(receiptNote)
    expect(await denied.text()).not.toContain(report.manifest!.digest)
  }
})

test('logout revokes a draft write already waiting on account authorization', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed, draft } = await seedScenario(origin, false)
  const session = await signIn(page, seed.principal)
  const view = `/drafts/${draft.id}`
  const path = `/api/v1${view}/confirm`
  await privateResponse(await page.goto(view), true)
  await showSupplementaryRecords(page)
  await expect(page.getByLabel('备注', { exact: true })).toHaveValue(receiptNote)

  const db = synthetic ? undefined : await connectFixtureDb()
  const gateKey = randomInt(1, 2_147_483_647)
  const gate = [gateClass, gateKey]
  const control = `/__fixture/barrier?gate=${gateKey}`
  try {
    await db?.query('SELECT pg_advisory_lock($1, $2)', gate)
    await page.route(path, route => route.continue({
      headers: { ...route.request().headers(), 'X-P3A-Gate-Before-Account-Lock': String(gateKey) },
    }))
    const pending = page.waitForResponse(result => isResponse(result, path, 'POST'))
    void pending.catch(() => undefined)
    await page.getByRole('button', { name: '确认入账' }).click()
    await expect.poll(async () => {
      if (!db) return (await page.request.get(control)).ok()
      const result = await db.query<{ waiting: boolean }>(
        `SELECT EXISTS (SELECT FROM pg_locks WHERE locktype = 'advisory'
          AND classid = $1 AND objid = $2 AND objsubid = 2 AND NOT granted) AS waiting`, gate,
      )
      return result.rows[0]?.waiting
    }, { timeout: 10_000 }).toBe(true)
    await expect(page.getByRole('button', { name: '正在处理…' })).toBeDisabled()
    await wire(page.request, '/session', { method: 'DELETE', csrf: session.csrfToken, origin })
    expect(await wire(page.request, '/session', { status: 401 })).toEqual({ code: 'UNAUTHENTICATED', field: null })
    if (db) await db.query('SELECT pg_advisory_unlock($1, $2)', gate)
    else expect((await page.request.post(control)).ok()).toBe(true)
    const denied = await pending
    expect(denied.status()).toBe(401)
    const key = (await denied.request().allHeaders())['idempotency-key']
    expect(key).toMatch(/^[a-f0-9-]{36}$/)
    if (db) {
      const receipts = await db.query(
        'SELECT 1 FROM kufang.request_receipt WHERE actor_id = $1 AND request_key = $2', [session.accountId, key],
      )
      expect(receipts.rowCount).toBe(0)
    }

    await expect(page).toHaveURL(/\/login$/)
    await expect(page.getByRole('heading', { name: '登录库房' })).toBeVisible()
    await expect(page.locator('body')).not.toContainText(receiptNote)
    expect(await page.evaluate(() => sessionStorage.getItem('kufang.csrf'))).toBeNull()
    await capture(page, 'write-revoked')
    const back = page.waitForResponse(result =>
      isResponse(result, '/dashboard', 'GET') && result.request().isNavigationRequest())
    await page.goBack()
    expect([302, 303]).toContain((await back).status())
    await expect(page).toHaveURL(/\/login$/)
    await expect(page.locator('body')).not.toContainText(lampName)

    await signIn(page, seed.principal)
    const unchanged = await wire<Draft>(page.request, view)
    expect(unchanged).toMatchObject({ status: 'draft', version: draft.version, eventId: null })
  } finally {
    await db?.end()
  }
})

for (const revoke of ['session', 'grant'] as const) {
  test(`browser back revalidates the scope after ${revoke} revocation`, async ({ page, baseURL }) => {
    const origin = fixtureOrigin(baseURL)
    const { seed } = await seedScenario(origin, false)
    await page.addInitScript(({ name, itemId }) => {
      function checkExposure() {
        if (sessionStorage.getItem('kufang.test-stale') !== 'armed') return
        const root = document.getElementById('app')
        const source = document.querySelector('script[type="application/json"][data-page="app"]')
        if (root && !root.hidden && (root.textContent?.includes(name) || source?.textContent?.includes(itemId))) {
          sessionStorage.setItem('kufang.test-stale', 'exposed')
        }
      }
      new MutationObserver(checkExposure).observe(document, {
        childList: true, subtree: true, attributes: true, characterData: true,
      })
      window.addEventListener('pageshow', checkExposure)
    }, { name: lampName, itemId: seed.lamp })
    const session = await signIn(page, seed.principal)
    await page.goto('/browse/stock?profile=operator')
    await expect(page.locator('[data-m7-result-row]').filter({ hasText: lampName }).first()).toBeVisible()
    await filter(page, '合成无匹配的物品')
    await expect(page.getByRole('heading', { name: '没有匹配的库存', exact: true })).toBeVisible()
    await page.evaluate(() => sessionStorage.setItem('kufang.test-stale', 'armed'))

    if (revoke === 'session') {
      await wire(page.request, '/session', { method: 'DELETE', csrf: session.csrfToken, origin })
    } else if (synthetic) {
      expect((await page.request.post('/__fixture/deny-origin', { data: { accountId: session.accountId } })).ok()).toBe(true)
    } else {
      const db = await connectFixtureDb()
      try {
        await db.query('BEGIN')
        await db.query('UPDATE kufang.account SET auth_rev = auth_rev + 1 WHERE id = $1', [session.accountId])
        await db.query("INSERT INTO kufang.capability VALUES ($1, 'read', $2, 'deny')", [session.accountId, seed.origin])
        await db.query('COMMIT')
      } finally {
        await db.end()
      }
    }

    const revisited = page.waitForResponse(result =>
      isResponse(result, '/browse/stock', 'GET') && result.request().isNavigationRequest())
    await page.goBack()
    const response = await revisited
    if (revoke === 'session') {
      expect([302, 303]).toContain(response.status())
      await expect(page.getByRole('heading', { name: '登录库房' })).toBeVisible()
      expect(await page.evaluate(() => sessionStorage.getItem('kufang.csrf'))).toBeNull()
    } else {
      expect(response.status()).toBe(200)
      await privateResponse(response, true)
      expect(await response.text()).not.toContain(seed.lamp)
      await expect(page.locator('[data-m7-result-row]').filter({ hasText: bowlName })).toHaveCount(1)
      expect(await wire<Session>(page.request, '/session')).toEqual({ accountId: session.accountId, expiresAt: session.expiresAt })
    }
    await expect(page.locator('body')).not.toContainText(lampName)
    expect(await page.evaluate(() => sessionStorage.getItem('kufang.test-stale'))).toBe('armed')
    await capture(page, `browser-back-${revoke}-revoked`)
  })
}

test('installed worker caches only public assets', async ({ page, context, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  await signIn(page, seed.principal)
  const manifest = await page.request.get('/manifest.webmanifest')
  expect(manifest.ok()).toBe(true)
  expect(await manifest.json()).toMatchObject({ lang: 'zh-CN', display: 'standalone', scope: '/' })
  await expect(page.locator('link[rel=manifest]')).toHaveAttribute('href', '/manifest.webmanifest')
  await expect.poll(() => page.evaluate(() => !!navigator.serviceWorker.controller)).toBe(true)
  const cdp = await context.newCDPSession(page)
  try {
    const manifest = await cdp.send('Page.getAppManifest')
    expect(manifest.errors.filter(error => error.critical !== 0)).toEqual([])
    const installability = await cdp.send('Page.getInstallabilityErrors')
    expect(installability.installabilityErrors).toEqual([])
  } finally {
    await cdp.detach()
  }

  const cached = await page.evaluate(async () => {
    const names = await caches.keys()
    return Promise.all(names.flatMap(name => name.startsWith('kufang-public-shell-')
      ? [caches.open(name).then(async cache => (await cache.keys()).map(request => new URL(request.url).pathname))]
      : [])).then(paths => paths.flat().sort())
  })
  expect(cached).toContain('/icons/kufang-192.png')
  expect(cached).toContain('/icons/kufang-512.png')
  expect(cached.every(path => ['/manifest.webmanifest', '/icons/kufang-192.png', '/icons/kufang-512.png'].includes(path))).toBe(true)
  await context.setOffline(true)
  try {
    expect(await page.evaluate(async () => {
      const url = '/icons/kufang-192.png'
      return (await fetch(url, { cache: 'no-store' })).ok
    })).toBe(true)
    for (const path of ['/browse/stock?profile=operator', '/api/v1/session']) {
      expect(await page.evaluate(async resource => {
        try { return (await fetch(resource, { cache: 'no-store' })).ok } catch { return false }
      }, path)).toBe(false)
    }
  } finally {
    await context.setOffline(false)
  }
})
