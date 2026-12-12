import AxeBuilder from '@axe-core/playwright'
import { randomUUID } from 'node:crypto'
import { expect, type Locator, type Page } from '@playwright/test'
import { bowlName, chooseMenuOption, connectFixtureDb, fixtureOrigin, lampName, seedScenario, showSupplementaryRecords, synthetic, wire } from './fixtures.ts'
import { test } from './worker-fixture.ts'
import type { Draft, LoginResult, LotEvidence, Posted } from '../../resources/js/wire.ts'

test.skip(synthetic, 'Uses the native PostgreSQL editor fixtures.')

async function login(page: Page, actor: { login: string; password: string }) {
  await page.goto('/login')
  await page.getByLabel('账号').fill(actor.login)
  await page.getByLabel('密码').fill(actor.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/dashboard$/)
  return page.evaluate(() => JSON.parse(sessionStorage.getItem('kufang.csrf')!) as LoginResult)
}

async function expectFooterClear(picker: Locator) {
  const results = picker.getByRole('list', { name: '物品搜索结果' })
  const cancel = picker.getByRole('button', { name: '取消', exact: true })
  await expect(results.getByRole('button').first()).toBeVisible()
  await expect(cancel).toBeInViewport()
  const resultsBounds = await results.boundingBox()
  const cancelBounds = await cancel.boundingBox()
  expect(resultsBounds).not.toBeNull()
  expect(cancelBounds).not.toBeNull()
  expect(resultsBounds!.y + resultsBounds!.height).toBeLessThanOrEqual(cancelBounds!.y)
}

test('cancel the receipt picker, then deny a previously visible choice after a grant change', async ({ page, baseURL }) => {
  const { seed, draft } = await seedScenario(fixtureOrigin(baseURL), false)
  const searchTerm = `SYN-PICKER-${seed.tag.toUpperCase()}`
  const db = await connectFixtureDb()
  try {
    await db.query(`WITH items AS (
        INSERT INTO kufang.item (id,name,base_unit,tracking)
        SELECT gen_random_uuid(), $1 || '-' || n, 'ea', 'none' FROM generate_series(1, 24) AS n RETURNING id,name
      ) INSERT INTO kufang.item_code SELECT name,id,true FROM items`, [searchTerm])
  } finally {
    await db.end()
  }
  await login(page, seed.principal)
  await page.goto(`/drafts/${draft.id}`)

  const trigger = page.getByRole('button', { name: lampName, exact: true })
  const picker = page.getByRole('dialog', { name: '选择入库物品' })
  await trigger.click()
  await expect(picker).toBeVisible()
  const search = picker.getByRole('textbox', { name: '按名称或编码搜索物品' })
  const cancel = picker.getByRole('button', { name: '取消', exact: true })
  await search.fill(searchTerm)
  await expect(picker.getByRole('list', { name: '物品搜索结果' }).getByRole('listitem')).toHaveCount(24)
  await expectFooterClear(picker)
  const violations = await new AxeBuilder({ page }).analyze()
  expect(violations.violations.filter(issue => issue.impact === 'serious' || issue.impact === 'critical')).toEqual([])
  await cancel.click()
  await expect(picker).toHaveCount(0)
  await expect(trigger).toBeFocused()

  await trigger.click()
  const bowlCode = `SYN-BOWL-${seed.tag.toUpperCase()}`
  await search.fill(bowlCode)
  const bowl = page.getByRole('list', { name: '物品搜索结果' }).getByRole('button', { name: new RegExp(`${bowlName} · ${bowlCode}`) })
  await expect(bowl).toBeVisible()

  const grantDb = await connectFixtureDb()
  try {
    await grantDb.query('DELETE FROM kufang.capability WHERE account_id = $1 AND name = $2', [seed.principal.accountId, 'receipt'])
    await grantDb.query('UPDATE kufang.account SET auth_rev = auth_rev + 1 WHERE id = $1', [seed.principal.accountId])
  } finally {
    await grantDb.end()
  }
  await bowl.click()
  await expect(picker.getByText('当前账号无权办理此作业。请重新选择。')).toBeVisible()
  await cancel.click()
  await expect(trigger).toBeVisible()
})

