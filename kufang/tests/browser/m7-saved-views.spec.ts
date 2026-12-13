import { expect } from '@playwright/test'
import { fixtureOrigin, lampName, seedScenario, synthetic } from './fixtures.ts'
import { test } from './worker-fixture.ts'

test.skip(synthetic, 'This scenario uses native saved-view commands and browse reads.')

test('save an operator stock view, edit its search and run the saved definition', async ({ page, baseURL }) => {
  const { seed } = await seedScenario(fixtureOrigin(baseURL), false)
  await page.goto('/login')
  await page.getByLabel('账号').fill(seed.principal.login)
  await page.getByLabel('密码').fill(seed.principal.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/dashboard$/)
  await page.goto('/browse/stock?profile=operator')
  await expect(page.locator('[data-m7-view-ready]')).toBeVisible()
  await page.getByRole('button', { name: '保存视图' }).click()
  const dialog = page.getByRole('dialog', { name: '保存视图' })
  await dialog.getByLabel('视图名称').fill('合成库存查询')
  await dialog.getByRole('button', { name: '保存', exact: true }).click()
  await expect(page.getByRole('status').filter({ hasText: '视图已保存。' })).toBeVisible()

  await page.goto('/saved-views')
  await expect(page.getByRole('heading', { name: '合成库存查询' })).toBeVisible()
  await page.getByRole('button', { name: '编辑', exact: true }).click()
  const editor = page.getByRole('form', { name: '编辑已保存视图' })
  await editor.getByLabel('视图名称').fill('合成灯具查询')
  await editor.getByRole('searchbox', { name: '搜索库存' }).fill(lampName)
  await editor.getByRole('button', { name: '保存更改' }).click()
  await expect(page.getByRole('heading', { name: '合成灯具查询' })).toBeVisible()
  await page.getByRole('button', { name: '运行视图' }).click()
  await expect(page).toHaveURL(url => url.pathname === '/browse/stock' && url.searchParams.get('profile') === 'operator'
    && url.searchParams.get('q') === lampName)
  await expect(page.locator('[data-m7-result-row]')).toHaveCount(1)
  await expect(page.locator('[data-m7-result-row]')).toContainText(lampName)
})
