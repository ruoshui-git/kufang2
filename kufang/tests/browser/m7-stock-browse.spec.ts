import AxeBuilder from '@axe-core/playwright'
import { expect, type Page, type Route } from '@playwright/test'
import { test } from './worker-fixture.ts'
import { fixtureOrigin, seedScenario, synthetic, wire } from './fixtures.ts'
import type { LoginResult } from '../../resources/js/wire.ts'
import type { OperatorResult, OperatorRow, PrefixGroup } from '../../resources/js/components/browse/stockRegistry.ts'

test.skip(synthetic, 'The proof mounts OperatorBrowse in the authenticated Laravel/Inertia document.')

test('M7IR-S09 legacy report cutoff keeps the New York offset and rejects spring gaps', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  await page.setExtraHTTPHeaders({ 'X-P3A-Clock': '2026-12-01T17:00:00.000000Z' })
  await page.goto('/login')
  await page.getByLabel('账号').fill(seed.principal.login)
  await page.getByLabel('密码').fill(seed.principal.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/dashboard$/)
  await page.goto('/browse/stock?asOf=2026-11-01T06%3A30%3A00.123456Z')
  const form = page.getByRole('form', { name: '报表筛选' })
  await expect(form).toBeVisible()
  await expect(form.locator('input[type=datetime-local]')).toHaveCount(0)
  const day = form.getByRole('textbox', { name: /^截止日期（纽约）/ })
  await expect(day).toHaveValue('2026-11-01')
  const time = form.getByRole('group', { name: '截止时间（纽约）', exact: true })
  await expect(time).not.toHaveAttribute('aria-invalid', 'true')
  for (const [segment, value] of [['hour', '01'], ['minute', '30'], ['second', '00']]) {
    await expect(time.locator(`[data-segment=${segment}]`)).toHaveText(value!)
  }
  const submit = form.getByRole('button', { name: '应用筛选' })
  const applied = page.waitForResponse(response => {
    const url = new URL(response.url())
    return url.pathname === '/api/v1/browse/stock' && url.searchParams.get('asOf') === '2026-11-01T06:30:00.123456Z'
  })
  await submit.click()
  expect((await applied).status()).toBe(200)
  await expect(page).toHaveURL(url => url.searchParams.get('asOf') === '2026-11-01T06:30:00.123456Z')
  await expect(form.getByRole('combobox', { name: /^纽约时间偏移/ })).toContainText('UTC-05:00')
  await day.fill('2026-03-08')
  await time.locator('[data-segment=hour]').pressSequentially('02')
  await expect(form.getByText('该纽约时间不存在。')).toBeVisible()
  await expect(time).toHaveAttribute('aria-invalid', 'true')
  await expect(submit).toBeDisabled()
  await time.locator('[data-segment=hour]').pressSequentially('03')
  await time.locator('[data-segment=second]').pressSequentially('17')
  await expect(submit).toBeEnabled()
  await submit.click()
  await expect(page).toHaveURL(url => url.searchParams.get('asOf') === '2026-03-08T03:30:17-04:00')
  const restrictions = page.getByLabel('生效筛选条件')
  await expect.soft(restrictions).not.toContainText(/GMT|T\d{2}:\d{2}:[\d.]+Z/)
  await expect(restrictions).toContainText('2026-03-08 03:30:17（纽约时间）')
})

const pageScript = /(<script[^>]*data-page="app"[^>]*>)([\s\S]*?)(<\/script>)/
const asOf = '2026-12-01T17:00:00.000000Z'
const attachmentId = '00000000-0000-4000-8000-000000000111'
const coverItemId = '00000000-0000-4000-8000-000000000021'
const attachment = `/api/v1/attachments/${attachmentId}/thumbnail`
const preview = `/api/v1/attachments/${attachmentId}/preview`
const previewImage = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGPQyPADAAGaAN+A3Q0vAAAAAElFTkSuQmCC', 'base64')
const fixtureImage = '<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32"><rect width="32" height="32" fill="#28684e"/></svg>'
const columns = [
  ['itemName', '物品名称'], ['itemCode', '物品编号'], ['available', '可用'], ['baseUnit', '单位'], ['category', '分类'],
  ['placeLabel', '库位名称'], ['placeCodePath', '库位路径'], ['lot', '批次'], ['serial', '序列号'],
  ['locationCount', '库位数'], ['lotCount', '批次数'],
].map(([key, label]) => ({ key: key!, label: label!, type: 'text' as const }))