test('rechecks a staged stock selection before adding it to the native receipt editor', async ({ page, baseURL }) => {
  const { seed } = await seedScenario(fixtureOrigin(baseURL), false)
  await login(page, seed.principal)
  await page.goto(`/browse/stock?profile=operator&placeId=${seed.origin}`)

  await page.getByRole('button', { name: '选择', exact: true }).click()
  await page.getByRole('checkbox', { name: `选择 ${lampName}`, exact: true }).click()
  const selection = page.locator('.browse-selection')
  await selection.getByRole('button', { name: '入库', exact: true }).click()
  const modal = page.getByRole('dialog', { name: '检查所选项目' })
  await expect(modal).toContainText('已核对 1 项')
  const authorization = page.waitForResponse(response => {
    const url = new URL(response.url())
    return url.pathname === '/api/v1/operator/picker' && url.searchParams.get('mode') === 'receipt'
      && url.searchParams.get('itemId') === seed.lamp
  })
  await modal.getByRole('button', { name: '继续填写' }).click()
  await expect(page).toHaveURL(/\/movements\/new\/receipt$/)
  expect((await authorization).status()).toBe(200)
  await expect(page.getByText('已检查 1 个所选来源')).toBeVisible()
  await page.getByRole('button', { name: '将所选来源加入草稿' }).click()
  await expect(page.getByRole('button', { name: lampName, exact: true })).toBeVisible()
  await expect(page.getByText('已检查 1 个所选来源')).toHaveCount(0)
  expect(page.url()).not.toContain(seed.lamp)
})

test('transfer picks exact source stock and keeps the action bar in view', async ({ page, baseURL, isMobile }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  const item = randomUUID()
  const code = `SYN-UNIT-ITEM-${seed.tag.toUpperCase()}`
  const unitCode = `m7pack${seed.tag}`
  const unitLabel = `合成包 ${seed.tag}`
  const db = await connectFixtureDb()
  try {
    await db.query('INSERT INTO kufang.unit (code,label,quantity_scale) VALUES ($1,$2,0)', [unitCode, unitLabel])
    await db.query("INSERT INTO kufang.item (id,name,base_unit,tracking) VALUES ($1,$2,$3,'none')", [item, '合成袋装用品', unitCode])
    await db.query('INSERT INTO kufang.item_code VALUES ($1,$2,true)', [code, item])
  } finally {
    await db.end()
  }
  const { csrfToken } = await login(page, seed.principal)
  await wire(page.request, '/receipts', {
    method: 'POST', origin, csrf: csrfToken, status: 201,
    data: { lines: [{ itemId: item, entryUnit: unitCode, to: seed.origin, qty: '4', allocations: [{ lotId: null, unitId: null, qty: '4' }] }] },
  })
  await page.goto('/movements/new/transfer')
  await expect(page.getByRole('heading', { name: '调拨', exact: true })).toBeVisible()
  await chooseMenuOption(page, page.getByRole('button', { name: '来源库位', exact: true }), /合成起始库位/)
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBe(0)
  await page.getByRole('button', { name: '添加物品', exact: true }).click()
  const picker = page.getByRole('dialog', { name: '选择来源库存' })
  if (isMobile) {
    const viewport = page.viewportSize()!
    await expect.poll(() => picker.evaluate(element => element.clientHeight)).toBeGreaterThan(viewport.height * 0.85)
  }
  await picker.getByRole('textbox', { name: '按名称或编码搜索物品' }).fill(code)
  await expectFooterClear(picker)
  const source = picker.getByRole('list', { name: '物品搜索结果' }).getByRole('button', { name: new RegExp(code) })
  await expect(source).toContainText(`4 ${unitLabel}`)
  await expect(picker).not.toContainText(unitCode)
  await source.click()
  await picker.getByRole('button', { name: '加入明细', exact: true }).click()
  await expect(picker).toBeHidden()
  const unit = page.getByRole('button', { name: '录入单位', exact: true })
  await expect(unit).toContainText(unitLabel)
  await unit.click()
  await expect(page.getByRole('option', { name: unitLabel, exact: true })).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(page.getByText(`查找时可用 4 ${unitLabel}`)).toBeVisible()
  await expect(page.getByTestId('editor-workspace')).not.toContainText(unitCode)
  await page.getByLabel('录入数量').fill('2')
  if (isMobile) await page.getByTestId('editor-summary-trigger').click()
  const summary = page.getByRole(isMobile ? 'dialog' : 'complementary', { name: '操作摘要' })
  await expect(summary).toContainText(`合成袋装用品 · 2 ${unitLabel}`)
  await expect(summary).not.toContainText(unitCode)
  if (isMobile) await summary.getByRole('button', { name: '关闭', exact: true }).last().click()
  await page.evaluate(() => window.scrollTo(0, 0))
  const actions = page.getByTestId('editor-actions')
  await expect(actions).toBeInViewport()
  await expect(actions).toContainText('1 行')
  await chooseMenuOption(page, page.getByRole('button', { name: '目标库位', exact: true }), /合成入库库位/)
  await expect(page).toHaveURL(/\/drafts\/[a-f0-9-]+$/)
  const path = new URL(page.url()).pathname
  await expect.poll(async () => (await wire<Draft>(page.request, path)).input).toMatchObject({
    lines: [{ itemId: item, entryUnit: unitCode, from: seed.origin, to: seed.destination, qty: '2', allocations: [{ lotId: null, unitId: null, qty: '2' }] }],
  })
})

