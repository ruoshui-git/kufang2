import AxeBuilder from '@axe-core/playwright'
import { expect } from '@playwright/test'
import { test } from './worker-fixture.ts'
import { fixtureOrigin, lampName, seedScenario, synthetic } from './fixtures.ts'

test.skip(synthetic, 'M4 report acceptance uses the native ledger and HTTP authorization.')

test('dashboard, all browse routes, historical filters and saved views work at the configured viewport', async ({ page, baseURL }) => {
  const { seed } = await seedScenario(fixtureOrigin(baseURL), true)
  await page.goto('/dashboard')
  await expect(page).toHaveURL(/\/login$/)
  await page.getByLabel('账号').fill(seed.principal.login)
  await page.getByLabel('密码').fill(seed.principal.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/dashboard$/)

  async function evidence(name: string) {
    const result = await new AxeBuilder({ page }).analyze()
    expect(result.violations.filter(issue => issue.impact === 'serious' || issue.impact === 'critical')).toEqual([])
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
    const path = test.info().outputPath(`${name}.png`)
    await page.screenshot({ path, fullPage: true })
    await test.info().attach(name, { path, contentType: 'image/png' })
  }

  await page.goto(`/dashboard?placeId=${seed.origin}`)
  await expect(page.getByRole('heading', { name: '库房总览', exact: true })).toBeVisible()
  for (const name of ['库存概览', '货物流动', '近期货物流动', '借出中', '批次效期', '库存分布']) {
    await expect(page.getByRole('heading', { name, exact: true })).toBeVisible()
  }
  await expect(page.getByRole('navigation', { name: '快捷作业' }).getByRole('link', { name: '入库', exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: '总览范围' })).toBeVisible()
  await evidence('m4-dashboard')
  await page.getByRole('link', { name: '查看库存', exact: true }).click()
  await expect(page).toHaveURL(/\/browse\/stock\?.*asOf=/)
  await expect(page.getByRole('cell', { name: lampName })).toBeVisible()
  await expect(page.getByLabel('生效筛选条件')).toContainText('历史查询')
  await expect(page.getByRole('link', { name: '登记损坏', exact: true })).toHaveCount(0)

  await page.getByLabel('搜索', { exact: true }).fill(lampName)
  await page.getByRole('button', { name: '应用筛选' }).click()
  await expect(page.getByRole('cell', { name: lampName })).toBeVisible()
  await page.getByText('排序、分组与显示列').click()
  await page.getByLabel('第一分组').selectOption('baseUnit')
  await page.getByRole('button', { name: '应用筛选' }).click()
  const collapse = page.getByRole('button', { name: '折叠分组' })
  await expect(collapse).toBeVisible()
  await collapse.click()
  await expect(page.getByRole('cell', { name: lampName })).toBeHidden()
  await expect(page.getByRole('region', { name: '查询合计' })).toContainText('结果行数')
  await page.getByRole('button', { name: '展开分组' }).click()
  await evidence('m4-stock')

  for (const [view, label] of [
    ['expiry', '效期'], ['locations', '库位'], ['damage', '损坏'], ['loans', '借用'],
    ['movements', '流动记录'], ['counts', '盘点'], ['activities', '活动'], ['reconciliation', '库存收支'],
  ]) {
    await page.getByLabel('报表视图').selectOption(view)
    await expect(page).toHaveURL(new RegExp(`/browse/${view}\\?`))
    await expect(page.getByRole('heading', { name: label, exact: true })).toBeVisible()
    await expect(page.getByRole('region', { name: '查询合计' })).toBeVisible()
    await evidence(`m4-${view}`)
  }
  await page.getByRole('button', { name: '保存当前视图' }).click()
  await page.getByLabel('视图名称').fill('合成最近库存收支')
  await page.getByLabel('最近天数（可选）').fill('30')
  await page.getByRole('button', { name: '保存视图', exact: true }).click()
  await expect(page.getByRole('status').filter({ hasText: '已保存' })).toContainText('合成最近库存收支')
  await page.getByRole('link', { name: '已保存视图' }).click()
  await expect(page.getByRole('heading', { name: '合成最近库存收支' })).toBeVisible()
  await page.getByRole('button', { name: '编辑', exact: true }).click()
  await page.getByLabel('视图名称').fill('合成可编辑库存收支')
  await page.getByRole('button', { name: '保存更改' }).click()
  await expect(page.getByRole('heading', { name: '合成可编辑库存收支' })).toBeVisible()
  await evidence('m4-saved-views')
  await page.getByRole('button', { name: '运行视图' }).click()
  await expect(page).toHaveURL(/\/browse\/reconciliation\?.*asOf=/)
  await expect(page.getByLabel('生效筛选条件')).toContainText('起始日期')
  await page.getByRole('link', { name: '已保存视图' }).click()
  await page.getByRole('button', { name: '删除', exact: true }).click()
  await page.getByRole('button', { name: '确认删除' }).click()
  await expect(page.getByRole('heading', { name: '还没有可查看的已保存视图', exact: true })).toBeVisible()
})

test('hidden explicit scope clears prior report rows and keeps the failed selection', async ({ page, baseURL }) => {
  const { seed } = await seedScenario(fixtureOrigin(baseURL), false)
  await page.goto('/login')
  await page.getByLabel('账号').fill(seed.principal.login)
  await page.getByLabel('密码').fill(seed.principal.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/dashboard$/)
  await page.goto('/browse/stock')
  await expect(page.getByRole('region', { name: '查询合计' })).toBeVisible()
  await expect(page.getByRole('cell', { name: lampName })).toBeVisible()
  await page.getByText('按标识筛选').click()
  await page.getByLabel('物品编号标识').fill('10000000-0000-4000-8000-000000000000')
  await page.getByRole('button', { name: '应用筛选' }).click()
  await expect(page.getByRole('alert')).toContainText('找不到该记录')
  await expect(page.getByRole('region', { name: '查询合计' })).toHaveCount(0)
  await expect(page.getByLabel('物品编号标识')).toHaveValue('10000000-0000-4000-8000-000000000000')
})
