import { randomUUID } from 'node:crypto'
import AxeBuilder from '@axe-core/playwright'
import { expect, type Page } from '@playwright/test'
import type { CatalogItem, Category, LoginResult } from '../../resources/js/wire.ts'
import type { SavedView } from '../../resources/js/reportBrowse.ts'
import { bowlName, connectFixtureDb, fixtureOrigin, lampName, seedScenario, synthetic, wire } from './fixtures.ts'
import { test } from './worker-fixture.ts'

test.skip(synthetic, 'Category management and report filters need real PostgreSQL and Laravel.')

async function capture(page: Page, name: string) {
  const issues = (await new AxeBuilder({ page }).analyze()).violations
  expect(issues.filter(issue => issue.impact === 'serious' || issue.impact === 'critical'), name).toEqual([])
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(await page.evaluate(() => innerWidth))
  const path = test.info().outputPath(`${name}.png`)
  await page.screenshot({ path, animations: 'disabled' })
  await test.info().attach(name, { path, contentType: 'image/png' })
}

async function setup(page: Page, baseURL?: string) {
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  const parent = { id: randomUUID(), label: `合成服装 ${seed.tag}` }
  const child = { id: randomUUID(), label: `海青 ${seed.tag.slice(0, 5)}` }
  const other = { id: randomUUID(), label: `合成法器 ${seed.tag}` }
  const db = await connectFixtureDb()
  try {
    await db.query("INSERT INTO kufang.capability VALUES ($1,'catalog_write',NULL,'direct')", [seed.principal.accountId])
    await db.query(`INSERT INTO kufang.category (id, parent_id, label) VALUES ($1,NULL,$2), ($3,$1,$4), ($5,NULL,$6)`,
      [parent.id, parent.label, child.id, child.label, other.id, other.label])
    await db.query('UPDATE kufang.item SET category_id = $1 WHERE id = $2', [child.id, seed.lamp])
  } finally {
    await db.end()
  }
  await page.goto('/login')
  await page.getByLabel('账号').fill(seed.principal.login)
  await page.getByLabel('密码').fill(seed.principal.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/dashboard$/)
  const csrf = await page.evaluate(() => (JSON.parse(sessionStorage.getItem('kufang.csrf')!) as LoginResult).csrfToken)
  function write<T>(path: string, data: object, method: 'POST' | 'PUT' = 'POST') {
    return wire<T>(page.request, path, { method, origin, data, csrf, status: method === 'POST' ? 201 : 200 })
  }
  return { seed, parent, child, other, childPath: `${parent.label} › ${child.label}`, write }
}

test('stock forest parent selection fixes descendants and 未分类 is independent on both layouts', async ({ page, baseURL, isMobile }) => {
  const { seed, parent, child, childPath } = await setup(page, baseURL)
  await page.goto(`/browse/stock?profile=operator&placeId=${seed.origin}`)
  await expect(page.getByRole('heading', { name: '库存', exact: true })).toBeVisible()
  const rail = page.getByRole('complementary', { name: '库存分类' })
  const phone = page.getByRole('dialog', { name: '分类', exact: true })
  const entry = page.locator('.browse-toolbar').getByRole('button', { name: '分类', exact: true })
  if (isMobile) {
    await expect(rail).toBeHidden()
    await entry.click()
  } else {
    await expect(entry).toBeHidden()
  }
  const picker = isMobile ? phone : rail
  const search = picker.getByRole('searchbox', { name: '搜索分类' })
  await search.fill(childPath)
  const childControl = picker.getByRole('checkbox', { name: childPath, exact: true })
  await expect(childControl).toBeVisible()
  await picker.getByRole('checkbox', { name: childPath, exact: true }).press('Space')
  if (!isMobile) await expect(page).toHaveURL(url => url.searchParams.get('categoryIds') === child.id)
  await picker.getByRole('checkbox', { name: parent.label, exact: true }).click()
  await expect(childControl).toBeChecked()
  await expect(childControl).toBeDisabled()
  await expect(picker.getByText('已包含子分类', { exact: true })).toBeVisible()
  await search.fill('')
  await expect(childControl).toBeVisible()
  await capture(page, isMobile ? 'stock-phone-picker' : 'stock-desktop-rail')
  if (isMobile) {
    await phone.getByRole('button', { name: '应用', exact: true }).click()
    await expect(phone).toBeHidden()
  }
  await expect(page).toHaveURL(url => url.searchParams.get('categoryIds') === parent.id)
  await expect(page.getByText(lampName, { exact: true }).first()).toBeVisible()
  await expect(page.getByText(bowlName, { exact: true })).toHaveCount(0)

  if (isMobile) await entry.click()
  await picker.getByRole('checkbox', { name: '未分类', exact: true }).click()
  if (isMobile) await phone.getByRole('button', { name: '应用', exact: true }).click()
  await expect(page).toHaveURL(url => url.searchParams.get('categoryIds') === parent.id && url.searchParams.get('uncategorized') === 'true')
  await expect(page.getByText(bowlName, { exact: true }).first()).toBeVisible()
  await page.getByRole('button', { name: '移除分类 未分类', exact: true }).click()
  await expect(page).toHaveURL(url => !url.searchParams.has('uncategorized') && url.searchParams.get('categoryIds') === parent.id)
  if (isMobile) {
    await entry.click()
    await phone.getByRole('button', { name: '清除分类', exact: true }).click()
    await phone.getByRole('button', { name: '取消', exact: true }).click()
    await expect(page).toHaveURL(url => url.searchParams.get('categoryIds') === parent.id)
  }
})

