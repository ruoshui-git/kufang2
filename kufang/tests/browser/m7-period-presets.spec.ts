import { expect, type Page } from '@playwright/test'
import { fixtureOrigin, seedScenario, synthetic } from './fixtures.ts'
import { test } from './worker-fixture.ts'

test.skip(synthetic, 'Period presets use native dashboard and browse reads.')
test.use({ timezoneId: 'Asia/Tokyo' })

type Bounds = { from: string; through: string }
const presetMenu = (page: Page) => page.getByRole('button', { name: /^日期预设/ })
const presetStorage = (page: Page) => page.evaluate(() => Object.fromEntries(
  Object.entries(localStorage).filter(([key]) => key.startsWith('kufang.period-preset.')),
))
const storageKey = (account: string, lens: string) => `kufang.period-preset.${account}.${lens}`

async function signIn(page: Page, actor: { login: string; password: string }) {
  await page.goto('/login')
  await page.getByLabel('账号').fill(actor.login)
  await page.getByLabel('密码').fill(actor.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/dashboard$/)
}

async function choosePreset(page: Page, label: string) {
  await presetMenu(page).click()
  await page.getByRole('menuitem', { name: label, exact: true }).click()
}

async function chooseQuarter(page: Page, year: string, quarter: number) {
  await choosePreset(page, '指定年份和季度')
  await page.getByLabel('年份', { exact: true }).fill(year)
  await page.getByLabel('季度', { exact: true }).click()
  await page.getByRole('option', { name: `第 ${quarter} 季度`, exact: true }).click()
}

async function openBrowseFilters(page: Page) {
  await page.getByRole('button', { name: '筛选', exact: true }).click()
  return page.getByRole('dialog', { name: '筛选结果' })
}

function expectBounds(url: URL, range: Bounds) {
  expect(url.searchParams.get('from')).toBe(range.from)
  expect(url.searchParams.get('through')).toBe(range.through)
  expect(url.searchParams.get('profile')).toBe('operator')
  expect(url.searchParams.get('periodPreset')).toBeNull()
}

async function applyBrowsePeriod(page: Page, lens: string, range: Bounds) {
  const read = page.waitForResponse(response => new URL(response.url()).pathname === `/api/v1/browse/${lens}`)
  await page.getByRole('dialog', { name: '筛选结果' }).getByRole('button', { name: '应用', exact: true }).click()
  const response = await read
  expect(response.status()).toBe(200)
  expectBounds(new URL(response.url()), range)
  expectBounds(new URL(page.url()), range)
  await expect(page.locator('.browse-result')).toHaveAttribute('aria-busy', 'false')
}

