import AxeBuilder from '@axe-core/playwright'
import { expect } from '@playwright/test'
import { test } from './worker-fixture.ts'
import { fixtureOrigin, seedScenario, synthetic } from './fixtures.ts'

test.skip(synthetic, 'The operations menu uses current native grants.')

test('operation navigation uses current grants and works with keyboard and touch', async ({ page, baseURL }) => {
  const { seed } = await seedScenario(fixtureOrigin(baseURL), false)
  const externalRequests: string[] = []
  await page.route('**/*', route => {
    const origin = new URL(route.request().url()).origin
    if (origin === new URL(fixtureOrigin(baseURL)).origin) return route.continue()
    externalRequests.push(origin)
    return route.abort()
  })
  await page.goto('/operations')
  await expect(page).toHaveURL(/\/login$/)
  if (process.env.KUFANG_UI_ENVIRONMENT === 'development') {
    await expect(page.getByText('开发', { exact: true })).toBeVisible()
  }
  await page.getByLabel('账号').fill(seed.principal.login)
  await page.getByLabel('密码').fill(seed.principal.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/dashboard$/)
  if (process.env.KUFANG_UI_ENVIRONMENT === 'development') {
    await expect(page.getByText('开发', { exact: true })).toBeVisible()
  }

  const primary = page.getByRole('navigation', { name: '主导航' })
  await expect(primary.getByRole('link')).toHaveText(['首页', '库存', '货物流动', '借用', '更多'])
  for (const name of ['首页', '库存', '货物流动', '借用', '更多']) {
    const icon = primary.getByRole('link', { name, exact: true }).locator('svg')
    await expect(icon).toBeVisible()
    await expect(icon.locator('path, rect, circle, line').first()).toBeAttached()
  }
  await expect(page.getByRole('button', { name: '收件箱' }).locator('svg')).toBeVisible()
  const stockMenu = primary.getByRole('button', { name: '展开库存导航' })
  if (test.info().project.name === 'mobile') {
    await expect(stockMenu).toHaveCount(0)
  } else {
    await stockMenu.focus()
    await page.keyboard.press('Enter')
    await expect(page.getByRole('menuitem', { name: '库存列表' })).toBeVisible()
    await expect(page).toHaveURL(/\/dashboard$/)
    await page.keyboard.press('Escape')
    await expect(stockMenu).toBeFocused()
  }
  const more = primary.getByRole('link', { name: '更多', exact: true })
  await more.focus()
  expect((await more.boundingBox())?.height).toBeGreaterThanOrEqual(44)
  await page.keyboard.press('Enter')
  await expect(page).toHaveURL(/\/more$/)
  const work = page.getByRole('link', { name: '作业', exact: true })
  await work.focus()
  await page.keyboard.press('Enter')
  await expect(page).toHaveURL(/\/operations$/)
  await expect(page.getByRole('heading', { name: '作业', exact: true })).toBeVisible()
  await expect(page.getByRole('link', { name: '入库', exact: true })).toBeVisible()
  await expect(page.getByRole('link', { name: '开始盘点' })).toBeVisible()
  await expect(page.getByRole('link', { name: '登记损坏' })).toHaveCount(0)

  // D-097 moves display preferences to Settings and D-099.2 uses percentages.
  await expect(page.getByRole('form', { name: '显示设置' })).toHaveCount(0)
  await page.goto('/operations#display-preferences')
  await expect(page).toHaveURL(/\/settings$/)
  const settings = page.getByRole('form', { name: '显示设置' })
  await settings.getByRole('combobox', { name: '列表间距' }).click()
  await page.getByRole('option', { name: '超紧凑', exact: true }).click()
  await settings.getByRole('combobox', { name: '文字大小' }).click()
  await page.getByRole('option', { name: '125%', exact: true }).click()
  await settings.getByRole('button', { name: '保存显示设置' }).click()
  await expect(settings.getByRole('status')).toHaveText('显示设置已保存。')
  await expect(page.locator('html')).toHaveAttribute('data-density', 'xcompact')
  await expect(page.locator('html')).toHaveAttribute('data-text-size', '125')
  await page.reload()
  await expect(settings.getByRole('combobox', { name: '列表间距' })).toHaveText('超紧凑')
  const account = page.getByRole('button', { name: '账户菜单' })
  await expect(account).toContainText(seed.principal.login)
  await account.click()
  await expect(page.getByRole('menuitem', { name: '退出登录' })).toBeVisible()
  await expect(page.getByRole('menuitem', { name: '设置' })).toHaveAttribute('href', '/settings')
  await page.keyboard.press('Escape')
  await expect(settings.getByRole('combobox', { name: '文字大小' })).toHaveText('125%')

  const accessibility = await new AxeBuilder({ page }).analyze()
  expect(accessibility.violations.filter(issue => issue.impact === 'serious' || issue.impact === 'critical')).toEqual([])
  expect(externalRequests).toEqual([])
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  const path = test.info().outputPath('settings.png')
  await page.screenshot({ path, fullPage: true })
  await test.info().attach('settings', { path, contentType: 'image/png' })
})