test('admin manages counts, create, rename, move and archive with a retained item selection', async ({ page, baseURL }) => {
  const { seed, parent, child, other, childPath, write } = await setup(page, baseURL)
  const disposable = `合成新分类 ${seed.tag}`
  const changed = `合成重命名 ${seed.tag}`
  await page.goto('/admin/catalog')
  await page.getByRole('button', { name: '管理分类', exact: true }).click()
  const tree = page.getByRole('tree', { name: '分类树' })
  const search = page.getByRole('searchbox', { name: '搜索分类' })
  await search.fill(childPath)
  await tree.getByRole('button', { name: parent.label, exact: true }).click()
  await expect(page.getByRole('button', { name: '归档', exact: true })).toBeDisabled()
  await tree.getByRole('button', { name: childPath, exact: true }).click()
  await expect(page.getByText('直接归入此分类的物品：1 种')).toBeVisible()
  await capture(page, 'admin-category-management')
  await page.getByRole('button', { name: '新建分类', exact: true }).click()
  let form = page.getByRole('form', { name: '新建分类', exact: true })
  await form.getByLabel('名称').fill(disposable)
  await form.getByRole('button', { name: '选择上级分类 · 顶级', exact: true }).click()
  let parents = page.getByRole('dialog', { name: '选择上级分类', exact: true })
  await parents.getByRole('searchbox', { name: '搜索分类' }).fill(other.label)
  await parents.getByRole('button', { name: other.label, exact: true }).click()
  await form.getByRole('button', { name: '保存分类' }).click()
  await expect(page.getByRole('heading', { name: `${other.label} › ${disposable}`, exact: true })).toBeVisible()
  await page.getByRole('button', { name: '重命名', exact: true }).click()
  form = page.getByRole('form', { name: '重命名', exact: true })
  await form.getByLabel('名称').fill(changed)
  await form.getByRole('button', { name: '保存分类' }).click()
  await expect(page.getByRole('heading', { name: `${other.label} › ${changed}`, exact: true })).toBeVisible()

  const descendant = `合成孙类 ${seed.tag}`
  await write<Category>('/catalog/categories', { id: randomUUID(), parentId: child.id, label: descendant })
  await page.reload()
  await page.getByRole('button', { name: '管理分类', exact: true }).click()
  await search.fill(childPath)
  await tree.getByRole('button', { name: childPath, exact: true }).click()
  await page.getByRole('button', { name: '移动', exact: true }).click()
  form = page.getByRole('form', { name: '移动', exact: true })
  await form.getByRole('button', { name: `选择上级分类 · ${parent.label}`, exact: true }).click()
  parents = page.getByRole('dialog', { name: '选择上级分类', exact: true })
  await parents.getByRole('searchbox', { name: '搜索分类' }).fill(descendant)
  await expect(parents.getByText('没有匹配的分类。')).toBeVisible()
  await expect(parents.getByRole('button', { name: childPath, exact: true })).toHaveCount(0)
  await capture(page, 'admin-category-move')
  await parents.getByRole('button', { name: '顶级', exact: true }).click()
  await form.getByRole('button', { name: '保存分类' }).click()
  await expect(page.getByRole('heading', { name: child.label, exact: true })).toBeVisible()
  await search.fill(descendant)
  await tree.getByRole('button', { name: `${child.label} › ${descendant}`, exact: true }).click()
  await page.getByRole('button', { name: '归档', exact: true }).click()
  const archive = page.getByRole('dialog', { name: '归档分类', exact: true })
  await archive.getByRole('button', { name: '确认归档', exact: true }).click()
  await expect(page.getByRole('status').filter({ hasText: `已归档：${child.label} › ${descendant}` })).toBeVisible()
  await search.fill(child.label)
  await tree.getByRole('button', { name: child.label, exact: true }).click()
  await page.getByRole('button', { name: '归档', exact: true }).click()
  await capture(page, 'admin-category-archive')
  await archive.getByRole('button', { name: '确认归档', exact: true }).click()
  await expect(page.getByRole('status').filter({ hasText: `已归档：${child.label}` })).toBeVisible()
  await expect(page.getByText('直接归入此分类的物品：1 种')).toBeVisible()

  await page.goto(`/admin/catalog/items/${seed.lamp}`)
  const item = page.getByRole('form', { name: '编辑物品', exact: true })
  const field = item.getByRole('button', { name: `选择分类 · ${child.label} · 已归档`, exact: true })
  await expect(field).toContainText('已归档')
  await field.scrollIntoViewIfNeeded()
  await capture(page, 'item-editor-archived-category')
  await field.click()
  const picker = page.getByRole('dialog', { name: '选择分类', exact: true })
  await expect(picker.getByRole('button', { name: child.label, exact: true })).toHaveCount(0)
  await capture(page, 'item-editor-category-picker')
  await picker.getByRole('button', { name: '未分类', exact: true }).click()
  await expect(item.getByRole('button', { name: '选择分类 · 未分类', exact: true })).toBeVisible()
  await item.getByRole('button', { name: '保存物品', exact: true }).click()
  await expect.poll(async () => (await wire<CatalogItem>(page.request, `/catalog/items/${seed.lamp}`)).categoryId).toBeNull()
})