async function firstAutosaveWhileOpen(page: Page, overlay: Locator, open: () => Promise<void>, close: () => Promise<void>) {
  let release!: () => void
  const held = new Promise<void>(resolve => { release = resolve })
  await page.route('**/api/v1/drafts', async route => {
    await held
    await route.continue()
  }, { times: 1 })
  try {
    await open()
    await expect(overlay).toBeVisible()
    await page.clock.runFor(1500)
    await expect(page.locator('html'), 'first draft POST stays deferred while the overlay is open')
      .not.toHaveAttribute('data-autosave-started', 'true', { timeout: 300 })
    await expect(overlay).toBeVisible()
    const saved = page.waitForResponse(response =>
      new URL(response.url()).pathname === '/api/v1/drafts' && response.request().method() === 'POST')
    await close()
    release()
    await page.clock.resume()
    expect((await saved).status()).toBe(201)
  } finally {
    release()
  }
  await expect(page).toHaveURL(/\/drafts\/[a-f0-9-]+$/)
  return wire<Draft>(page.request, new URL(page.url()).pathname)
}

async function trackFirstAutosave(page: Page) {
  await page.addInitScript(() => {
    const send = window.fetch
    window.fetch = (input, init) => {
      if (input === '/api/v1/drafts' && init?.method === 'POST') document.documentElement.dataset.autosaveStarted = 'true'
      return send(input, init)
    }
  })
  await page.clock.install()
}

for (const calendar of ['due date', 'effective date'] as const) {
  test(`M7IR-05 defers first checkout autosave while the ${calendar} calendar is open`, async ({ page, baseURL }) => {
    const { seed } = await seedScenario(fixtureOrigin(baseURL), false)
    const memberName = `合成借用人 ${seed.tag}`
    const db = await connectFixtureDb()
    try {
      await db.query('UPDATE kufang.member SET display_name = $1 WHERE id = $2', [memberName, seed.memberId])
    } finally {
      await db.end()
    }
    await login(page, seed.principal)
    await trackFirstAutosave(page)
    await page.goto('/loans/new')
    await chooseMenuOption(page, page.getByRole('button', { name: '借出库位', exact: true }), /合成起始库位/)
    await page.getByLabel('搜索借用人').fill(memberName)
    await page.getByRole('button', { name: '查找借用人', exact: true }).click()
    await chooseMenuOption(page, page.getByRole('button', { name: /^借用人/ }), memberName)
    await page.getByRole('button', { name: '添加物品', exact: true }).click()
    const sources = page.getByRole('dialog', { name: '选择来源库存' })
    await sources.getByRole('textbox', { name: '按名称或编码搜索物品' }).fill(`SYN-LAMP-${seed.tag.toUpperCase()}`)
    await sources.getByRole('list', { name: '物品搜索结果' }).getByRole('button', { name: new RegExp(lampName) }).click()
    await page.clock.pauseAt(await page.evaluate(() => Date.now() + 100))
    await sources.getByRole('button', { name: '加入明细', exact: true }).click()
    await expect(sources).toBeHidden()
    await expect(page.getByRole('button', { name: '查找活动' })).toBeEnabled()
    if (calendar === 'effective date') {
      await page.getByRole('region', { name: '借出时间' }).getByRole('button', { name: '指定时间' }).click()
    }
    await expect(page.getByRole('button', { name: '保存借出草稿' })).toBeEnabled()
    const label = calendar === 'due date' ? '选择应还日期' : '选择日期（纽约）'
    const trigger = page.getByRole('button', { name: label, exact: true })
    const calendarDialog = page.getByRole('dialog', { name: label, exact: true })
    const saved = await firstAutosaveWhileOpen(page, calendarDialog, () => trigger.click(), () => page.keyboard.press('Escape'))
    expect(saved.input).toMatchObject({ memberId: seed.memberId, lines: [{ itemId: seed.lamp, from: seed.origin }] })
  })
}

