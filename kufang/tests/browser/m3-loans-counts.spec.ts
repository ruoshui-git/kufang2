import AxeBuilder from '@axe-core/playwright'
import { expect, type Page } from '@playwright/test'
import { test } from './worker-fixture.ts'
import { randomUUID } from 'node:crypto'
import { chooseMenuOption, connectFixtureDb, destinationLabel, fixtureOrigin, lampName, openEditorDisclosure, seedScenario, synthetic, wire } from './fixtures.ts'
import type { Count, Draft, Loan, LoginResult, Posted, EventRecord } from '../../resources/js/wire.ts'

test.skip(synthetic, 'Loan and count workflows exercise the native posting and authorization engine.')

async function login(page: Page, actor: { login: string; password: string }) {
  await page.goto('/login')
  await page.getByLabel('账号').fill(actor.login)
  await page.getByLabel('密码').fill(actor.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/dashboard$/)
  return page.evaluate(() => JSON.parse(sessionStorage.getItem('kufang.csrf')!) as LoginResult)
}

async function capture(page: Page, name: string) {
  const results = await new AxeBuilder({ page }).analyze()
  expect(results.violations.filter(rule => rule.impact === 'serious' || rule.impact === 'critical')).toEqual([])
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  const path = test.info().outputPath(`${name}.png`)
  await page.screenshot({ path, fullPage: true })
  await test.info().attach(name, { path, contentType: 'image/png' })
}

async function confirmDraft(page: Page) {
  await expect(page).toHaveURL(/\/drafts\/[a-f0-9-]+$/)
  const confirm = page.getByRole('button', { name: '确认入账', exact: true })
  await expect(confirm).toBeEnabled()
  const response = page.waitForResponse(entry => entry.url().endsWith('/confirm') && entry.request().method() === 'POST')
  await confirm.click()
  const result = await response
  expect(result.status()).toBe(201)
  await expect(page).toHaveURL(/\/events\/\d+\/print$/)
  const eventId = new URL(page.url()).pathname.split('/')[2]!
  return wire<Posted>(page.request, `/events/${eventId}`)
}

test('replacing a pending checkout lookup shows a cancellation notice', async ({ page, baseURL }) => {
  const { seed } = await seedScenario(fixtureOrigin(baseURL), false)
  await login(page, seed.principal)
  await page.goto('/loans/new')
  const query = page.getByLabel('搜索借用人')
  const lookup = page.getByRole('button', { name: '查找借用人', exact: true })
  let release!: () => void
  const held = new Promise<void>(resolve => { release = resolve })
  await page.route(url => url.pathname === '/api/v1/people/members' && url.searchParams.get('q') === '旧查询',
    async route => {
      await held
      await route.fulfill({ json: { data: { rows: [{ id: seed.lamp, displayName: '过时借用人' }], nextCursor: null } } })
    })
  try {
    await query.fill('旧查询')
    const requested = page.waitForRequest(request => new URL(request.url()).searchParams.get('q') === '旧查询')
    await lookup.click()
    await requested
    await query.fill('新查询')
    await expect(page.getByText('筛选条件已变更，请重新查找。')).toBeVisible()
    await expect(lookup).toBeEnabled()
  } finally {
    release()
  }
  await expect(page.getByRole('option', { name: '过时借用人' })).toHaveCount(0)
  await capture(page, 'cancelled-checkout-lookup')
})

