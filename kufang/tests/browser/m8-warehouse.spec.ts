import { randomUUID } from 'node:crypto'
import AxeBuilder from '@axe-core/playwright'
import { expect, type Page } from '@playwright/test'
import { test } from './worker-fixture.ts'
import { connectFixtureDb, fixtureOrigin, seedScenario, synthetic, wire } from './fixtures.ts'
import type { AdminPlace, LoginResult } from '../../resources/js/wire.ts'

test.skip(synthetic, 'Warehouse uses the real Laravel and PostgreSQL place and stock relations.')

async function capture(page: Page, name: string) {
  const audit = await new AxeBuilder({ page }).analyze()
  expect(audit.violations.filter(issue => issue.impact === 'serious' || issue.impact === 'critical'), name).toEqual([])
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(await page.evaluate(() => innerWidth))
  const path = test.info().outputPath(`${name}.png`)
  await page.screenshot({ path, fullPage: !test.info().project.use.isMobile, animations: 'disabled' })
  await test.info().attach(name, { path, contentType: 'image/png' })
}

async function fixture(page: Page, baseURL: string | undefined, manage = false) {
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  const db = await connectFixtureDb()
  try {
    const scoped = manage ? ['commission', 'retire_place'] : ['commission']
    await db.query(`INSERT INTO kufang.capability (account_id,name,place_id,mode)
      SELECT $1,name,$2,'direct' FROM unnest($3::text[]) AS name`, [seed.principal.accountId, seed.temple, scoped])
    if (manage) await db.query("INSERT INTO kufang.capability VALUES ($1,'manage_places',NULL,'direct')", [seed.principal.accountId])
  } finally {
    await db.end()
  }

  await page.goto('/login')
  await page.getByLabel('账号').fill(seed.principal.login)
  await page.getByLabel('密码').fill(seed.principal.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL('/dashboard')
  const { csrfToken } = await page.evaluate(() => JSON.parse(sessionStorage.getItem('kufang.csrf')!) as LoginResult)
  function post<T>(path: string, data: object) {
    return wire<T>(page.request, path, { method: 'POST', origin, csrf: csrfToken, data, status: 201 })
  }
  return { seed, post }
}

test('warehouse tree shows room and subtree stock and launches only the exact place', async ({ page, baseURL, isMobile }) => {
  const { seed, post } = await fixture(page, baseURL, true)
  const shelf = randomUUID()
  const room = randomUUID()
  await post('/places', { id: shelf, parentId: seed.origin, kind: 'shelf', storable: true, code: 'SHELF', label: '合成服装架' })
  await post('/places', { id: room, parentId: seed.temple, kind: 'room', storable: true, code: 'SETUP', label: '合成调试库房' })
  await post('/receipts', { lines: [{ itemId: seed.lamp, qty: '3', entryUnit: 'ea', to: shelf,
    allocations: [{ lotId: null, unitId: null, qty: '3' }],
  }] })

  await page.goto('/operations')
  await expect(page.getByText('启用库房', { exact: true })).toHaveCount(0)
  await expect(page.getByRole('link', { name: '开始盘点' })).toBeVisible()
  await page.goto('/warehouse')
  const nav = isMobile ? page.getByRole('navigation', { name: '库存导航' }) : page.getByRole('menu')
  if (!isMobile) await page.getByRole('button', { name: '展开库存导航' }).click()
  await expect(nav.getByText('库位', { exact: true })).toBeVisible()
  await expect(nav.getByText('库房', { exact: true })).toBeVisible()
  if (isMobile) {
    await expect.poll(() => nav.getByRole('link').evaluateAll(links =>
      new Set(links.map(link => link.getBoundingClientRect().top)).size)).toBe(1)
  } else {
    await page.keyboard.press('Escape')
  }

  const near = page.getByRole('treeitem', { name: /合成测试库房/ })
  await near.click()
  const origin = page.getByRole('treeitem', { name: /合成起始库位/ })
  await origin.click()
  await expect(origin).toContainText('本库房 2 种 · 10 ea')
  await expect(origin).toContainText('含下级 2 种 · 13 ea')
  await expect(page.getByRole('treeitem', { name: /合成服装架/ })).toBeVisible()
  const detail = page.getByRole('region', { name: '合成起始库位' })
  await expect(detail.getByRole('heading', { name: '本库房' })).toBeVisible()
  await expect(detail.getByRole('heading', { name: '含下级' })).toBeVisible()
  await expect(detail.getByRole('link', { name: '查看库存' })).toHaveAttribute('href', `/browse/locations?profile=operator&placeId=${seed.origin}`)
  await capture(page, 'warehouse-operations')
  const count = detail.getByRole('link', { name: '盘点', exact: true })
  if (isMobile) {
    await count.scrollIntoViewIfNeeded()
    await capture(page, 'warehouse-operations-details')
  }
  await count.click()
  const countScope = page.getByRole('heading', { name: '本次盘点范围' })
  await expect(countScope).toBeVisible()
  await expect(countScope.locator('..')).toContainText('合成起始库位')
  await expect(countScope.locator('..')).not.toContainText('合成服装架')
  await expect(countScope.locator('..')).not.toContainText('合成盘点库位')

  await page.goto('/warehouse?q=SETUP')
  await expect(page.getByText('调试中', { exact: true })).toBeVisible()
  await expect(page.getByRole('link', { name: '盘点', exact: true })).toHaveCount(0)
  await page.getByRole('link', { name: '启用', exact: true }).click()
  await expect(page).toHaveURL(new RegExp(`/admin/places/rooms/${room}/go-live$`))
  await expect(page.getByText(/还没有经过审核的期初库存/)).toBeVisible()
  await post('/openings/replace', { roomId: room, expectedRevision: 0, targets: [] })
  await page.reload()
  await page.getByRole('checkbox', { name: '我确认永久启用此库房' }).check()
  await page.getByRole('button', { name: '确认启用库房' }).click()
  await expect(page.getByText(/库房已启用/)).toBeVisible()
  await page.goto('/warehouse?q=SETUP')
  await expect(page.getByRole('link', { name: '启用', exact: true })).toHaveCount(0)
  await expect(page.getByRole('link', { name: '盘点', exact: true })).toBeVisible()
})

test('warehouse structure opens the native editor and directly creates, renames and retires a shelf', async ({ page, baseURL, isMobile }) => {
  const { seed } = await fixture(page, baseURL, true)
  await page.goto(`/admin/places?parentId=${seed.temple}&includeRetired=true`)
  await expect(page).toHaveURL(url => url.pathname === '/warehouse' && url.searchParams.get('view') === 'structure'
    && url.searchParams.get('parentId') === seed.temple && url.searchParams.get('includeRetired') === 'true')
  await expect(page.getByRole('heading', { name: /结构管理/ })).toBeVisible()
  await expect(page.getByRole('link', { name: '库房作业' })).toHaveAttribute('href', `/warehouse?parentId=${seed.temple}`)
  await capture(page, 'warehouse-structure')

  const trigger = page.getByRole('button', { name: '添加下级 · 合成起始库位' })
  await trigger.click()
  const editor = page.getByRole('dialog', { name: '新建库位' })
  await expect(editor).toHaveAttribute('data-side', isMobile ? 'bottom' : 'right')
  await editor.getByLabel('库位编码').fill('DIRECT')
  await editor.getByLabel('库位名称').fill('合成新货架')
  await editor.getByLabel('可直接存放库存').check()
  await expect(editor.getByText(/保存后的路径：.*\/ORIGIN\/DIRECT/)).toBeVisible()
  await capture(page, 'warehouse-structure-editor')
  await page.keyboard.press('Escape')
  await expect(editor).toHaveCount(0)
  await expect(trigger).toBeFocused()
  await trigger.click()
  await editor.getByLabel('库位编码').fill('DIRECT')
  await editor.getByLabel('库位名称').fill('合成新货架')
  await editor.getByLabel('可直接存放库存').check()
  await editor.getByRole('button', { name: '保存库位' }).click()
  await page.getByRole('button', { name: /合成新货架 · .*\/ORIGIN\/DIRECT/ }).click()
  const edit = page.getByRole('dialog', { name: '合成新货架' })
  const stock = await edit.getByRole('link', { name: '查看库存' }).getAttribute('href')
  const id = new URL(stock!, page.url()).searchParams.get('placeId')
  expect(await wire<AdminPlace>(page.request, `/places/${id}`)).toMatchObject({ storable: true, parentId: seed.origin, kind: 'shelf' })
  await edit.getByLabel('库位名称').fill('合成改名货架')
  await edit.getByRole('button', { name: '保存库位' }).click()
  await page.getByRole('button', { name: /合成改名货架 ·/ }).click()
  const retire = page.waitForResponse(response => response.request().method() === 'POST'
    && new URL(response.url()).pathname === `/api/v1/places/${id}/retire`)
  page.once('dialog', dialog => dialog.accept())
  await page.getByRole('button', { name: '停用库位' }).click()
  expect((await retire).status()).toBe(200)
  await expect(page).toHaveURL(url => url.pathname === '/warehouse' && url.searchParams.get('view') === 'structure'
    && url.searchParams.get('includeRetired') === 'true' && !url.searchParams.has('q'))
  expect(await wire<AdminPlace>(page.request, `/places/${id}`)).toMatchObject({ retired: true, label: '合成改名货架' })
})
