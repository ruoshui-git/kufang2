import AxeBuilder from '@axe-core/playwright'
import { expect, type Page } from '@playwright/test'
import { fixtureOrigin, seedScenario, synthetic, wire } from './fixtures.ts'
import { test } from './worker-fixture.ts'
import type { LoginResult } from '../../resources/js/wire.ts'
import type { BrowseResult } from '../../resources/js/reportBrowse.ts'

test.skip(synthetic, 'Settings uses authenticated account preferences.')

async function signedIn(page: Page, baseURL?: string) {
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  await page.goto('/login')
  await page.getByLabel('账号').fill(seed.principal.login)
  await page.getByLabel('密码').fill(seed.principal.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/dashboard$/)
  const { csrfToken } = await page.evaluate(() => JSON.parse(sessionStorage.getItem('kufang.csrf') ?? 'null') as LoginResult)
  return { origin, csrfToken }
}

async function choose(page: Page, label: string) {
  await page.getByRole('button', { name: /^日期预设/ }).click()
  await page.getByRole('menuitem', { name: label, exact: true }).click()
}

async function captureSettings(page: Page, name: string) {
  const path = test.info().outputPath(`${name}.png`)
  await page.screenshot({ path, fullPage: true, animations: 'disabled' })
  await test.info().attach(name, { path, contentType: 'image/png' })
}

test('D-097 applies five display scales and wraps keyboard-accessible settings at 200%', async ({ page, baseURL }) => {
  await signedIn(page, baseURL)
  await page.goto('/more')
  await page.getByRole('link', { name: '设置', exact: true }).click()
  await expect(page).toHaveURL(/\/settings$/)
  const scale = page.getByRole('combobox', { name: '文字大小' })
  const sample = page.locator('.settings-sample')
  const save = page.getByRole('button', { name: '保存显示设置' })

  const sizes = [100, 125, 150, 175, 200]
  const option = (percent: number) => page.getByRole('option', { name: `${percent}%`, exact: true })
  for (const [index, percent] of sizes.entries()) {
    await scale.focus()
    await page.keyboard.press('Enter')
    await expect(option(sizes[Math.max(index - 1, 0)])).toBeFocused()
    await page.keyboard.press('Home')
    await expect(option(100)).toBeFocused()
    for (const size of sizes.slice(1, index + 1)) {
      await page.keyboard.press('ArrowDown')
      await expect(option(size)).toBeFocused()
    }
    await page.keyboard.press('Enter')
    await expect(scale).toHaveText(`${percent}%`)
    await expect(sample).toHaveCSS('font-size', `${14 * percent / 100}px`)
    if (index > 0) await expect(page.locator('html')).toHaveAttribute('data-text-size', String(percent - 25))
    await save.focus()
    await page.keyboard.press('Enter')
    await expect(page.getByText('显示设置已保存。')).toBeVisible()
    await expect(page.locator('html')).toHaveAttribute('data-text-size', String(percent))
    for (const name of ['列表间距', '文字大小']) {
      const value = page.getByRole('combobox', { name }).locator('[data-slot=value]')
      await expect.poll(() => value.evaluate(element => {
        const text = new Range()
        text.selectNodeContents(element)
        const bounds = element.getBoundingClientRect()
        const glyphs = text.getBoundingClientRect()
        return glyphs.top >= bounds.top - 1 && glyphs.bottom <= bounds.bottom + 1
          && glyphs.left >= bounds.left - 1 && glyphs.right <= bounds.right + 1
      })).toBe(true)
    }
    await captureSettings(page, `settings-${percent}`)
  }
  await page.reload()
  await expect(scale).toHaveText('200%')
  const navigation = page.getByRole('navigation', { name: '主导航' })
  for (const link of await navigation.getByRole('link').all()) {
    await expect(link).toBeVisible()
    expect((await link.boundingBox())!.height).toBeGreaterThanOrEqual(44)
  }
  const date = page.getByRole('button', { name: /^日期预设/ })
  await date.focus()
  await page.keyboard.press('Enter')
  await expect(page.getByRole('menuitem', { name: '全部时间' })).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(date).toBeFocused()
  await choose(page, '自定义 · 固定日期')
  await page.getByRole('textbox', { name: /^起始日期/ }).fill('2024-02-29')
  await page.getByRole('textbox', { name: /^结束日期/ }).fill('2025-03-01')
  const saveDates = page.getByRole('button', { name: '保存默认日期范围' })
  await expect(saveDates).toBeDisabled()
  await expect(page.getByText('日期范围最多 366 天。')).toBeVisible()
  await page.getByRole('textbox', { name: /^结束日期/ }).fill('2024-03-03')
  await expect(page.getByText('不会随日期移动')).toBeVisible()
  await saveDates.focus()
  await page.keyboard.press('Enter')
  await expect(page.getByText('默认日期范围已保存。')).toBeVisible()
  await page.reload()
  await expect(page.getByRole('textbox', { name: /^起始日期/ })).toHaveValue('2024-02-29')
  await expect(page.getByRole('textbox', { name: /^结束日期/ })).toHaveValue('2024-03-03')
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true)
  const accessibility = await new AxeBuilder({ page }).analyze()
  expect(accessibility.violations.filter(issue => issue.impact === 'serious' || issue.impact === 'critical')).toEqual([])
})

