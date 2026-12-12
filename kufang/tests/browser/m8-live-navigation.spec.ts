import { randomUUID } from 'node:crypto'
import { expect, type Locator, type Page, type Response } from '@playwright/test'
import { listDate } from '../../resources/js/locale.ts'
import type { BrowseResult, DashboardData } from '../../resources/js/reportBrowse.ts'
import type { LoginResult, Posted } from '../../resources/js/wire.ts'
import { bowlName, connectFixtureDb, fixtureOrigin, seedScenario, synthetic, wire } from './fixtures.ts'
import { test } from './worker-fixture.ts'

test.skip(synthetic, 'M8 navigation follows real authorized report reads and ledger writes.')

const afterWrite = '2026-10-15T17:00:00.000000Z'

async function data<T>(response: Response | null): Promise<T> {
  expect(response?.status()).toBe(200)
  const payload = /<script[^>]*data-page="app"[^>]*>([\s\S]*?)<\/script>/.exec(await response!.text())?.[1]
  expect(payload).toBeTruthy()
  return JSON.parse(payload!).props.data
}

function navigation(page: Page, path: string) {
  return page.waitForResponse(response => response.request().isNavigationRequest() && new URL(response.url()).pathname === path)
}

async function destination(link: Locator, origin: string) {
  const href = await link.getAttribute('href')
  expect(href).toBeTruthy()
  return new URL(href!, origin)
}

function expectCutoff(url: URL, cutoff: string | null) {
  expect(url.searchParams.get('asOf')).toBe(cutoff)
  expect(url.searchParams.has('asOfDay')).toBe(false)
}

test('M8-01 dashboard links read live while export preview stays pinned and historical links keep an absolute cutoff', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed, receipt } = await seedScenario(origin, false)
  const { csrfToken } = await wire<LoginResult>(page.request, '/session', {
    method: 'POST', origin, data: { login: seed.principal.login, password: seed.principal.password },
  })
  const dashboard = `/dashboard?placeId=${seed.origin}`
  const source = await data<DashboardData>(await page.goto(dashboard))
  const stock = page.getByRole('link', { name: '查看库存', exact: true })
  const movements = page.getByRole('link', { name: '查看记录', exact: true })
  expectCutoff(await destination(stock, origin), null)
  const movement = await destination(movements, origin)
  expectCutoff(movement, null)
  expect(movement.searchParams.get('through')).toBe(listDate(source.asOf))

  await page.context().setExtraHTTPHeaders({ 'X-P3A-Clock': afterWrite })
  const written = await wire<Posted>(page.request, '/receipts', {
    method: 'POST', origin, csrf: csrfToken, status: 201,
    data: { lines: [{ itemId: seed.lamp, entryUnit: 'ea', qty: '3', to: seed.origin, allocations: [{ lotId: null, unitId: null, qty: '3' }] }] },
  })
  expect(written.effectiveAt).toBe(afterWrite)
  await page.getByRole('button', { name: '导出', exact: true }).click()
  const preview = page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1/exports/preview')
  await page.getByRole('button', { name: '预览导出', exact: true }).click()
  const response = await preview
  expect(response.status()).toBe(200)
  expectCutoff(new URL(response.url()), source.asOf)
  expect((await response.json()).data.asOf).toBe(source.asOf)
  await page.keyboard.press('Escape')
  const stockRead = navigation(page, '/browse/stock')
  await stock.click()
  await expect(page).toHaveURL(url => url.pathname === '/browse/stock' && !url.searchParams.has('asOf') && !url.searchParams.has('asOfDay'))
  const target = await data<BrowseResult>(await stockRead)
  expect(target.asOf).toBe(afterWrite)
  expect(target.totals.byUnit[0]?.quantities.available).toBe('13')

  const day = listDate(receipt.effectiveAt)
  await page.context().setExtraHTTPHeaders({ 'X-P3A-Clock': receipt.effectiveAt })
  const historical = await data<DashboardData>(await page.goto(`${dashboard}&asOfDay=${day}`))
  expect(historical.asOf).toBe(receipt.effectiveAt)
  expectCutoff(await destination(stock, origin), receipt.effectiveAt)
  expectCutoff(await destination(movements, origin), receipt.effectiveAt)
  expect(await movements.getAttribute('href')).toContain(`through=${day}`)
  await expect(page.getByRole('navigation', { name: '快捷作业' }).getByRole('link')).toHaveCount(0)
  await page.getByRole('navigation', { name: '快捷作业' }).getByRole('button', { name: '更多' }).click()
  const more = page.getByRole('menuitem', { name: '流动记录', exact: true })
  expectCutoff(await destination(more, origin), receipt.effectiveAt)
  await page.keyboard.press('Escape')
  const recent = page.locator('[data-dashboard-movement]').getByRole('link').first()
  const record = await destination(recent, origin)
  expect(record.pathname).toBe('/browse/movements')
  expect(record.searchParams.get('recordId')).toBe(receipt.eventId)
  expectCutoff(record, receipt.effectiveAt)
  const refreshed = navigation(page, '/dashboard')
  await page.getByRole('button', { name: '刷新', exact: true }).click()
  expect((await refreshed).status()).toBe(200)
  await expect(page).toHaveURL(url => url.pathname === '/dashboard' && url.searchParams.get('asOfDay') === day)
  await recent.click()
  const recordHref = page.getByRole('link', { name: receipt.eventId, exact: true }).first()
  expectCutoff(await destination(recordHref, origin), receipt.effectiveAt)
})