for (const field of ['outcome', 'destination'] as const) {
  test(`M7IR-05 defers first settlement autosave while the ${field} menu is open`, async ({ page, baseURL }) => {
    const { seed, workflows } = await seedScenario(fixtureOrigin(baseURL), true)
    const allocation = workflows!.loan.allocations[0]!.id
    await login(page, seed.principal)
    await trackFirstAutosave(page)
    await page.goto('/settlements/new')
    const candidate = page.getByRole('button', { name: new RegExp(`选择 合成借用人 · ${lampName}`) })
    await expect(candidate).toBeVisible()
    await page.clock.pauseAt(await page.evaluate(() => Date.now() + 100))
    await candidate.click()
    await expect(page.getByRole('button', { name: '保存结算草稿' })).toBeEnabled()
    const label = field === 'outcome' ? '结算结果' : '归还库位'
    const trigger = page.getByRole('button', { name: label, exact: true })
    const menu = page.getByRole('listbox', { name: label })
    const saved = await firstAutosaveWhileOpen(page, menu, () => trigger.click(), () => menu.getByRole('option', {
      name: field === 'outcome' ? '损坏归还' : /合成入库库位/,
    }).click())
    expect(saved.input).toMatchObject({ lines: [{
      loanAllocationId: allocation, outcome: field === 'outcome' ? 'damaged' : 'returned',
      to: field === 'outcome' ? seed.origin : seed.destination,
    }] })
  })
}

test('M7IR-03 and S10 operator search guards activity while native checkout pages show attribution', async ({ page, baseURL, isMobile }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  const label = `合成结算活动 ${seed.tag}`
  const currentLabel = `已更名结算活动 ${seed.tag}`
  const type = randomUUID()
  const activity = randomUUID()
  const allocation = randomUUID()
  const db = await connectFixtureDb()
  try {
    await db.query('DELETE FROM kufang.capability WHERE account_id = $1 AND place_id = $2', [seed.principal.accountId, seed.temple])
    await db.query("INSERT INTO kufang.capability SELECT $1,name,$2,'direct' FROM unnest(ARRAY['read','lend','settle']) AS name",
      [seed.principal.accountId, seed.origin])
    await db.query("INSERT INTO kufang.activity_type (id,label,position,active) VALUES ($1,'合成结算类型',0,true)", [type])
    await db.query('INSERT INTO kufang.activity (id,type_id,label,archived) VALUES ($1,$2,$3,false)', [activity, type, label])
    await db.query('INSERT INTO kufang.activity_place VALUES ($1,$2)', [activity, seed.origin])
    const { csrfToken } = await login(page, seed.principal)
    const { eventId } = await wire<Posted>(page.request, '/loans', {
      method: 'POST', origin, csrf: csrfToken, status: 201,
      data: { memberId: seed.memberId, activityId: activity, lines: [{
        itemId: seed.lamp, from: seed.origin, entryUnit: 'ea', qty: '2', loanAllocationIds: [allocation],
        allocations: [{ lotId: null, unitId: null, qty: '2' }],
      }] },
    })
    await db.query('UPDATE kufang.activity SET label = $1 WHERE id = $2', [currentLabel, activity])
    await page.clock.install()
    await page.clock.pauseAt(await page.evaluate(() => Date.now() + 100))
    await page.goto(`/settlements/new?allocation=${allocation}`)
    const selected = page.getByRole('list', { name: '已选结算明细' })
    await expect(selected).toContainText(currentLabel)
    const search = page.getByLabel('借用人、活动或物品')
    const searchButton = page.getByRole('button', { name: '查找借用明细', exact: true })
    const candidate = page.getByRole('button', { name: new RegExp(`选择 合成借用人 · ${lampName} · .*合成起始库位`) })
    const requests: string[] = []
    page.on('request', request => {
      const { pathname } = new URL(request.url())
      if (['/api/v1/operator/picker', '/api/v1/loans/eligible'].includes(pathname)
        || request.headers()['x-inertia-partial-data'] === 'settlementCandidates') requests.push(pathname)
    })
    await search.fill(label)
    await searchButton.click()
    await expect(candidate).toBeVisible()
    expect.soft(requests).toEqual(['/settlements/new'])
    await db.query('UPDATE kufang.activity_place SET place_id = $1 WHERE activity_id = $2', [seed.destination, activity])
    await page.reload()
    await page.getByRole('button', { name: '取回本机输入' }).click()
    await expect(selected.getByLabel('第 1 项结算数量')).toHaveValue('2')
    await expect.soft(selected, 'hidden activity caption is omitted while the allocation is ready').not.toContainText(currentLabel)
    await expect(selected).not.toContainText(label)
    await expect(page.getByRole('button', { name: '保存结算草稿' })).toBeEnabled()
    await search.fill(label)
    await searchButton.click()
    await expect(page.getByText('没有符合条件的记录。', { exact: true })).toBeVisible()
    await search.fill(`SYN-LAMP-${seed.tag.toUpperCase()}`)
    await searchButton.click()
    await expect(candidate).toBeVisible()
    await page.getByRole('button', { name: '保存结算草稿' }).click()
    await expect(page).toHaveURL(/\/drafts\/[a-f0-9-]+$/)
    await expect(selected.getByLabel('第 1 项结算数量')).toHaveValue('2')
    await search.fill(label)
    await searchButton.click()
    await expect(page.getByText('没有符合条件的记录。', { exact: true })).toBeVisible()
    requests.length = 0
    await search.fill(`SYN-LAMP-${seed.tag.toUpperCase()}`)
    await searchButton.click()
    await expect(candidate).toBeVisible()
    expect(requests).toEqual([new URL(page.url()).pathname])

    const checkout = `/loans/${eventId}`
    await page.goto(checkout)
    await expect(page.getByRole('heading', { name: `借出记录 ${eventId}` })).toBeVisible()
    await expect(page.getByText(label, { exact: true })).toBeVisible()
    await page.goto(`${checkout}/settle`)
    if (isMobile) await page.getByTestId('editor-summary-trigger').click()
    await expect(page.getByRole('link', { name: '查看借出记录', exact: true })).toBeVisible()
    await expect(page.getByText(label, { exact: true })).toBeVisible()
    await expect(page.getByText(currentLabel, { exact: true })).toHaveCount(0)
  } finally {
    await db.end()
  }
})