test('dashboard all time and inherited ranges preserve live links, saved-view scope and export bounds', async ({ page, baseURL }) => {
  const { origin, csrfToken } = await signedIn(page, baseURL)
  await page.context().setExtraHTTPHeaders({ 'X-P3A-Clock': '2026-10-15T16:00:00.000000Z' })
  await page.goto('/settings')
  const presets = page.getByRole('button', { name: /^日期预设/ })
  await presets.click()
  await expect(page.getByRole('menuitem', { name: '全部时间', exact: true })).toBeVisible()
  await captureSettings(page, 'settings-date-presets')
  await page.getByRole('menuitem', { name: '自定义 · 固定日期', exact: true }).click()
  await page.getByRole('textbox', { name: /^起始日期/ }).fill('2026-10-01')
  await page.getByRole('textbox', { name: /^结束日期/ }).fill('2026-10-15')
  await expect(page.getByText('不会随日期移动')).toBeVisible()
  await captureSettings(page, 'settings-date-fixed')
  await choose(page, '自定义 · 近 N 天')
  const days = page.getByRole('spinbutton', { name: '最近天数' })
  await days.fill('367')
  const save = page.getByRole('button', { name: '保存默认日期范围' })
  await expect(save).toBeDisabled()
  await days.fill('12')
  await expect(page.getByText('随日期移动', { exact: true })).toBeVisible()
  await captureSettings(page, 'settings-date-rolling')
  await save.click()
  await expect(page.getByText('默认日期范围已保存。')).toBeVisible()
  await page.goto('/dashboard')
  const period = page.getByRole('button', { name: /^流动日期/ })
  await expect(period).toContainText('默认日期范围 · 近12天 · 2026-10-04 至 2026-10-15')
  const record = page.getByRole('link', { name: '查看记录', exact: true })
  const bounded = new URL((await record.getAttribute('href'))!, origin)
  expect(Object.fromEntries(bounded.searchParams)).toMatchObject({ from: '2026-10-04', through: '2026-10-15', periodMode: 'explicit' })
  expect(bounded.searchParams.has('asOf')).toBe(false)

  await period.click()
  await choose(page, '全部时间')
  await page.getByRole('button', { name: '应用日期' }).click()
  await expect(period).toHaveText('流动日期 · 全部时间')
  await page.reload()
  await expect(page).toHaveURL(url => url.searchParams.get('movementPeriod') === 'all')
  const all = new URL((await record.getAttribute('href'))!, origin)
  expect(all.searchParams.get('periodMode')).toBe('explicit')
  for (const key of ['from', 'through', 'asOf', 'asOfDay']) expect(all.searchParams.has(key)).toBe(false)
  await record.click()
  await expect(page.getByText('默认日期范围', { exact: false })).toHaveCount(0)

  const saved = await wire<{ id: string }>(page.request, '/saved-views', {
    method: 'POST', origin, csrf: csrfToken, status: 201,
    data: { name: 'Synthetic unbounded operations', view: 'movements', query: { profile: 'operator' }, relativePeriod: null },
  })
  const run = await wire<BrowseResult>(page.request, `/saved-views/${saved.id}/run`)
  expect(run.query.from).toBeNull()
  await page.goto('/saved-views')
  await page.getByRole('button', { name: '运行视图', exact: true }).click()
  await expect(page).toHaveURL(url => url.pathname === '/browse/movements' && url.searchParams.get('periodMode') === 'explicit')
  await expect(page.getByText('默认日期范围', { exact: false })).toHaveCount(0)
  await page.goto('/browse/movements?profile=operator')
  await page.getByRole('button', { name: '结果操作' }).click()
  await page.getByRole('menuitem', { name: /导出/ }).click()
  const preview = page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1/exports/preview')
  await page.getByRole('button', { name: '预览导出', exact: true }).click()
  const params = new URL((await preview).url()).searchParams
  expect(params.get('from')).toBe('2026-10-04')
  expect(params.get('through')).toBe('2026-10-15')
  expect(params.has('periodMode')).toBe(false)
})

