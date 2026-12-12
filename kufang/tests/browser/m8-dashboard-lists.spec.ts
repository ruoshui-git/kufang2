import { randomUUID } from 'node:crypto'
import AxeBuilder from '@axe-core/playwright'
import { expect, type Page } from '@playwright/test'
import type { LoginResult } from '../../resources/js/wire.ts'
import { connectFixtureDb, fixtureOrigin, seedScenario, synthetic, wire } from './fixtures.ts'
import { test } from './worker-fixture.ts'

test.skip(synthetic, 'Dashboard full lists read the authorized stock relation.')

async function capture(page: Page, name: string) {
  const { violations } = await new AxeBuilder({ page }).analyze()
  expect(violations.filter(issue => issue.impact === 'serious' || issue.impact === 'critical')).toEqual([])
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true)
  const path = test.info().outputPath(`${name}.png`)
  await page.screenshot({ path, animations: 'disabled', fullPage: true })
  await test.info().attach(name, { path, contentType: 'image/png' })
}

test('dashboard discloses capped categories and empty places and opens equivalent paged lists', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  const items = Array.from({ length: 12 }, () => ({ itemId: randomUUID(), categoryId: randomUUID() }))
  const db = await connectFixtureDb()
  try {
    await db.query('BEGIN')
    for (const [index, item] of items.entries()) {
      const key = String(index + 1).padStart(2, '0')
      await db.query('INSERT INTO kufang.category (id,label) VALUES ($1,$2)', [item.categoryId, `合成分类 ${key} ${seed.tag}`])
      await db.query("INSERT INTO kufang.item (id,name,base_unit,tracking,category_id) VALUES ($1,$2,'ea','none',$3)",
        [item.itemId, `合成物品 ${key}`, item.categoryId])
      await db.query('INSERT INTO kufang.item_code VALUES ($1,$2,true)', [`SYN-DASHBOARD-${seed.tag.toUpperCase()}-${key}`, item.itemId])
      await db.query(
        "INSERT INTO kufang.place (id,parent_id,room_id,code,label,kind,storable) VALUES ($1,$2,$2,$3,$4,'shelf',true)",
        [randomUUID(), seed.origin, `EMPTY-${key}`, `合成空库位 ${key}`],
      )
    }
    await db.query('COMMIT')
  } finally {
    await db.end()
  }

  await page.goto('/login')
  await page.getByLabel('账号').fill(seed.principal.login)
  await page.getByLabel('密码').fill(seed.principal.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/dashboard$/)
  const { csrfToken } = await page.evaluate(() => JSON.parse(sessionStorage.getItem('kufang.csrf')!) as LoginResult)
  await wire(page.request, '/receipts', {
    method: 'POST', status: 201, origin, csrf: csrfToken,
    data: {
      effectiveAt: null,
      lines: items.map(({ itemId }) => ({
        itemId, entryUnit: 'ea', qty: '1', to: seed.origin, allocations: [{ lotId: null, unitId: null, qty: '1' }],
      })),
    },
  })

  await page.goto('/dashboard')
  await page.getByRole('tab', { name: '按库位', exact: true }).click()
  await expect(page.locator('[data-dashboard-cap=distribution]')).toHaveCount(0)
  await page.getByRole('tab', { name: '按类别', exact: true }).click()
  const categoryNote = page.locator('[data-dashboard-cap=distribution]')
  await expect(categoryNote).toContainText('前 10 个 · 共 13 个')
  const categoryLink = categoryNote.getByRole('link', { name: '查看全部', exact: true })
  const categoryHref = new URL((await categoryLink.getAttribute('href'))!, origin)
  expect(categoryHref.pathname).toBe('/dashboard/lists')
  expect(Object.fromEntries(categoryHref.searchParams)).toEqual({ panel: 'category' })

  await page.getByRole('button', { name: '空库位 · 13' }).click()
  const emptyNote = page.locator('[data-dashboard-cap=empty]')
  await expect(emptyNote).toContainText('前 10 个 · 共 13 个')
  await expect(page.getByRole('list', { name: '空库位' }).getByRole('listitem')).toHaveCount(10)
  await capture(page, 'dashboard-top-ten')
  const emptyLink = emptyNote.getByRole('link', { name: '查看全部', exact: true })
  await emptyLink.click()
  await expect(page).toHaveURL(/\/dashboard\/lists\?panel=empty$/)
  const listPage = page.locator('[data-dashboard-list]')
  await expect(page.getByRole('navigation', { name: '主导航' }).getByRole('link', { name: '首页' }))
    .toHaveAttribute('aria-current', 'page')
  await expect(listPage.getByRole('heading', { name: '空库位', exact: true })).toBeVisible()
  await expect(listPage.getByRole('listitem')).toHaveCount(13)
  await capture(page, 'dashboard-full-empty-places')

  categoryHref.searchParams.set('limit', '4')
  await page.goto(categoryHref.href)
  await expect(listPage.getByRole('heading', { name: '按类别查看库存分布', exact: true })).toBeVisible()
  await expect(listPage.getByText('共 13 个', { exact: false })).toBeVisible()
  const rows = listPage.getByRole('listitem')
  await expect(rows).toHaveCount(4)
  const first = await rows.getByRole('link').allTextContents()
  await capture(page, 'dashboard-full-category-list')
  await listPage.getByRole('link', { name: '下一页' }).click()
  await expect(page).toHaveURL(url => url.searchParams.get('panel') === 'category' && url.searchParams.has('cursor'))
  await expect(rows).toHaveCount(4)
  const second = await rows.getByRole('link').allTextContents()
  expect(second.some(label => first.includes(label))).toBe(false)

  categoryHref.searchParams.set('asOfDay', '2026-10-15')
  await page.goto(categoryHref.href)
  await expect(rows).toHaveCount(4)
  await page.context().setExtraHTTPHeaders({ 'X-P3A-Clock': '2026-10-15T18:00:00.000000Z' })
  await listPage.getByRole('link', { name: '下一页' }).click()
  await expect(rows).toHaveCount(4)
  expect(await rows.getByRole('link').allTextContents()).toEqual(second)

  await page.goto('/dashboard/lists?panel=empty&uncategorized=1')
  await listPage.getByRole('link', { name: '返回首页' }).click()
  const chip = page.getByRole('group', { name: '所选分类' })
  await expect(chip).toContainText('未分类')
  await page.getByRole('button', { name: '刷新', exact: true }).click()
  await expect(page).toHaveURL(url => ['1', 'true'].includes(url.searchParams.get('uncategorized') ?? ''))
  await expect(chip).toContainText('未分类')
})