test('count summary shows the pinned facts and confirms the saved digest', async ({ page, baseURL, isMobile }) => {
  const { seed, workflows } = await seedScenario(fixtureOrigin(baseURL), true)
  const count = workflows!.count
  await login(page, seed.principal)
  await page.goto(`/counts/${count.id}`)
  await expect(page.getByRole('heading', { name: '审核盘点' })).toBeVisible()
  const trigger = page.getByTestId('editor-summary-trigger')
  if (isMobile) await trigger.click()
  const summary = page.getByRole(isMobile ? 'dialog' : 'complementary', { name: '盘点摘要' })
  await expect(summary).toContainText(count.id)
  await expect(summary).toContainText(count.reviewDigest)
  await expect(summary).toContainText('合成盘点库位')
  await expect(summary.locator('time')).toHaveAttribute('datetime', count.observedAt)
  await expect(summary.getByRole('region', { name: '盘点差异汇总' })).toContainText('数量一致 1 项')
  if (isMobile) {
    await summary.getByRole('button', { name: '关闭', exact: true }).last().click()
    await expect(summary).toBeHidden()
  }
  const confirmed = page.waitForResponse(response => new URL(response.url()).pathname === `/api/v1/counts/${count.id}/confirm`)
  await page.getByTestId('editor-actions').getByRole('button', { name: '确认盘点', exact: true }).click()
  const response = await confirmed
  expect(response.request().postDataJSON()).toEqual({ reviewDigest: count.reviewDigest })
  expect(response.status()).toBe(201)
})