test('dashboard applies site-date presets and retains manual movement bounds', async ({ page, baseURL }) => {
  const { seed } = await seedScenario(fixtureOrigin(baseURL), false)
  await signIn(page, seed.principal)
  await page.goto(`/dashboard?placeId=${seed.origin}`)
  const trigger = page.getByRole('button', { name: /^流动日期/ })
  const form = page.getByRole('form', { name: '流动日期' })
  await trigger.click()
  const start = form.getByRole('textbox', { name: /^流动起始日期/ })
  const end = form.getByRole('textbox', { name: /^流动结束日期/ })
  const today = await end.inputValue()
  const now = new Date(`${today}T00:00:00Z`)
  const firstMonth = Math.floor(now.getUTCMonth() / 3) * 3
  const year = now.getUTCFullYear()
  const date = (month: number, day: number) => new Date(Date.UTC(year, month, day)).toISOString().slice(0, 10)
  const ranges: [string, Bounds][] = [
    ['近 7 日', { from: date(now.getUTCMonth(), now.getUTCDate() - 6), through: today }],
    ['近 30 日', { from: date(now.getUTCMonth(), now.getUTCDate() - 29), through: today }],
    ['本季度', { from: date(firstMonth, 1), through: today }],
    ['上季度', { from: date(firstMonth - 3, 1), through: date(firstMonth, 0) }],
    ['指定年份和季度', { from: '2024-10-01', through: '2024-12-31' }],
  ]
  for (const [label, range] of ranges) {
    if (label === '指定年份和季度') await chooseQuarter(page, '2024', 4)
    else await choosePreset(page, label)
    await expect(start).toHaveValue(range.from)
    await expect(end).toHaveValue(range.through)
    const loaded = page.waitForResponse(response => response.request().isNavigationRequest()
      && new URL(response.url()).pathname === '/dashboard')
    await form.getByRole('button', { name: '应用日期', exact: true }).click()
    const response = await loaded
    expect(response.status()).toBe(200)
    expectBounds(new URL(response.url()), range)
    expect(new URL(response.url()).searchParams.get('placeId')).toBe(seed.origin)
    await expect(trigger).toContainText(`${range.from} 至 ${range.through}`)
    const movementLink = await page.getByRole('link', { name: '查看记录', exact: true }).getAttribute('href')
    expectBounds(new URL(movementLink!, baseURL), range)
    const stockLink = await page.getByRole('link', { name: '查看库存', exact: true }).getAttribute('href')
    expect(new URL(stockLink!, baseURL).searchParams.has('from')).toBe(false)
    await trigger.click()
    await expect(presetMenu(page)).toContainText(label === '指定年份和季度' ? '2024 年第 4 季度' : label)
  }
  expect(await presetStorage(page)).toEqual({ [storageKey(seed.principal.accountId, 'dashboard')]: '2024-Q4' })

  await choosePreset(page, '手动')
  await start.fill('2024-02-28')
  await end.fill('2024-02-29')
  await form.getByRole('button', { name: '应用日期', exact: true }).click()
  await expect(trigger).toContainText('2024-02-28 至 2024-02-29')
  await page.reload()
  await trigger.click()
  await expect(presetMenu(page)).toContainText('手动')
  await expect(start).toHaveValue('2024-02-28')
  await expect(end).toHaveValue('2024-02-29')
  expect(await presetStorage(page)).toEqual({ [storageKey(seed.principal.accountId, 'dashboard')]: 'manual' })
})

test('all dated operator lenses request absolute site-date bounds', async ({ page, baseURL }) => {
  const { seed } = await seedScenario(fixtureOrigin(baseURL), false)
  // April 1 in Tokyo and UTC is still March 31 at the site.
  await page.clock.setFixedTime(new Date('2026-04-01T02:30:00Z'))
  await signIn(page, seed.principal)
  const cases: [string, string, Bounds, string][] = [
    ['movements', '近 7 日', { from: '2026-03-25', through: '2026-03-31' }, 'trailing-7'],
    ['loans', '近 30 日', { from: '2026-03-02', through: '2026-03-31' }, 'trailing-30'],
    ['counts', '本季度', { from: '2026-01-01', through: '2026-03-31' }, 'current-quarter'],
    ['activities', '上季度', { from: '2025-10-01', through: '2025-12-31' }, 'previous-quarter'],
    ['reconciliation', '指定年份和季度', { from: '2024-01-01', through: '2024-03-31' }, '2024-Q1'],
  ]
  const stored: Record<string, string> = {}
  for (const [lens, label, range, key] of cases) {
    await page.goto(`/browse/${lens}?profile=operator&placeId=${seed.temple}`)
    const dialog = await openBrowseFilters(page)
    await expect(presetMenu(page)).toContainText('手动')
    if (lens === 'reconciliation') await chooseQuarter(page, '2024', 1)
    else await choosePreset(page, label)
    await expect(dialog.getByLabel('起始日期', { exact: true })).toHaveValue(range.from)
    await expect(dialog.getByLabel('结束日期', { exact: true })).toHaveValue(range.through)
    await applyBrowsePeriod(page, lens, range)
    expect(new URL(page.url()).searchParams.get('placeId')).toBe(seed.temple)
    stored[storageKey(seed.principal.accountId, lens)] = key
  }
  expect(await presetStorage(page)).toEqual(stored)

  await page.goto('/browse/movements?profile=operator&from=2025-03-01&through=2025-03-05')
  const pinned = await openBrowseFilters(page)
  await expect(presetMenu(page)).toContainText('手动')
  await expect(pinned.getByLabel('起始日期', { exact: true })).toHaveValue('2025-03-01')
  await expect(pinned.getByLabel('结束日期', { exact: true })).toHaveValue('2025-03-05')
  await pinned.getByLabel('起始日期', { exact: true }).fill('2025-02-26')
  await expect(presetMenu(page)).toContainText('手动')
  await applyBrowsePeriod(page, 'movements', { from: '2025-02-26', through: '2025-03-05' })
  expect(await presetStorage(page)).toEqual({ ...stored, [storageKey(seed.principal.accountId, 'movements')]: 'manual' })

  await page.goto('/browse/loans?profile=operator&through=2025-03-05')
  const partial = await openBrowseFilters(page)
  await expect(presetMenu(page)).toContainText('手动')
  await expect(partial.getByLabel('起始日期', { exact: true })).toHaveValue('')
  await expect(partial.getByLabel('结束日期', { exact: true })).toHaveValue('2025-03-05')
})