test('M8-01 stock locations and item sections use applied live or historical intent through navigation', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed, receipt } = await seedScenario(origin, false)
  const owner = await connectFixtureDb()
  try {
    await owner.query("INSERT INTO kufang.capability VALUES ($1,'catalog_write',NULL,'direct')", [seed.principal.accountId])
  } finally {
    await owner.end()
  }
  const { csrfToken } = await wire<LoginResult>(page.request, '/session', {
    method: 'POST', origin, data: { login: seed.principal.login, password: seed.principal.password },
  })
  const selected = [seed.origin, seed.countPlace].sort().join(',')
  const stock = `/browse/stock?profile=operator&placeIds=${encodeURIComponent(selected)}&itemId=${seed.bowl}`
  const after = await page.goto(stock)
  expect(after?.status()).toBe(200)
  const location = page.getByRole('link', { name: '2 个库位', exact: true })
  const live = await destination(location, origin)
  expect(live.pathname).toBe('/browse/locations')
  expect(live.searchParams.get('profile')).toBe('operator')
  expect(live.searchParams.get('placeIds')).toBe(selected)
  expect(live.searchParams.get('itemId')).toBe(seed.bowl)
  expectCutoff(live, null)

  await page.context().setExtraHTTPHeaders({ 'X-P3A-Clock': afterWrite })
  const written = await wire<Posted>(page.request, '/receipts', {
    method: 'POST', origin, csrf: csrfToken, status: 201,
    data: { lines: [{ itemId: seed.bowl, entryUnit: 'ea', qty: '3', to: seed.origin, allocations: [{ lotId: null, unitId: null, qty: '3' }] }] },
  })
  expect(written.effectiveAt).toBe(afterWrite)
  const liveRead = navigation(page, '/browse/locations')
  await location.click()
  await expect(page).toHaveURL(url => url.pathname === '/browse/locations')
  expect((await data<BrowseResult>(await liveRead)).totals.byUnit[0]?.quantities.total).toBe('7')

  const day = listDate(receipt.effectiveAt)
  await page.context().setExtraHTTPHeaders({ 'X-P3A-Clock': receipt.effectiveAt })
  await page.goto(`${stock}&asOfDay=${day}`)
  const historic = await destination(location, origin)
  expectCutoff(historic, receipt.effectiveAt)
  expect(historic.searchParams.get('placeIds')).toBe(selected)
  const historicRead = navigation(page, '/browse/locations')
  await location.click()
  await expect(page).toHaveURL(url => url.pathname === '/browse/locations' && url.searchParams.get('asOf') === receipt.effectiveAt)
  expect((await data<BrowseResult>(await historicRead)).totals.byUnit[0]?.quantities.total).toBe('4')

  for (const cutoff of [null, receipt.effectiveAt]) {
    const read = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/browse/locations' && url.searchParams.get('limit') === '12'
        && url.searchParams.get('itemId') === seed.bowl
    })
    if (cutoff) {
      await page.goto(`${stock}&asOfDay=${day}`)
      const item = page.getByRole('link', { name: bowlName, exact: true })
      expectCutoff(await destination(item, origin), cutoff)
      await item.click()
    } else {
      await page.goto(`/items/${seed.bowl}`)
    }
    await expect(page.getByRole('heading', { name: '物品详情' })).toBeVisible()
    const response = await read
    expect(response.status()).toBe(200)
    expectCutoff(new URL(response.url()), cutoff)
    await expect(page.getByRole('link', { name: '编辑物品资料', exact: true })).toHaveCount(cutoff ? 0 : 1)
    for (const name of ['查看物品流动', '查看物品借用', '返回库存']) {
      expectCutoff(await destination(page.getByRole('link', { name, exact: true }), origin), cutoff)
    }
    if (cutoff) {
      expectCutoff(await destination(page.getByRole('link', { name: '查看库存', exact: true }), origin), cutoff)
      await expect(page.locator('[data-detail-menu]')).toBeVisible()
      await page.locator('[data-detail-menu]').click()
      await expect(page.getByRole('menuitem', { name: '图库与附件' })).toHaveCount(0)
    }
  }

  await page.context().setExtraHTTPHeaders({ 'X-P3A-Clock': '2026-10-16T17:00:00.000000Z' })
  const { csrfToken: currentCsrf } = await wire<LoginResult>(page.request, '/session', {
    method: 'POST', origin, data: { login: seed.principal.login, password: seed.principal.password },
  })
  await wire(page.request, '/operator/preferences/date-range', {
    method: 'PUT', origin, csrf: currentCsrf, status: 200,
    data: { defaultDateRange: { kind: 'preset', preset: 'today' } },
  })
  await page.goto(`/items/${seed.bowl}`)
  const itemMovements = page.getByRole('link', { name: '查看物品流动', exact: true })
  expect((await destination(itemMovements, origin)).searchParams.get('periodMode')).toBe('explicit')
  const readAll = navigation(page, '/browse/movements')
  await itemMovements.click()
  const all = await data<BrowseResult>(await readAll)
  expect(all.query).toMatchObject({ from: null, through: null })
  expect(all.rows.map(row => row.id)).toEqual([written.eventId, receipt.eventId])
})