test('install guidance follows platform, prompt dismissal and installed events', async ({ page, baseURL }) => {
  await signedIn(page, baseURL)
  await page.addInitScript(() => {
    Object.defineProperty(navigator, 'userAgent', { configurable: true, value: 'Mozilla/5.0 (Windows NT 10.0) Edg/143.0.1' })
  })
  await page.goto('/settings')
  const install = page.getByRole('region', { name: '安装应用' })
  await expect(install.getByText(/Edge.*应用/)).toBeVisible()
  await page.evaluate(() => {
    const prompt = new Event('beforeinstallprompt', { cancelable: true })
    Object.defineProperty(prompt, 'prompt', {
      value: () => {
        document.body.dataset.installPrompt = 'shown'
        return Promise.resolve()
      },
    })
    window.dispatchEvent(prompt)
  })
  await install.getByRole('button', { name: '安装应用' }).click()
  await expect(page.locator('body')).toHaveAttribute('data-install-prompt', 'shown')
  await expect(install.getByText(/Edge.*应用/)).toBeVisible()
  await page.evaluate(() => window.dispatchEvent(new Event('appinstalled')))
  await expect(install.getByRole('status')).toHaveText('已安装')
})

test('install guidance covers iOS and Android and recognizes standalone before mounting', async ({ page, baseURL }) => {
  await signedIn(page, baseURL)
  await page.addInitScript(() => {
    Object.defineProperty(navigator, 'userAgent', { configurable: true,
      value: location.hash === '#android' ? 'Mozilla/5.0 (Linux; Android 15)' : 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0)' })
    Object.defineProperty(navigator, 'standalone', { configurable: true, value: location.hash === '#ios-standalone' })
    if (location.hash === '#display-mode') {
      const matchMedia = window.matchMedia.bind(window)
      window.matchMedia = (query) => {
        const result = matchMedia(query)
        if (query === '(display-mode: standalone)') Object.defineProperty(result, 'matches', { value: true })
        return result
      }
    }
  })
  const install = page.getByRole('region', { name: '安装应用' })
  await page.goto('/settings#ios')
  await expect(install.getByText(/Safari.*分享.*添加到主屏幕/)).toBeVisible()
  for (const hash of ['android', 'ios-standalone', 'display-mode']) {
    await page.goto('/more')
    await page.goto(`/settings#${hash}`)
    if (hash === 'android') await expect(install.getByText(/Chrome.*安装应用.*添加到主屏幕/)).toBeVisible()
    else await expect(install.getByRole('status')).toHaveText('已安装')
  }
})