test('period preferences survive reload and stay separate by account and lens', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed: first } = await seedScenario(origin, false)
  const { seed: second } = await seedScenario(origin, false)
  await page.clock.setFixedTime(new Date('2026-03-09T02:30:00Z'))
  const url = '/browse/movements?profile=operator'
  const signOut = async () => {
    await page.getByRole('button', { name: /^账户菜单/ }).click()
    await page.getByRole('menuitem', { name: '退出登录', exact: true }).click()
    await expect(page).toHaveURL(/\/login$/)
  }
  await signIn(page, first.principal)
  await page.goto(url)
  await openBrowseFilters(page)
  await choosePreset(page, '近 7 日')
  await applyBrowsePeriod(page, 'movements', { from: '2026-03-02', through: '2026-03-08' })
  await page.reload()
  const dialog = await openBrowseFilters(page)
  await expect(presetMenu(page)).toContainText('近 7 日')
  await choosePreset(page, '近 30 日')
  await dialog.getByRole('button', { name: '取消', exact: true }).click()
  expect(await presetStorage(page)).toEqual({ [storageKey(first.principal.accountId, 'movements')]: 'trailing-7' })
  await page.goto('/browse/loans?profile=operator')
  await openBrowseFilters(page)
  await expect(presetMenu(page)).toContainText('手动')
  await page.getByRole('button', { name: '取消', exact: true }).click()
  await signOut()

  await signIn(page, second.principal)
  await page.goto(url)
  await openBrowseFilters(page)
  await expect(presetMenu(page)).toContainText('手动')
  await choosePreset(page, '近 30 日')
  await applyBrowsePeriod(page, 'movements', { from: '2026-02-07', through: '2026-03-08' })
  await signOut()
  await signIn(page, first.principal)
  const defaults = page.waitForResponse(response => {
    const url = new URL(response.url())
    return response.request().isNavigationRequest() && url.pathname === '/browse/movements'
      && url.searchParams.get('from') === '2026-03-02'
  })
  await page.goto(url, { waitUntil: 'commit' })
  const response = await defaults
  expect(response.status()).toBe(200)
  expectBounds(new URL(response.url()), { from: '2026-03-02', through: '2026-03-08' })
  await openBrowseFilters(page)
  await expect(presetMenu(page)).toContainText('近 7 日')
  expectBounds(new URL(page.url()), { from: '2026-03-02', through: '2026-03-08' })
  expect(await presetStorage(page)).toEqual({
    [storageKey(first.principal.accountId, 'movements')]: 'trailing-7',
    [storageKey(second.principal.accountId, 'movements')]: 'trailing-30',
  })
})