function row(index: number, grouped: boolean): OperatorRow {
  const code = index > 20 ? 'B' : index <= 10 ? 'A1' : 'A2'
  return {
    id: [null, `synthetic-${index}`, null, null],
    cells: {
      itemName: `合成灯具 ${index}`, itemCode: `${code}-${index}`, available: '123456789012345678.0001',
      baseUnit: index > 20 ? 'syn-box' : 'ea', category: '电器', lot: 'L1', serial: 'SN-1', placeLabel: '测试库位', placeCodePath: 'TEST / A',
      locationCount: '1', lotCount: '1',
    },
    groupKey: grouped ? (index > 20 ? ['syn-box', 'B'] : ['ea', code]) : undefined,
    links: [],
    operator: {
      links: [],
      thumbnail: index === 1 ? { state: 'ready', url: attachment, itemId: coverItemId, attachmentId, placeId: null } : index === 2 ? { state: 'pending', url: null, itemId: coverItemId, attachmentId, placeId: null } : null,
    },
  }
}
function totals(rowCount: string): OperatorResult['totals'] {
  return {
    rowCount,
    byUnit: [{ baseUnit: 'ea', quantities: { available: '987654321098765432.0001', loaned: '2', damaged: '0', total: '987654321098765434.0001' } }],
  }
}
const prefixes: PrefixGroup[] = [
  { key: ['ea'], parentKey: null, label: '个', childCount: '2', totals: totals('20') },
  { key: ['ea', 'A1'], parentKey: ['ea'], label: '灯具甲组', childCount: '10', totals: totals('10') },
  { key: ['ea', 'A2'], parentKey: ['ea'], label: '灯具乙组', childCount: '10', totals: totals('10') },
  { key: ['syn-box'], parentKey: null, label: '合成箱', childCount: '1', totals: totals('4') },
  { key: ['syn-box', 'B'], parentKey: ['syn-box'], label: '灯具丙组', childCount: '4', totals: totals('4') },
]

function fixture(params: URLSearchParams, restarted = false): OperatorResult {
  const grouped = params.has('groupBy')
  const cursor = params.has('cursor')
  const empty = params.get('q') === '没有结果'
  const all = Array.from({ length: 24 }, (_, index) => row(index + 1, grouped))
  const matching = empty ? [] : restarted ? [row(24, grouped)] : all
  const first = matching.slice(0, 16)
  const second = matching.slice(16)
  return {
    view: 'stock',
    columns,
    query: {
      profile: 'operator', sort: params.get('sort') ?? 'itemCode', direction: params.get('direction') ?? 'asc',
      groupBy: grouped ? ['baseUnit', 'itemCode'] : [], columns: columns.map(column => column.key),
      asOf: params.get('asOf'), asOfDay: params.get('asOfDay'),
    },
    asOf: params.has('asOf') ? new Date(params.get('asOf')!).toISOString() : asOf,
    restrictions: [],
    rows: cursor ? second : first,
    totals: totals(String(matching.length)),
    groups: [],
    nextCursor: !cursor && second.length ? 'global-next' : null,
    operator: {
      prefixGroups: !grouped ? [] : restarted ? prefixes.slice(3) : cursor ? prefixes.slice(2) : prefixes.slice(0, 3),
      matchedItemCount: String(matching.length), facets: {},
    },
  }
}