test('receipt date and time retain the historical instant and allow an explicit offset change and evidence', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed, draft } = await seedScenario(origin, false)
  const db = await connectFixtureDb()
  try {
    await db.query("INSERT INTO kufang.capability VALUES ($1,'attach',$2,'direct')", [seed.principal.accountId, seed.origin])
  } finally {
    await db.end()
  }
  const { csrfToken } = await login(page, seed.principal)
  const id = randomUUID()
  const effectiveAt = '2026-11-01T06:30:00.123456Z'
  await wire<Draft>(page.request, '/drafts', { method: 'POST', origin, csrf: csrfToken, status: 201,
    data: { id, kind: 'receipt', input: { ...draft.input, effectiveAt } } })
  const path = `/drafts/${id}`
  await page.goto(path)
  await expect(page.getByLabel('日期（纽约）', { exact: true })).toHaveValue('2026-11-01')
  await expect(page.getByLabel('时间（纽约，24 小时制）', { exact: true })).toHaveValue('01:30:00')
  const offset = page.getByRole('button', { name: '选择对应的 UTC 时间', exact: true })
  await expect(offset).toContainText('06:30:00 UTC')
  await page.getByLabel('数量', { exact: true }).fill('3')
  await expect.poll(async () => (await wire<Draft>(page.request, path)).input).toMatchObject({ effectiveAt, lines: [{ qty: '3' }] })
  await showSupplementaryRecords(page)
  const filename = 'synthetic-receipt-evidence.png'
  await page.locator('#receipt-evidence').setInputFiles({ name: filename, mimeType: 'image/png',
    buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC', 'base64') })
  await expect(page.getByText(filename, { exact: true })).toBeVisible()
  const upload = page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1/uploads' && response.request().method() === 'POST')
  await page.getByRole('button', { name: '暂存附件', exact: true }).click()
  const staged = await upload
  expect(staged.status()).toBe(201)
  const { uploadId } = (await staged.json()).data as { uploadId: string }
  const evidence = [{ uploadId, filename, required: true }]
  await expect.poll(async () => (await wire<Draft>(page.request, path)).input).toMatchObject({ effectiveAt, evidence })
  await expect(offset).toBeEnabled()
  await chooseMenuOption(page, offset, /05:30:00 UTC/)
  await expect(offset).toContainText('05:30:00 UTC')
  await expect.poll(async () => (await wire<Draft>(page.request, path)).input).toMatchObject({
    effectiveAt: '2026-11-01T05:30:00.000000Z', evidence,
  })
})

test('item trace registers and edits the shared lot dates', async ({ page, baseURL }) => {
  const { seed } = await seedScenario(fixtureOrigin(baseURL), false)
  const itemId = randomUUID()
  const db = await connectFixtureDb()
  try {
    await db.query("INSERT INTO kufang.item (id,name,base_unit,tracking) VALUES ($1,'合成日期物品','ea','lot')", [itemId])
    await db.query('INSERT INTO kufang.item_code VALUES ($1,$2,true)', [`SYN-LOT-DATES-${seed.tag.toUpperCase()}`, itemId])
    await db.query("INSERT INTO kufang.capability VALUES ($1,'catalog_write',NULL,'direct')", [seed.principal.accountId])
  } finally {
    await db.end()
  }
  await login(page, seed.principal)
  await page.goto(`/admin/catalog/items/${itemId}`)
  await page.getByRole('button', { name: '登记批次', exact: true }).click()
  const form = page.getByRole('form', { name: '维护批次或单件' })
  const precision = form.getByRole('button', { name: '有效期精度', exact: true })
  await form.getByLabel('批次编码').fill(`SYN-DATES-${seed.tag}`)
  await form.getByLabel('生产日期', { exact: true }).fill('2026-11-01')
  await chooseMenuOption(page, precision, '具体日期')
  await form.getByLabel('有效期起始日期', { exact: true }).fill('2027-07-01')
  await form.getByLabel('日期依据').fill('合成日期凭证')
  const created = page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1/lots' && response.request().method() === 'POST')
  await form.getByRole('button', { name: '登记', exact: true }).click()
  const response = await created
  expect(response.status()).toBe(201)
  const { id } = (await response.json()).data as { id: string }
  const lot = await wire<LotEvidence>(page.request, `/lots/${id}`)
  expect(lot).toMatchObject({ manufacturedOn: '2026-11-01', precision: 'day', first: '2027-07-01', last: '2027-07-01', sourceNote: '合成日期凭证' })
  await expect(form.getByRole('button', { name: '保存资料', exact: true })).toBeVisible()
  await chooseMenuOption(page, precision, '日期范围')
  const first = form.getByLabel('有效期起始日期', { exact: true })
  const last = form.getByLabel('有效期截止日期', { exact: true })
  await expect(first).toHaveValue('')
  await expect(last).toHaveValue('')
  await first.fill('2027-07-02')
  await last.fill('2027-07-01')
  await expect(last).toHaveAttribute('aria-invalid', 'true')
  await last.fill('2027-07-03')
  const updated = page.waitForResponse(entry => new URL(entry.url()).pathname === `/api/v1/lots/${id}` && entry.request().method() === 'PUT')
  await form.getByRole('button', { name: '保存资料', exact: true }).click()
  expect((await updated).status()).toBe(200)
  expect(await wire<LotEvidence>(page.request, `/lots/${id}`)).toMatchObject({ precision: 'range', first: '2027-07-02', last: '2027-07-03' })
})