test('M7IR-R09 labels the dashboard server default and pinned bounds independently of preference', async ({ page, baseURL }) => {
  const { seed } = await seedScenario(fixtureOrigin(baseURL), false)
  await signIn(page, seed.principal)
  const trigger = page.getByRole('button', { name: /^流动日期/ })
  const form = page.getByRole('form', { name: '流动日期' })
  await trigger.click()
  await expect(presetMenu(page)).toContainText('近 7 日')
  const start = form.getByRole('textbox', { name: /^流动起始日期/ })
  const end = form.getByRole('textbox', { name: /^流动结束日期/ })
  const today = await end.inputValue()
  const thirtyDaysAgo = new Date(`${today}T00:00:00Z`)
  thirtyDaysAgo.setUTCDate(thirtyDaysAgo.getUTCDate() - 29)
  const trailingThirty = { from: thirtyDaysAgo.toISOString().slice(0, 10), through: today }
  await page.evaluate(key => localStorage.setItem(key, 'trailing-30'), storageKey(seed.principal.accountId, 'dashboard'))

  const pinned = { from: '2024-04-01', through: '2024-06-30' }
  await page.goto(`/dashboard?from=${pinned.from}&through=${pinned.through}`)
  await trigger.click()
  await expect(presetMenu(page)).toContainText('2024 年第 2 季度')
  await expect(start).toHaveValue(pinned.from)
  await expect(end).toHaveValue(pinned.through)
  await form.getByRole('button', { name: '应用日期' }).click()
  await expect(page).toHaveURL(url => url.searchParams.get('profile') === 'operator')
  expect(await presetStorage(page)).toEqual({ [storageKey(seed.principal.accountId, 'dashboard')]: 'trailing-30' })

  await page.goto(`/dashboard?placeId=${seed.origin}`, { waitUntil: 'commit' })
  await expect(page).toHaveURL(url => url.searchParams.get('from') === trailingThirty.from)
  expectBounds(new URL(page.url()), trailingThirty)
  expect(new URL(page.url()).searchParams.get('placeId')).toBe(seed.origin)
  await trigger.click()
  await expect(presetMenu(page)).toContainText('近 30 日')
  const movementLink = await page.getByRole('link', { name: '查看记录', exact: true }).getAttribute('href')
  expectBounds(new URL(movementLink!, baseURL), trailingThirty)
})

test('M7IR-V1 uses Chinese calendars for dashboard and browse dates and submits absolute dates', async ({ page, baseURL }) => {
  const { seed } = await seedScenario(fixtureOrigin(baseURL), false)
  await signIn(page, seed.principal)
  await page.goto('/dashboard?from=2024-02-27&through=2024-02-29')
  await page.getByRole('button', { name: /^流动日期/ }).click()
  const form = page.getByRole('form', { name: '流动日期' })
  const first = form.getByRole('textbox', { name: /^流动起始日期/ })
  await expect(first).toHaveValue('2024-02-27')
  const calendarLabel = '选择流动起始日期'
  await form.getByRole('button', { name: calendarLabel }).click()
  const calendar = page.getByRole('dialog', { name: calendarLabel })
  await expect.poll(async () => {
    const bounds = await calendar.boundingBox()
    return Boolean(bounds && bounds.x >= 0 && bounds.x + bounds.width <= page.viewportSize()!.width)
  }).toBe(true)
  await calendar.getByRole('button', { name: /2024年2月28日/ }).click()
  await expect(calendar).toBeHidden()
  await expect(first).toHaveValue('2024-02-28')
  await form.getByRole('button', { name: '应用日期' }).click()
  await expect(page).toHaveURL(url => url.searchParams.get('from') === '2024-02-28')
  expectBounds(new URL(page.url()), { from: '2024-02-28', through: '2024-02-29' })

  await page.goto('/browse/reconciliation?profile=operator&from=2024-02-27&through=2024-02-29')
  const filters = await openBrowseFilters(page)
  await expect(filters.getByRole('textbox', { name: '起始日期', exact: true })).toHaveValue('2024-02-27')
  await filters.getByRole('button', { name: '选择起始日期', exact: true }).click()
  const startCalendar = page.getByRole('dialog', { name: '选择起始日期', exact: true })
  await startCalendar.getByRole('button', { name: /2024年2月28日/ }).click()
  await expect(startCalendar).toBeHidden()

  const cutoff = filters.getByRole('textbox', { name: '截止日期（纽约）' })
  await cutoff.fill('9999-01-01')
  await expect(filters.getByRole('button', { name: '应用', exact: true })).toBeDisabled()
  await cutoff.fill('2024-02-28')
  await filters.getByRole('button', { name: '选择截止日期（纽约）' }).click()
  const cutoffCalendar = page.getByRole('dialog', { name: '选择截止日期（纽约）' })
  await cutoffCalendar.getByRole('button', { name: /2024年2月29日/ }).click()
  await expect(cutoffCalendar).toBeHidden()
  await applyBrowsePeriod(page, 'reconciliation', { from: '2024-02-28', through: '2024-02-29' })
  expect(new URL(page.url()).searchParams.get('asOfDay')).toBe('2024-02-29')
})