async function openProof(page: Page, origin: string, query: string, wide = false) {
  const { seed } = await seedScenario(origin, false)
  await wire<LoginResult>(page.request, '/session', {
    method: 'POST', origin, data: { login: seed.principal.login, password: seed.principal.password },
  })
  if (wide) {
    await page.addInitScript(accountId => {
      for (const formFactor of ['phone', 'wide']) {
        const key = `kufang.browse.display.${accountId}.stock.locationDetail-lotDetail-serialDetail.${formFactor}`
        localStorage.setItem(key, JSON.stringify({
          widths: { itemCode: 260, category: 260, place: 300, lot: 200, serial: 200 },
          layout: null,
        }))
      }
    }, seed.principal.accountId)
  }
  // The worker owns the component only. Mount it through the real resolver and
  // shell, with a synthetic additive response, without editing the page route.
  await page.route(url => url.pathname === '/browse/stock' && url.searchParams.get('profile') === 'operator', async route => {
    const url = new URL(route.request().url())
    const response = await route.fetch({ url: new URL('/browse/stock', url).href })
    const html = await response.text()
    expect(html).toMatch(pageScript)
    await route.fulfill({
      response,
      body: html.replace(pageScript, (_whole, begin: string, json: string, end: string) => {
        const props = JSON.parse(json)
        props.component = 'OperatorBrowse'
        props.url = url.pathname + url.search
        props.props.data = fixture(url.searchParams)
        return begin + JSON.stringify(props).replaceAll('<', '\\u003c') + end
      }),
    })
  })
  await page.goto(`/browse/stock?profile=operator${query}`)
  await expect(page.locator('[data-m7-view-ready]')).toBeVisible()
}

async function send(route: Route, data: unknown) {
  await route.fulfill({ json: { data } })
}

test('M7IR4-01 stock cutoff rejects an hour entered before the date and accepts a fully cleared cutoff', async ({ page, baseURL }) => {
  await openProof(page, fixtureOrigin(baseURL), '')
  await page.getByRole('button', { name: '筛选', exact: true }).click()
  await page.getByLabel('截止方式').click()
  await page.getByRole('option', { name: '按纽约时间' }).click()
  const apply = page.getByRole('button', { name: '应用', exact: true })
  const time = page.getByRole('group', { name: '截止时间（纽约）', exact: true })
  const hour = time.locator('[data-segment=hour]')
  await expect(apply).toBeEnabled()
  await hour.pressSequentially('01')
  await expect(apply).toBeDisabled()
  await expect(page.getByText('请输入完整时间。')).toBeVisible()
  await expect(time).toHaveAttribute('aria-invalid', 'true')
  await hour.press('Backspace')
  await expect(apply).toBeEnabled()
  await expect(time).not.toHaveAttribute('aria-invalid', 'true')

  const day = page.getByRole('textbox', { name: '截止日期（纽约）', exact: true })
  await day.fill('2026-1')
  await expect(apply).toBeDisabled()
  await expect(page.getByText('请输入有效日期（YYYY-MM-DD）。')).toBeVisible()
  await day.clear()
  await expect(apply).toBeEnabled()
})

