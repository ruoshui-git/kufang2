import AxeBuilder from '@axe-core/playwright'
import { expect } from '@playwright/test'
import { fixtureOrigin, lampName, seedScenario, synthetic, wire } from './fixtures.ts'
import { test } from './worker-fixture.ts'
import type { LoginResult } from '../../resources/js/wire.ts'

test.skip(synthetic, 'The shared shell and table checks use native operator reads.')
test.use({ timezoneId: 'Asia/Tokyo' })

test('operator tables fit their default columns and document metadata uses the site timezone', async ({ page, baseURL }, info) => {
  const origin = fixtureOrigin(baseURL)
  const { seed, workflows } = await seedScenario(origin, true)
  await page.goto('/login')
  await page.getByLabel('账号').fill(seed.principal.login)
  await page.getByLabel('密码').fill(seed.principal.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/dashboard$/)

  const desktop = info.project.name !== 'mobile'
  const projectionReads: string[] = []
  page.on('request', request => {
    const { pathname } = new URL(request.url())
    if (/^\/api\/v1\/browse\/(movements|loans)$/.test(pathname)) projectionReads.push(pathname)
  })
  for (const lens of ['movements', 'loans'] as const) {
    for (const grain of desktop ? ['records', 'lines'] : ['lines']) {
      await page.goto(`/browse/${lens}?profile=operator&layout=${grain}&placeId=${seed.temple}`)
      const rows = page.locator('[data-m7-result-row]')
      await expect(rows.first()).toBeVisible()
      const date = page.locator('[data-m7-view-ready] time').first()
      const instant = await date.getAttribute('datetime')
      expect(instant).toBeTruthy()
      const expected = new Intl.DateTimeFormat('sv-SE', { timeZone: 'America/New_York', dateStyle: 'short', timeStyle: 'short' }).format(new Date(instant!))
      await expect(date).toHaveText(expected)

      if (desktop) {
        const main = page.locator('main')
        const geometry = await main.evaluate(element => {
          const style = getComputedStyle(element)
          return { viewport: document.documentElement.clientWidth, page: element.clientWidth,
            gutter: parseFloat(style.paddingLeft) + parseFloat(style.paddingRight),
            content: element.querySelector('section')!.clientWidth }
        })
        expect(geometry.viewport).toBe(1440)
        expect(geometry.page).toBe(geometry.viewport)
        expect(Math.abs(geometry.content - (geometry.viewport - geometry.gutter))).toBeLessThanOrEqual(1)
        const scroller = page.locator('.browse-scroller')
        await expect.poll(() => scroller.evaluate(node => node.scrollWidth - node.clientWidth)).toBeLessThanOrEqual(1)
        const quantity = page.getByRole('columnheader', { name: lens === 'loans' ? '未归还' : '可用变化' }).first()
        await expect(quantity).toBeInViewport({ ratio: 1 })
        await expect(quantity).toHaveCSS('text-align', 'end')
        expect(await rows.first().evaluate(row => getComputedStyle(row.closest('td')!).verticalAlign)).toBe('middle')
      } else if (lens === 'loans') {
        const row = rows.first()
        await expect(row.locator('.item-amount')).toHaveCount(1)
        await expect(row.locator('.item-amount')).toHaveAttribute('aria-label', '未归还')
        const metadata = row.locator('.item-metadata')
        await expect(metadata).toContainText('借出 3 个')
        const metadataBounds = await metadata.boundingBox()
        const dateBounds = await metadata.locator('time').boundingBox()
        expect(dateBounds!.x + dateBounds!.width).toBeLessThanOrEqual(metadataBounds!.x + metadataBounds!.width)
      }
      if (lens === 'movements' && grain === 'lines') {
        const movementRows = desktop ? page.getByRole('row').filter({ has: rows }) : rows
        await expect(movementRows.filter({ hasText: /[+−]\d+ 个 [↑↓]/ }).first()).toBeVisible()
        const facets = page.locator('.browse-movement-types')
        await expect(facets.getByRole('button', { name: '出库 0' })).toHaveCount(0)
        await facets.getByRole('button', { name: '更多类型' }).click()
        await expect(page.getByRole('menuitemcheckbox', { name: '出库', exact: true })).toBeVisible()
        await page.keyboard.press('Escape')
        if (!desktop) await expect(facets).toHaveCSS('flex-wrap', 'nowrap')
      }
    }
    const create = page.locator('.browse-create').getByRole('button', { name: '更多新建选项' })
    await create.click()
    await expect(page.getByRole('menuitem', { name: lens === 'movements' ? '移库' : '归还结算', exact: true })).toBeVisible()
    const audit = await new AxeBuilder({ page }).analyze()
    expect(audit.violations.filter(issue => issue.impact === 'serious' || issue.impact === 'critical')).toEqual([])
    await page.keyboard.press('Escape')
    await expect(create).toBeFocused()
  }
  expect(projectionReads).toEqual([])

  if (!desktop) {
    let release!: () => void
    const blocked = new Promise<void>(resolve => { release = resolve })
    const projection = /\/api\/v1\/browse\/movements\?.*columns=/
    await page.route(projection, async route => {
      await blocked
      await route.continue()
    }, { times: 1 })
    const projected = page.waitForRequest(projection)
    const results = page.locator('.browse-result')
    try {
      await page.goto(`/browse/movements?profile=operator&layout=lines&placeId=${seed.temple}&columns=itemName`)
      await projected
      await expect(results).toHaveAttribute('aria-busy', 'true')
      const before = await results.boundingBox()
      release()
      await expect(results).toHaveAttribute('aria-busy', 'false')
      const after = await results.boundingBox()
      expect(Math.abs(after!.y - before!.y)).toBeLessThanOrEqual(1)
    } finally {
      release()
    }
  }

  await page.goto(`/items/${seed.lamp}`)
  const stockDetail = page.locator('[data-detail-item-report="locations"]')
  await expect(stockDetail.getByRole('columnheader', { name: '可用' })).toHaveCSS('text-align', 'end')
  await expect(stockDetail.locator('td.table-cell-numeric').first()).toHaveCSS('font-variant-numeric', 'tabular-nums')
  await page.goto(`/loans/${workflows!.loan.checkoutId}`)
  const loanDetail = page.locator('[data-detail-loan-allocations="outstanding"]')
  await expect(loanDetail.getByRole('columnheader', { name: '借出' })).toHaveCSS('text-align', 'end')
  await expect(loanDetail.getByRole('columnheader', { name: '待结算' })).toHaveCSS('text-align', 'end')
  await expect(loanDetail.locator('td.table-cell-numeric').first()).toHaveCSS('text-align', 'end')
  await page.goto(`/admin/catalog?q=SYN-LAMP-${seed.tag.toUpperCase()}`)
  const catalog = page.getByRole('table', { name: '物品目录' })
  const catalogCells = catalog.getByRole('row').filter({ has: page.getByRole('link', { name: lampName, exact: true }) }).getByRole('cell')
  await expect(catalogCells).toHaveCount(4)
  for (const cell of await catalogCells.all()) await expect(cell).toHaveCSS('vertical-align', 'middle')

  const { csrfToken } = await page.evaluate(() => JSON.parse(sessionStorage.getItem('kufang.csrf') ?? 'null') as LoginResult)
  await wire(page.request, `/counts/${workflows!.count.id}/confirm`, {
    method: 'POST', origin, csrf: csrfToken, status: 201, data: { reviewDigest: workflows!.count.reviewDigest },
  })
  await page.goto(`/browse/counts?profile=operator&placeId=${seed.countPlace}`)
  await expect(page.getByRole('navigation', { name: '当前位置' }).getByText('盘点记录', { exact: true })).toBeVisible()
  const summary = page.getByRole('region', { name: '查询合计' })
  await expect(summary).toContainText('盘盈')
  await expect(summary).not.toContainText(/\b(increase|decrease|difference)\b/)
  await summary.getByRole('button', { name: '全部数量明细' }).click()
  const details = page.locator('.totals-popover')
  await expect(details).toContainText('盘亏')
  await expect(details).not.toContainText(/\b(increase|decrease|difference)\b/)
})
