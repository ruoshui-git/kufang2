import AxeBuilder from '@axe-core/playwright'
import { expect } from '@playwright/test'
import { test } from './worker-fixture.ts'
import { fixtureOrigin, seedScenario, synthetic } from './fixtures.ts'

test.skip(synthetic, 'The operations menu uses current native grants.')

test('operation navigation uses current grants and works with keyboard and touch', async ({ page, baseURL }) => {
  const { seed } = await seedScenario(fixtureOrigin(baseURL), false)
  await page.goto('/operations')
  await expect(page).toHaveURL(/\/login$/)
  await page.getByLabel('账号').fill(seed.principal.login)
  await page.getByLabel('密码').fill(seed.principal.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/holdings$/)

  const operationLink = page.getByRole('navigation', { name: '主导航' }).getByRole('link', { name: '作业', exact: true })
  await operationLink.focus()
  expect((await operationLink.boundingBox())?.height).toBeGreaterThanOrEqual(44)
  await page.keyboard.press('Enter')
  await expect(page).toHaveURL(/\/operations$/)
  await expect(page.getByRole('heading', { name: '作业', exact: true })).toBeVisible()
  await expect(page.getByRole('link', { name: '入库', exact: true })).toBeVisible()
  await expect(page.getByRole('link', { name: '开始盘点' })).toBeVisible()
  await expect(page.getByRole('link', { name: '登记损坏' })).toHaveCount(0)

  const accessibility = await new AxeBuilder({ page }).analyze()
  expect(accessibility.violations.filter(issue => issue.impact === 'serious' || issue.impact === 'critical')).toEqual([])
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  const path = test.info().outputPath('operations.png')
  await page.screenshot({ path, fullPage: true })
  await test.info().attach('operations', { path, contentType: 'image/png' })
})