test('UTable spans both server prefixes, pins identity, resizes and roves with a global cursor', async ({ page, baseURL, isMobile }) => {
  const requests: URLSearchParams[] = []
  let denyCursor = false
  let restarted = false
  await page.route(`**${attachment}`, route => route.fulfill({ body: fixtureImage, contentType: 'image/svg+xml' }))
  await page.route('**/api/v1/browse/stock?*', async route => {
    const params = new URL(route.request().url()).searchParams
    requests.push(params)
    if (params.has('cursor') && denyCursor) {
      restarted = true
      await route.fulfill({ status: 422, json: { error: { code: 'INVALID_FIELD', field: '/cursor' } } })
      return
    }
    await send(route, fixture(params, restarted))
  })
  await openProof(page, fixtureOrigin(baseURL), '&groupBy=baseUnit,itemCode&locationDetail=true&lotDetail=true&serialDetail=true', true)
  await expect(page.getByRole('tab', { name: isMobile ? '列表' : '表格' })).toHaveAttribute('aria-selected', 'true')
  if (isMobile) await page.getByRole('tab', { name: '表格' }).click()
  const table = page.getByRole('table', { name: '库存结果' })
  const headers = await table.getByRole('columnheader').count()
  const first = table.getByRole('button', { name: '个', exact: true })
  const child = table.getByRole('button', { name: '灯具甲组', exact: true })
  await expect(first.locator('xpath=ancestor::td')).toHaveAttribute('colspan', String(headers))
  await expect(child.locator('xpath=ancestor::td')).toHaveAttribute('colspan', String(headers))
  await expect(table.locator('[data-browse-focus][tabindex="0"]')).toHaveCount(1)
  await first.focus()
  await page.keyboard.press('ArrowDown')
  await expect(child).toBeFocused()
  await page.keyboard.press('ArrowDown')
  await expect(table.locator('[data-m7-result-row]').first()).toBeFocused()
  await page.keyboard.press('Home')
  await expect(first).toBeFocused()

  const identity = table.getByRole('columnheader', { name: /物品名称/ })
  await expect(identity).toHaveCSS('position', 'sticky')
  const resize = table.getByRole('separator', { name: '调整物品名称列宽' })
  await resize.focus()
  const initialWidth = Number(await resize.getAttribute('aria-valuenow'))
  await page.keyboard.press('ArrowLeft')
  await expect(resize).toHaveAttribute('aria-valuenow', String(initialWidth - 8))
  if (!isMobile) {
    const handle = (await resize.boundingBox())!
    await page.mouse.move(handle.x + handle.width / 2, handle.y + handle.height / 2)
    await page.mouse.down()
    await page.mouse.move(handle.x + handle.width / 2 + 20, handle.y + handle.height / 2)
    await page.mouse.up()
    await expect(resize).toHaveAttribute('aria-valuenow', String(initialWidth + 12))
  } else {
    const handle = (await resize.boundingBox())!
    const touch = await page.context().newCDPSession(page)
    try {
      const point = { x: handle.x + handle.width / 2, y: handle.y + handle.height / 2 }
      await touch.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [point] })
      await touch.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ ...point, x: point.x - 20 }] })
      await touch.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] })
      await expect(resize).toHaveAttribute('aria-valuenow', String(initialWidth - 28))
    } finally {
      await touch.detach()
    }
    await page.keyboard.press('End')
    await expect(identity).not.toHaveCSS('position', 'sticky')
    await page.keyboard.press('Home')
    await expect(identity).toHaveCSS('position', 'sticky')
  }
  const scroller = page.locator('.browse-scroller')
  await scroller.evaluate(el => { el.scrollLeft = 180; el.scrollTop = 100 })
  await expect.poll(() => identity.evaluate(el => {
    const origin = el.closest('.browse-scroller')!.getBoundingClientRect()
    return Math.abs(el.getBoundingClientRect().left - origin.left)
  })).toBeLessThan(2)
  await expect.poll(() => child.evaluate(el => {
    const parent = el.closest('table')!.querySelector('.browse-first-band')!
    return Math.abs(el.closest('tr')!.getBoundingClientRect().top - parent.getBoundingClientRect().bottom)
  })).toBeLessThan(2)

  await first.click()
  await expect(first).toBeFocused()
  await expect(first).toHaveAttribute('aria-expanded', 'false')
  await expect(table.locator('[data-m7-result-row]')).toHaveCount(0)
  await expect(page.getByRole('region', { name: '查询合计' })).toContainText('987654321098765432.0001')
  await page.locator('[data-m7-load-more]').click()
  await expect(table.getByRole('button', { name: '灯具丙组' })).toBeVisible()
  await expect(table.locator('[data-m7-result-row]')).toHaveCount(4)
  expect(requests.at(-1)?.get('cursor')).toBe('global-next')
  expect(requests.at(-1)?.has('asOf')).toBe(false)
  expect(requests.at(-1)?.has('asOfDay')).toBe(false)
  expect(requests.at(-1)?.has('groupKey')).toBe(false)

  await page.reload()
  denyCursor = true
  await page.locator('[data-m7-load-more]').click()
  await expect(page.getByRole('status').filter({ hasText: '已从第一页重新加载' })).toBeVisible()
  await expect(page.locator('[data-m7-result-row]')).toHaveCount(1)
  await expect(page.getByText('灯具甲组', { exact: true })).toHaveCount(0)
  await expect(page.locator('[data-m7-thumbnail]')).toHaveCount(0)
  expect(requests.at(-1)?.has('cursor')).toBe(false)
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true)
  const axe = await new AxeBuilder({ page }).analyze()
  expect(axe.violations.filter(issue => issue.impact === 'serious' || issue.impact === 'critical')).toEqual([])
})