test('a count lookup handles a received 401 after its search changes', async ({ page, baseURL }) => {
  const { seed } = await seedScenario(fixtureOrigin(baseURL), false)
  await login(page, seed.principal)
  await page.addInitScript(() => {
    const parse = Response.prototype.json
    Response.prototype.json = async function () {
      if (this.status === 401 && new URL(this.url).pathname === '/api/v1/operator/picker') {
        // Pause after Fetch has received the status, before api() processes it.
        await new Promise<void>(resolve => {
          window.addEventListener('release-count-response', () => resolve(), { once: true })
          document.documentElement.dataset.countResponseReceived = 'true'
        })
      }
      return parse.call(this)
    }
  })
  await page.route(url => url.pathname === '/api/v1/operator/picker' && url.searchParams.get('mode') === 'count' && url.searchParams.get('q') === '旧查询',
    route => route.fulfill({ status: 401, json: { error: { code: 'UNAUTHENTICATED', field: null } } }))
  await page.goto('/counts/new')
  await page.getByRole('checkbox', { name: /合成起始库位/ }).check()
  await page.getByRole('button', { name: '开始盘点' }).click()
  const query = page.getByLabel('物品编码或名称')
  await query.fill('旧查询')
  await query.press('Enter')
  await expect(page.locator('html')).toHaveAttribute('data-count-response-received', 'true')
  await query.fill('新查询')
  await page.evaluate(() => window.dispatchEvent(new Event('release-count-response')))
  await expect(page).toHaveURL(/\/login$/)
  expect(await page.evaluate(() => sessionStorage.getItem('kufang.csrf'))).toBeNull()
  await capture(page, 'expired-count-lookup-session')
})

test('removing a count damage-source picker reports the cancelled lookup', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  const db = await connectFixtureDb()
  try {
    await db.query("INSERT INTO kufang.capability VALUES ($1,'damage',$2,'direct')", [seed.principal.accountId, seed.origin])
  } finally {
    await db.end()
  }
  const { csrfToken } = await login(page, seed.principal)
  const post = { method: 'POST', origin, status: 201, csrf: csrfToken } as const
  await wire(page.request, '/damage', { ...post, data: { lines: [{
    from: seed.origin, to: seed.origin, itemId: seed.lamp, entryUnit: 'ea', qty: '2',
    allocations: [{ lotId: null, unitId: null, qty: '2' }],
  }] } })
  const key = { placeId: seed.origin, itemId: seed.lamp, condition: 'damaged', lotId: null, unitId: null }
  const draft = await wire<Draft>(page.request, '/drafts', { ...post, data: {
    id: randomUUID(), kind: 'count', input: { placeIds: [seed.origin], observedAt: null, observations: [{ key, qty: '2' }] },
  } })
  const draftPath = `/drafts/${draft.id}`
  await page.goto(draftPath)
  const row = page.getByRole('list', { name: '盘点录入明细' }).getByRole('listitem').filter({ hasText: '· 损坏' })
  const qty = row.getByLabel(`${lampName}实盘数量`)
  const lookup = row.getByRole('button', { name: '查找损坏库存来源' })
  const sourceRequest = (url: URL) => url.pathname === '/api/v1/damage/pending'
  let release!: () => void
  const held = new Promise<void>(resolve => { release = resolve })
  await page.route(sourceRequest, async route => {
    await held
    await route.fulfill({ json: { data: { rows: [], nextCursor: null } } })
  }, { times: 1 })
  try {
    await expect(qty).toHaveValue('2')
    await qty.fill('1')
    const requested = page.waitForRequest(request => sourceRequest(new URL(request.url())))
    await lookup.click()
    await requested
    await expect(lookup).toBeDisabled()
    await qty.fill('2')
    await expect(lookup).toHaveCount(0)
    await expect(page.getByRole('status').filter({ hasText: '已取消损坏库存来源查找。' })).toBeVisible()
    await expect(page).toHaveURL(draftPath)
    await capture(page, 'cancelled-count-damage-sources')
  } finally {
    release()
  }
})