test('dashboard scope and category distribution share the filter and saved item-bearing views retain it', async ({ page, baseURL }) => {
  const { seed, parent, child, childPath, write } = await setup(page, baseURL)
  await page.goto(`/dashboard?profile=operator&placeId=${seed.origin}`)
  await page.getByRole('button', { name: '总览范围', exact: true }).click()
  const scope = page.getByRole('form', { name: '总览范围' })
  await scope.getByRole('searchbox', { name: '搜索分类' }).fill(parent.label)
  await scope.getByRole('checkbox', { name: parent.label, exact: true }).click()
  await expect(scope.getByRole('checkbox', { name: childPath, exact: true })).toBeDisabled()
  await capture(page, 'dashboard-category-scope')
  await scope.getByRole('button', { name: '应用范围', exact: true }).click()
  await expect(page).toHaveURL(url => url.searchParams.get('categoryIds') === parent.id)
  await expect(page.getByRole('button', { name: `移除分类 ${parent.label}`, exact: true })).toBeVisible()
  await page.getByRole('tab', { name: '按类别', exact: true }).click()
  await expect(page.getByRole('link', { name: childPath, exact: true })).toHaveAttribute('href', /\/browse\/locations/)
  await page.getByRole('button', { name: '筛选分类', exact: true }).click()
  const picker = page.getByRole('dialog', { name: '分类', exact: true })
  await expect(picker.getByRole('checkbox', { name: childPath, exact: true })).toBeDisabled()
  await capture(page, 'dashboard-category-distribution')
  await picker.getByRole('button', { name: '取消', exact: true }).click()

  const saved = await write<SavedView>('/saved-views', { name: '合成分类流动视图', view: 'movements',
    query: { profile: 'operator', categoryIds: [child.id] }, relativePeriod: null })
  await page.goto('/saved-views')
  const entry = page.getByRole('listitem').filter({ has: page.getByRole('heading', { name: saved.name, exact: true }) })
  await entry.getByRole('button', { name: '编辑', exact: true }).click()
  const editor = page.getByRole('form', { name: '编辑已保存视图' })
  await expect(editor.getByRole('button', { name: `移除分类 ${childPath}`, exact: true })).toBeVisible()
  await editor.getByRole('button', { name: '清除分类', exact: true }).click()
  await editor.getByRole('checkbox', { name: '未分类', exact: true }).click()
  await editor.getByRole('button', { name: '保存更改', exact: true }).click()
  await expect(page.getByText('视图已更新。', { exact: true })).toBeVisible()
  await expect.poll(async () => (await wire<SavedView>(page.request, `/saved-views/${saved.id}`)).query).toMatchObject({ uncategorized: true })
  await entry.getByRole('button', { name: '运行视图', exact: true }).click()
  await expect(page).toHaveURL(url => url.pathname === '/browse/movements' && url.searchParams.get('uncategorized') === 'true'
    && !url.searchParams.has('categoryIds'))
})