test('stock Back reauthorizes the document and replays the fresh cursor before restoring row focus', async ({ page, baseURL }) => {
  let cursorReads = 0
  await page.route('**/api/v1/browse/stock?*', async route => {
    const params = new URL(route.request().url()).searchParams
    if (params.has('cursor')) cursorReads++
    await send(route, fixture(params))
  })
  await openProof(page, fixtureOrigin(baseURL), '')
  const rows = page.locator('[data-m7-result-row]')
  await page.locator('[data-m7-load-more]').click()
  await expect(rows).toHaveCount(24)
  const previousRow = rows.filter({ hasText: '合成灯具 22' })
  await previousRow.focus()
  await expect(previousRow).toBeFocused()
  await expect.poll(() => page.evaluate(() => sessionStorage.getItem('kufang.stock.positions')))
    .toMatch(/"focus":"[0-9a-f]{64}"/)

  const search = page.getByRole('searchbox', { name: '搜索库存' })
  await search.fill('没有结果')
  await search.press('Enter')
  await expect(page.getByText('没有匹配的库存', { exact: true })).toBeVisible()
  const reauthorized = page.waitForResponse(response => {
    const url = new URL(response.url())
    return response.request().isNavigationRequest() && url.pathname === '/browse/stock'
      && url.searchParams.get('profile') === 'operator' && !url.searchParams.has('q')
  })
  await page.goBack()
  expect((await reauthorized).status()).toBe(200)
  await expect(rows).toHaveCount(24)
  await expect(previousRow).toBeFocused()
  expect(cursorReads).toBe(2)
})

test('stock keeps the previous result inert during a refresh and supports retry after a transport failure', async ({ page, baseURL }) => {
  let unblock!: () => void
  const pending = new Promise<void>(resolve => { unblock = resolve })
  let fail = true
  await page.route('**/api/v1/browse/stock?*', async route => {
    if (fail) {
      fail = false
      await pending
      await route.abort('failed')
      return
    }
    await send(route, fixture(new URL(route.request().url()).searchParams))
  })
  await openProof(page, fixtureOrigin(baseURL), '')
  const rows = page.locator('[data-m7-result-row]')
  const search = page.getByRole('searchbox', { name: '搜索库存' })
  try {
    await search.fill('合成')
    await search.press('Enter')
    await expect(page.getByText('正在更新筛选条件，仍显示上次查询结果。')).toBeVisible()
    await expect(rows).toHaveCount(16)
    await expect(page.locator('.browse-result')).toHaveAttribute('inert', '')
    await expect(page.locator('[data-m7-view-ready]')).toHaveCount(0)
  } finally {
    unblock()
  }
  await expect(page.getByRole('alert')).toContainText('仍显示上次查询结果。')
  await expect(rows).toHaveCount(16)
  await page.getByRole('button', { name: '重试', exact: true }).click()
  await expect(page.locator('[data-m7-view-ready]')).toBeVisible()
  await expect(page.getByRole('alert')).toHaveCount(0)
})