test('dated and undated checkouts and an ordered multi-borrower settlement', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  const otherMember = randomUUID()
  const typeId = randomUUID()
  const activities = [randomUUID(), randomUUID()]
  const memberNames = [`合成借用甲 ${seed.tag}`, `合成借用乙 ${seed.tag}`]
  const activityNames = [`合成活动甲 ${seed.tag}`, `合成活动乙 ${seed.tag}`]
  const db = await connectFixtureDb()
  try {
    await db.query('UPDATE kufang.member SET display_name = $2 WHERE id = $1', [seed.memberId, memberNames[0]])
    await db.query("UPDATE kufang.item SET is_set = true, composition_note = '合成灯具套装' WHERE id = $1", [seed.lamp])
    await db.query('INSERT INTO kufang.member (id,display_name,active) VALUES ($1,$2,true)', [otherMember, memberNames[1]])
    await db.query("INSERT INTO kufang.activity_type (id,label,position,active) VALUES ($1,'合成借用类型',0,true)", [typeId])
    for (const [index, activity] of activities.entries()) {
      await db.query('INSERT INTO kufang.activity (id,type_id,label,archived) VALUES ($1,$2,$3,false)', [activity, typeId, activityNames[index]])
      await db.query('INSERT INTO kufang.activity_place VALUES ($1,$2)', [activity, seed.origin])
    }
    await db.query("INSERT INTO kufang.capability SELECT $1,name,$2,'direct' FROM unnest(ARRAY['adjust','correct','backdate']) AS name",
      [seed.principal.accountId, seed.temple])
  } finally {
    await db.end()
  }
  const session = await login(page, seed.principal)
  const checkoutIds: string[] = []
  const allocations: string[] = []
  for (const [index, memberName] of memberNames.entries()) {
    await page.goto('/loans/new')
    await chooseMenuOption(page, page.getByRole('button', { name: '借出库位', exact: true }), /合成起始库位/)
    await page.getByRole('button', { name: '添加物品', exact: true }).click()
    const sources = page.getByRole('dialog', { name: '选择来源库存' })
    await sources.getByRole('textbox', { name: '按名称或编码搜索物品' }).fill(lampName)
    await sources.getByRole('list', { name: '物品搜索结果' }).getByRole('button', { name: new RegExp(lampName) }).click()
    await sources.getByRole('button', { name: '加入明细', exact: true }).click()
    await page.getByLabel('第 1 项借出数量').fill(index === 0 ? '2' : '1')
    await page.getByLabel('搜索借用人').fill(memberNames[index]!)
    await page.getByRole('button', { name: '查找借用人', exact: true }).click()
    await chooseMenuOption(page, page.getByRole('button', { name: /^借用人/ }), memberName)
    await page.getByLabel('搜索活动').fill(activityNames[index]!)
    await page.getByRole('button', { name: '查找活动', exact: true }).click()
    await chooseMenuOption(page, page.getByRole('button', { name: '活动', exact: true }), activityNames[index]!)
    if (index === 0) await page.getByRole('textbox', { name: '应还日期' }).fill('2027-01-02')
    const result = await confirmDraft(page)
    checkoutIds.push(result.eventId)
    allocations.push(result.loanAllocationIds[0]!)
    const loan = await wire<Loan>(page.request, `/loans/${result.eventId}`)
    expect(loan.allocations[0]?.lent).toBe(index === 0 ? '2' : '1')
  }

  const loanList = '/browse/loans?profile=operator'
  await page.goto(loanList)
  const resultRows = page.locator('[data-m7-result-row]')
  await expect(resultRows).toHaveCount(2)
  await page.locator(`a[href="/loans/${checkoutIds[1]}"]`).first().click()
  await expect(page.getByText('未指定', { exact: true })).toBeVisible()
  await page.goto(`${loanList}&memberId=${seed.memberId}&placeId=${seed.origin}&activityId=${activities[0]}`)
  await expect(resultRows).toHaveCount(1)
  await capture(page, 'loan-filter-due-date')
  await resultRows.locator(`a[href="/loans/${checkoutIds[0]}"]`).click()
  await expect(page.getByText('2027-01-02', { exact: true })).toBeVisible()
  await expect(page.getByText(activityNames[0]!, { exact: true })).toBeVisible()

  let releaseFirst!: () => void
  const held = new Promise<void>(resolve => { releaseFirst = resolve })
  await page.route(`**/api/v1/loans/eligible?allocationId=${allocations[1]}`, async route => {
    await held
    await route.continue()
  })
  const available = page.waitForResponse(response => {
    const url = new URL(response.url())
    return url.pathname === '/api/v1/loans/eligible' && !url.searchParams.has('allocationId')
  })
  try {
    await page.goto('/settlements/new')
    const response = await available
    expect(response.status()).toBe(200)
    expect((await response.json()).data.rows).toEqual(expect.arrayContaining(allocations.map((id, index) =>
      expect.objectContaining({ id, memberName: memberNames[index], eligible: true }),
    )))
    await page.getByRole('button', { name: new RegExp(`选择 ${memberNames[1]}`) }).click()
    await page.getByRole('button', { name: new RegExp(`选择 ${memberNames[0]}`) }).click()
    const selected = page.getByRole('list', { name: '已选结算明细' }).getByRole('listitem')
    await expect(selected.nth(1)).toContainText(memberNames[0]!)
    await expect(selected.nth(0)).toContainText('正在载入借用明细')
    releaseFirst()
    await expect(selected.nth(0)).toContainText(memberNames[1]!)
    await chooseMenuOption(page, selected.nth(0).getByRole('button', { name: '结算结果' }), '遗失')
    await page.getByLabel('第 2 项结算数量').fill('1')
    await chooseMenuOption(page, selected.nth(1).getByRole('button', { name: '结算结果' }), '损坏归还')
    await chooseMenuOption(page, selected.nth(1).getByRole('button', { name: '归还库位' }), new RegExp(destinationLabel))
    const time = page.getByRole('region', { name: '结算时间' })
    await time.getByRole('button', { name: '指定时间', exact: true }).click()
    await time.getByLabel('日期（纽约）', { exact: true }).fill('2026-10-15')
    await time.getByLabel('时间（纽约，24 小时制）', { exact: true }).fill('11:59')
    await expect(page).toHaveURL(/\/drafts\/[a-f0-9-]+$/)
    await page.getByRole('button', { name: '确认入账', exact: true }).click()
    await expect(page.getByRole('alert')).toContainText('结算时间超出允许的借用期间')
    await time.getByRole('button', { name: '使用自动时间', exact: true }).click()
    const settled = await confirmDraft(page)
    const record = await wire<EventRecord>(page.request, `/events/${settled.eventId}/record`)
    expect(record.lines.map(line => line.allocations[0]!.loan?.allocationId)).toEqual([allocations[1], allocations[0]])
    expect(record.lines.map(line => line.allocations[0]!.legs.map(leg => [leg.placeId, leg.condition]))).toEqual([
      [], [[seed.destination, 'damaged']],
    ])
    expect((await wire<Loan>(page.request, `/loans/${checkoutIds[0]}`)).allocations[0]?.remaining).toBe('1')
    await page.goto(`/events/${settled.eventId}`)
    const checkoutLinks = page.getByRole('link', { name: '借出单', exact: true })
    await expect(checkoutLinks).toHaveCount(2)
    await capture(page, 'ordered-settlement')
    await checkoutLinks.first().click()
    await expect(page).toHaveURL(new RegExp(`/loans/${checkoutIds[1]}$`))
    await page.getByRole('link', { name: new RegExp(`归还结算单 ${settled.eventId}`) }).click()
    await expect(page).toHaveURL(new RegExp(`/events/${settled.eventId}$`))

    await wire<Posted>(page.request, `/events/${settled.eventId}/corrections`, {
      method: 'POST', status: 201, csrf: session.csrfToken, origin,
      data: { mode: 'reverse', reason: '合成撤销结算' },
    })
    expect((await wire<Loan>(page.request, `/loans/${checkoutIds[1]}`)).allocations[0]?.remaining).toBe('1')
  } finally {
    releaseFirst()
  }
})