test('M8-01 unscoped historical lot and serial sections use cutoff-aware browse reads', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed, receipt } = await seedScenario(origin, false)
  const tracked = ['lot', 'serial'].map(tracking => ({ tracking, item: randomUUID() }))
  const owner = await connectFixtureDb()
  try {
    for (const { tracking, item } of tracked) {
      await owner.query("INSERT INTO kufang.item (id,name,base_unit,tracking) VALUES ($1,$2,'ea',$3)", [item, '合成追踪物品', tracking])
      await owner.query('INSERT INTO kufang.item_code VALUES ($1,$2,true)', [`SYN-${tracking.toUpperCase()}-${seed.tag.toUpperCase()}`, item])
    }
  } finally {
    await owner.end()
  }
  await wire<LoginResult>(page.request, '/session', {
    method: 'POST', origin, data: { login: seed.principal.login, password: seed.principal.password },
  })
  const day = listDate(receipt.effectiveAt)
  await page.context().setExtraHTTPHeaders({ 'X-P3A-Clock': receipt.effectiveAt })
  for (const { tracking, item } of tracked) {
    const projection = `${tracking}Detail`
    const read = page.waitForResponse(response => {
      const url = new URL(response.url())
      return url.pathname === '/api/v1/browse/locations' && url.searchParams.get(projection) === 'true'
    })
    await page.goto(`/items/${item}?asOfDay=${day}`)
    await expect(page.locator(`[data-detail-item-report="${tracking}"]`)).toBeVisible()
    const response = await read
    expect(response.status()).toBe(200)
    const url = new URL(response.url())
    expectCutoff(url, receipt.effectiveAt)
    expect(url.searchParams.get('itemId')).toBe(item)
    expect(url.searchParams.has('placeId')).toBe(false)
  }
})