test('stock remembers layout independently at phone and desktop widths', async ({ page, baseURL }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await openProof(page, fixtureOrigin(baseURL), '')
  const table = page.getByRole('tab', { name: '表格' })
  const list = page.getByRole('tab', { name: '列表' })
  const cards = page.getByRole('tab', { name: '卡片' })
  await expect(table).toHaveAttribute('aria-selected', 'true')
  await cards.click()
  await page.setViewportSize({ width: 390, height: 844 })
  await expect(list).toHaveAttribute('aria-selected', 'true')
  await table.click()
  await page.setViewportSize({ width: 1440, height: 900 })
  await expect(cards).toHaveAttribute('aria-selected', 'true')
  await page.setViewportSize({ width: 390, height: 844 })
  await expect(table).toHaveAttribute('aria-selected', 'true')
})

test('stock stages hierarchy and history, resolves exact scan, switches layouts and clears denied data', async ({ page, baseURL, isMobile }) => {
  const params: URLSearchParams[] = []
  let revoked = false
  const placeId = '00000000-0000-4000-8000-000000000001'
  await page.route(`**${attachment}`, route => route.fulfill({ body: fixtureImage, contentType: 'image/svg+xml' }))
  await page.route(`**/api/v1/operator/items/${coverItemId}/images`, route => send(route, {
    itemId: coverItemId, images: [{ attachmentId, placeId: null, role: 'cover', previewUrl: preview, thumbnailUrl: attachment }],
  }))
  await page.route(`**${preview}`, route => route.fulfill(revoked
    ? { status: 404, body: '' } : { body: previewImage, contentType: 'image/png' }))
  await page.route('**/api/v1/operator/places*', route => {
    const parent = new URL(route.request().url()).searchParams.get('parentId')
    const code = parent ? 'S1' : 'R1'
    const segment = { code, label: parent ? '测试库架' : '测试库房' }
    return send(route, {
      rows: [{
        id: parent ? placeId : '00000000-0000-4000-8000-000000000002',
        ...segment, childCount: parent ? 0 : 1, pathSegments: parent ? [{ code: 'R1', label: '测试库房' }, segment] : [segment],
      }],
      nextCursor: null,
    })
  })
  await page.route('**/api/v1/scan/candidates?*', route => send(route, {
    matches: [
      { type: 'item', id: '00000000-0000-4000-8000-000000000021', itemId: null, code: 'ITEM', label: '合成物品', codePath: null },
      { type: 'place', id: placeId, itemId: null, code: 'ITEM', label: '合成库位', codePath: 'R1 / S1' },
    ],
  }))
  await page.route('**/api/v1/browse/stock?*', async route => {
    const query = new URL(route.request().url()).searchParams
    params.push(query)
    if (query.get('q') === '拒绝') await route.fulfill({ status: 403, json: { error: { code: 'FORBIDDEN', field: null } } })
    else await send(route, fixture(query))
  })
  await openProof(page, fixtureOrigin(baseURL), '')
  const first = page.locator('[data-m7-result-row]').first()
  await expect(first).toContainText('合成灯具 1')
  if (!isMobile) await expect(page.getByRole('columnheader')).toHaveText(['图片', '物品名称', '物品编号', '可用', '单位', '分类', '位置', '批次'])
  await page.getByRole('tab', { name: '卡片' }).click()
  await expect(page.getByRole('table')).toHaveCount(0)
  const coverButton = page.getByRole('button', { name: '查看封面：合成灯具 1' })
  await coverButton.click()
  const lightbox = page.getByRole('dialog', { name: '合成灯具 1' })
  await expect(lightbox.getByRole('img', { name: '合成灯具 1的图片' })).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(lightbox).toBeHidden()
  revoked = true
  await coverButton.click()
  await expect(lightbox.getByText('图片不可用')).toBeVisible()
  await page.keyboard.press('Escape')

  await page.getByRole('button', { name: '筛选', exact: true }).click()
  await page.getByRole('button', { name: '库位范围' }).click()
  const root = page.getByRole('treeitem', { name: /R1.*测试库房/ })
  await root.focus()
  await page.keyboard.press('ArrowRight')
  const shelf = page.getByRole('treeitem', { name: /S1.*测试库架/ })
  await expect(shelf).toBeVisible()
  await shelf.click()
  await expect(page.getByText('1 个已选范围')).toBeVisible()
  await page.getByRole('button', { name: '取消', exact: true }).click()
  expect(params).toHaveLength(0)
  await page.getByRole('button', { name: '筛选', exact: true }).click()
  await page.getByRole('textbox', { name: '截止日期（纽约）', exact: true }).fill('2026-11-15')
  await page.getByRole('button', { name: '应用', exact: true }).click()
  await expect(page.getByText('历史库存', { exact: true })).toBeVisible()
  await expect.poll(() => params.at(-1)?.get('asOfDay')).toBe('2026-11-15')
  await page.getByRole('button', { name: '回到现在' }).click()
  await expect.poll(() => params.at(-1)?.has('asOfDay')).toBe(false)

  await page.getByRole('button', { name: '筛选', exact: true }).click()
  await page.getByLabel('截止方式').click()
  await page.getByRole('option', { name: '按纽约时间' }).click()
  await expect(page.locator('input[type=datetime-local]')).toHaveCount(0)
  await page.getByRole('textbox', { name: '截止日期（纽约）', exact: true }).fill('2026-11-01')
  const time = page.getByRole('group', { name: '截止时间（纽约）', exact: true })
  await time.locator('[data-segment=hour]').pressSequentially('01')
  await time.locator('[data-segment=minute]').pressSequentially('30')
  await time.locator('[data-segment=second]').pressSequentially('00')
  await expect(page.getByRole('button', { name: '应用', exact: true })).toBeDisabled()
  await page.getByLabel('纽约时间偏移').click()
  await page.getByRole('option', { name: 'UTC-05:00' }).click()
  await page.getByRole('button', { name: '应用', exact: true }).click()
  await expect.poll(() => params.at(-1)?.get('asOf')).toBe('2026-11-01T01:30:00-05:00')
  const chip = page.locator('.browse-chip').filter({ hasText: '历史截止' })
  const banner = page.getByText(/^截至 /)
  await expect.soft(chip).not.toContainText(/T\d{2}:\d{2}:[\d.]+(?:Z|[+-]\d\d:\d\d)/)
  await expect.soft(banner).not.toContainText(/GMT/)
  await expect.soft(chip).toContainText('历史截止 · 2026-11-01 01:30 UTC-05:00（纽约时间）')
  await expect(banner).toHaveText('截至 2026-11-01 01:30 UTC-05:00（纽约时间）')
  await page.getByRole('button', { name: '回到现在' }).click()

  await page.getByRole('button', { name: '扫码', exact: true }).click()
  await page.getByRole('searchbox', { name: '扫描或输入编码' }).fill('ITEM')
  await page.getByRole('searchbox', { name: '扫描或输入编码' }).press('Enter')
  await page.getByRole('button', { name: /库位 · 合成库位/ }).click()
  await expect.poll(() => params.at(-1)?.get('placeId')).toBe(placeId)
  await expect(page.getByRole('button', { name: '移除库位' })).toBeVisible()

  const search = page.getByRole('searchbox', { name: '搜索库存' })
  await search.fill('没有结果')
  await expect(page.getByText('没有匹配的库存', { exact: true })).toBeVisible()
  await page.getByRole('button', { name: '库存操作' }).click()
  await page.getByRole('menuitem', { name: '清除筛选' }).click()
  await expect.poll(() => params.at(-1)?.get('q')).toBe('没有结果')
  expect(params.at(-1)?.has('placeId')).toBe(false)
  await search.fill('拒绝')
  await search.press('Enter')
  await expect(page.getByText('无权查看库存', { exact: true })).toBeVisible()
  await expect(page.locator('[data-m7-view-ready]')).toHaveCount(0)
  await expect(page.locator('[data-m7-thumbnail]')).toHaveCount(0)
})