test('count observations survive paging and scanning, then renew stale basis and approve the exact review', async ({ page, browser, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  const serialItem = randomUUID()
  const missingUnit = randomUUID()
  const foundUnit = randomUUID()
  const missingTag = `S2-MISSING-${seed.tag.toUpperCase()}`
  const foundTag = `S2-FOUND-${seed.tag.toUpperCase()}`
  const itemName = `合成盘点单件 ${seed.tag}`
  const stock = Array.from({ length: 12 }, (_, index) => ({
    id: randomUUID(), name: `合成分页物品 ${index + 1}`, code: `S2-PAGE-${seed.tag.toUpperCase()}-${index}`,
  }))
  const db = await connectFixtureDb()
  try {
    await db.query("INSERT INTO kufang.capability VALUES ($1,'adjust',$2,'approval')", [seed.principal.accountId, seed.temple])
    await db.query("INSERT INTO kufang.capability SELECT $1,name,$2,'direct' FROM unnest(ARRAY['read','approve']) AS name",
      [seed.outsider.accountId, seed.temple])
    await db.query("INSERT INTO kufang.capability VALUES ($1,'catalog_read',NULL,'direct')", [seed.outsider.accountId])
    for (const item of [...stock, { id: serialItem, name: itemName, code: `S2-SERIAL-${seed.tag.toUpperCase()}` }]) {
      await db.query("INSERT INTO kufang.item (id,name,base_unit,tracking) VALUES ($1,$2,'ea',$3)",
        [item.id, item.name, item.id === serialItem ? 'serial' : 'none'])
      await db.query('INSERT INTO kufang.item_code VALUES ($1,$2,true)', [item.code, item.id])
    }
    for (const [unit, tag] of [[missingUnit, missingTag], [foundUnit, foundTag]]) {
      await db.query('INSERT INTO kufang.tracked_unit (id,item_id,asset_tag) VALUES ($1,$2,$3)', [unit, serialItem, tag])
    }
  } finally {
    await db.end()
  }
  const session = await login(page, seed.principal)
  const post = <T>(path: string, data: object) => wire<T>(page.request, path, { method: 'POST', data, origin, status: 201, csrf: session.csrfToken })
  function receipt(itemId: string, unitId: string | null = null) {
    return { to: seed.origin, itemId, entryUnit: 'ea', qty: '1', allocations: [{ lotId: null, unitId, qty: '1' }] }
  }
  await post('/receipts', { lines: [...stock.map(item => receipt(item.id)), receipt(serialItem, missingUnit)] })
  await page.goto('/counts/new')
  await page.getByRole('checkbox', { name: /合成起始库位/ }).check()
  await page.getByRole('checkbox', { name: /合成盘点库位/ }).check()
  await page.getByRole('checkbox', { name: /合成入库库位/ }).check()
  await page.getByRole('button', { name: '开始盘点' }).click()
  await chooseMenuOption(page, page.getByRole('button', { name: '每页明细' }), /^10/)
  const list = page.getByRole('list', { name: '盘点录入明细' })
  const first = list.getByRole('textbox', { name: /合成分页物品.*实盘数量/ }).first()
  const firstName = await list.getByRole('heading', { name: /合成分页物品/ }).first().innerText()
  await first.fill('1')
  await expect(page).toHaveURL(/\/drafts\/[a-f0-9-]+$/)
  const draftPath = new URL(page.url()).pathname
  await chooseMenuOption(page, page.getByRole('button', { name: '每页明细' }), /^10/)
  await page.getByRole('button', { name: '下一页库存' }).click()
  const nextHeading = list.getByRole('heading', { name: /合成分页物品/ }).first()
  await expect(nextHeading).not.toHaveText(firstName)
  const nextName = await nextHeading.innerText()
  await list.getByRole('textbox', { name: `${nextName}实盘数量`, exact: true }).fill('1')
  await expect(page.getByRole('list', { name: '已录入盘点数量' })).toContainText(firstName)
  await expect(page.getByRole('heading', { name: '已录入 2 项' })).toBeVisible()

  const locate = await openEditorDisclosure(page, '扫描定位盘点明细')
  await locate.getByLabel('扫描或输入编码').fill(missingTag)
  await locate.getByRole('button', { name: '解析编码' }).click()
  const serialMissing = list.getByRole('listitem').filter({ hasText: missingTag })
  await expect(serialMissing.getByLabel(`${itemName}实盘数量`)).toHaveValue('')
  await serialMissing.getByLabel(`${itemName}盘点原因`).fill('合成单件未找到')
  await serialMissing.getByLabel(`${itemName}实盘数量`).fill('0')

  const finding = await openEditorDisclosure(page, '添加零账面发现')
  await chooseMenuOption(page, finding.getByRole('button', { name: '发现库位' }), /合成起始库位/)
  await finding.getByLabel('扫描或输入编码').fill(foundTag)
  await finding.getByRole('button', { name: '解析编码' }).click()
  await finding.getByRole('button', { name: `添加发现 ${itemName}` }).click()
  const serialFound = list.getByRole('listitem').filter({ hasText: foundTag })
  await expect(serialFound).toContainText('账面 0')
  await serialFound.getByLabel(`${itemName}盘点原因`).fill('合成零账面找到')
  await serialFound.getByLabel(`${itemName}实盘数量`).fill('1')
  await expect.poll(async () => {
    const draft = await wire<Draft>(page.request, draftPath)
    return draft.kind === 'count' && draft.input.observations.length
  }).toBe(4)
  await capture(page, 'count-observations-across-pages')
  await page.getByRole('button', { name: '生成盘点审核', exact: true }).click()
  await expect(page).toHaveURL(/\/counts\/[a-f0-9-]+$/)
  const oldPath = new URL(page.url()).pathname
  const preview = await wire<Count>(page.request, oldPath)
  expect(preview.rows.find(row => row.key.unitId === missingUnit)?.observed).toBe('0')
  expect(preview.rows.find(row => row.key.unitId === foundUnit)?.baseline).toBe('0')
  expect(preview.rows.some(row => row.observed === null)).toBe(true)
  if (test.info().project.name === 'mobile') await page.getByTestId('editor-summary-trigger').click()
  await expect(page.getByRole('region', { name: '盘点差异汇总' })).toContainText('净差 0 · 变动合计 2')
  if (test.info().project.name === 'mobile') {
    await page.getByRole('dialog', { name: '盘点摘要' }).getByRole('button', { name: '关闭', exact: true }).last().click()
  }
  await expect(page.getByText('发现单件', { exact: true })).toBeVisible()
  await expect(page.getByText('缺少单件', { exact: true })).toBeVisible()
  await capture(page, 'count-signed-review')

  await post('/receipts', { lines: [{ ...receipt(seed.bowl), to: seed.destination }] })
  await page.getByRole('button', { name: '确认盘点', exact: true }).click()
  await expect(page.getByRole('alert')).toContainText('审核依据已有变更')
  await page.getByRole('link', { name: '返回草稿，重新审核' }).click()
  await page.getByRole('button', { name: '保存新版本以重新审核' }).click()
  await expect(page).toHaveURL(new RegExp(`${draftPath}$`))
  await page.getByRole('button', { name: '生成盘点审核', exact: true }).click()
  await expect(page).toHaveURL(/\/counts\/[a-f0-9-]+$/)
  expect(new URL(page.url()).pathname).not.toBe(oldPath)
  await page.getByRole('button', { name: '提交审批', exact: true }).click()
  const review = page.getByRole('link', { name: '查看盘点审批' })
  await expect(review).toBeVisible()
  const reviewPath = (await review.getAttribute('href'))!
  const mobile = test.info().project.name === 'mobile'
  const reviewerContext = await browser.newContext({ baseURL: origin, viewport: page.viewportSize(), isMobile: mobile, hasTouch: mobile })
  try {
    const reviewer = await reviewerContext.newPage()
    await login(reviewer, seed.outsider)
    await reviewer.goto(reviewPath)
    await reviewer.getByRole('button', { name: '批准并入账', exact: true }).click()
    await expect(reviewer).toHaveURL(/\/events\/\d+(?:\/print)?$/)
    const eventId = new URL(reviewer.url()).pathname.split('/')[2]!
    const confirmed = await wire<Posted>(page.request, `/events/${eventId}`)
    expect(confirmed.placeIds).toEqual([seed.destination, seed.countPlace, seed.origin].sort())
    const saved = await wire<Draft>(page.request, draftPath)
    expect([saved.status, saved.eventId]).toEqual(['posted', eventId])
  } finally {
    await reviewerContext.close()
  }
})
