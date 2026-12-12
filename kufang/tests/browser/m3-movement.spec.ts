import AxeBuilder from '@axe-core/playwright'
import { expect, type Page } from '@playwright/test'
import { test } from './worker-fixture.ts'
import { randomUUID } from 'node:crypto'
import { bowlName, chooseMenuOption, connectFixtureDb, destinationLabel, fixtureOrigin, lampName, seedScenario, showSupplementaryRecords, synthetic, wire } from './fixtures.ts'
import type { Draft, HoldingsData, LoginResult, Posted } from '../../resources/js/wire.ts'

test.skip(synthetic, 'Movement workflows exercise the native posting and authorization engine.')

const sourceLabel = '合成起始库位'
const signedCopy = {
  name: 'synthetic-signed-slip.png',
  mimeType: 'image/png',
  buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC', 'base64'),
}

async function login(page: Page, user: { login: string; password: string }) {
  await page.goto('/login')
  await page.getByLabel('账号').fill(user.login)
  await page.getByLabel('密码').fill(user.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/dashboard$/)
  return page.evaluate(() => JSON.parse(sessionStorage.getItem('kufang.csrf')!) as LoginResult)
}

async function capture(page: Page, name: string) {
  const accessibility = await new AxeBuilder({ page }).analyze()
  expect(accessibility.violations.filter(violation => ['serious', 'critical'].includes(violation.impact ?? ''))).toEqual([])
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  const path = test.info().outputPath(`${name}.png`)
  await page.screenshot({ path, fullPage: true })
  await test.info().attach(name, { path, contentType: 'image/png' })
}

function line(itemId: string, qty = '1', lotId: string | null = null) {
  return { itemId, entryUnit: 'ea', qty, allocations: [{ qty, lotId, unitId: null }] }
}

async function grant(account: string, temple: string, capabilities: string[], mode = 'direct') {
  const db = await connectFixtureDb()
  try {
    await db.query(
      'INSERT INTO kufang.capability SELECT $1, name, $2, $3 FROM unnest($4::text[]) AS name',
      [account, temple, mode, capabilities],
    )
  } finally {
    await db.end()
  }
}

async function openStockPicker(page: Page) {
  await page.getByRole('button', { name: '添加物品', exact: true }).click()
  return page.getByRole('dialog', { name: '选择来源库存' })
}

async function chooseStock(page: Page, query: string, match = query) {
  const picker = await openStockPicker(page)
  const search = picker.getByRole('textbox', { name: '按名称或编码搜索物品' })
  await search.fill(query)
  await page.getByRole('list', { name: '物品搜索结果' }).getByRole('button', { name: new RegExp(match) }).click()
  await picker.getByRole('button', { name: '加入明细' }).click()
  await expect(picker).toHaveCount(0)
}

async function saveReview(page: Page) {
  await page.getByRole('button', { name: '保存草稿', exact: true }).click()
  await expect(page).toHaveURL(/\/drafts\/[a-f0-9-]+$/)
  await expect(page.getByRole('button', { name: '确认入账', exact: true })).toBeEnabled()
}

async function confirm(page: Page) {
  const command = page.waitForResponse(response => response.url().endsWith('/confirm')
    && response.request().method() === 'POST')
  await page.getByRole('button', { name: '确认入账', exact: true }).click()
  const result = await command
  expect(result.status()).toBe(201)
  await expect(page).toHaveURL(/\/events\/[0-9]+(?:\/print)?$/)
  const eventId = new URL(page.url()).pathname.split('/')[2]!
  return wire<Posted>(page.request, `/events/${eventId}`)
}

test('review a multi-destination receipt, retain its signed copy, and acknowledge an expired issue', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  await grant(seed.principal.accountId, seed.temple, ['issue', 'attach'])
  const session = await login(page, seed.principal)
  function post<T>(path: string, data: object) {
    return wire<T>(page.request, path, { method: 'POST', origin, data, status: 201, csrf: session.csrfToken })
  }
  const lotItem = randomUUID()
  const expired = randomUUID()
  const valid = randomUUID()
  const db = await connectFixtureDb()
  try {
    await db.query("INSERT INTO kufang.item (id,name,base_unit,tracking) VALUES ($1,'合成批次库存','ea','lot')", [lotItem])
    await db.query('INSERT INTO kufang.item_code VALUES ($1,$2,true)', [`SYN-M3-LOT-${seed.tag.toUpperCase()}`, lotItem])
    for (const [id, code, day] of [[expired, 'SYN-EXPIRED', '2024-01-01'], [valid, 'SYN-VALID', '2035-01-01']]) {
      await db.query('INSERT INTO kufang.lot (id,item_id,code) VALUES ($1,$2,$3)', [id, lotItem, code])
      await db.query("INSERT INTO kufang.lot_revision (lot_id,revision,expiry_first,expiry_last,precision) VALUES ($1,1,$2,$2,'day')", [id, day])
    }
  } finally {
    await db.end()
  }
  const draft = await post<Draft>('/drafts', { id: randomUUID(), kind: 'receipt', input: {
    effectiveAt: null, source: '合成捐赠来源', receiptPurpose: '合成发放用途', lines: [
      { ...line(lotItem, '3', expired), to: seed.origin },
      { ...line(lotItem, '2', valid), to: seed.origin },
      { ...line(seed.bowl, '1'), to: seed.destination },
    ],
  } })
  await page.goto(`/drafts/${draft.id}`)
  await showSupplementaryRecords(page)
  await expect(page.getByLabel('来源', { exact: true })).toHaveValue('合成捐赠来源')
  await expect(page.getByLabel('用途', { exact: true })).toHaveValue('合成发放用途')
  const receipt = await confirm(page)
  expect([...receipt.placeIds].sort()).toEqual([seed.origin, seed.destination].sort())
  expect(receipt.expiredLotIds).toEqual([expired])
  await page.goto(`/events/${receipt.eventId}`)
  await page.getByLabel(/附加签署副本/).setInputFiles(signedCopy)
  await page.getByRole('button', { name: '添加签署副本', exact: true }).click()
  await expect(page.getByRole('link', { name: signedCopy.name })).toBeVisible()
  await capture(page, 'receipt-with-signed-copy')

  await page.goto('/movements/new/issue')
  await chooseMenuOption(page, page.getByRole('button', { name: '来源库位', exact: true }), new RegExp(sourceLabel))
  const sources = await openStockPicker(page)
  const lookup = sources.getByRole('textbox', { name: '按名称或编码搜索物品' })
  await lookup.fill('合成批次库存')
  await page.getByRole('list', { name: '物品搜索结果' }).getByRole('button', { name: /SYN-EXPIRED/ }).click()
  await sources.getByRole('button', { name: '查看先到期批次' }).click()
  await sources.getByRole('textbox', { name: '按名称或编码搜索物品' }).click()
  await expect(page.getByRole('list', { name: '物品搜索结果' }).getByRole('button', { name: /SYN-VALID/ })).toBeVisible()
  await expect(page.getByRole('list', { name: '物品搜索结果' }).getByRole('button', { name: /SYN-EXPIRED/ })).toHaveCount(0)
  await sources.getByRole('button', { name: '取消', exact: true }).click()
  await chooseStock(page, '合成批次库存', 'SYN-EXPIRED')
  await expect(page).toHaveURL(/\/drafts\/[a-f0-9-]+$/)
  const issuePath = new URL(page.url()).pathname
  async function autosaveIssue(edit: () => Promise<void>) {
    const saved = page.waitForResponse(response => new URL(response.url()).pathname === `/api/v1${issuePath}`
      && response.request().method() === 'PUT')
    await edit()
    const response = await saved
    expect(response.status()).toBe(200)
    await expect(page.getByRole('button', { name: '确认入账', exact: true })).toBeEnabled()
    return response.request().postDataJSON()
  }
  await showSupplementaryRecords(page)
  const issueNote = '合成过期批发放'
  expect(await autosaveIssue(() => page.getByLabel('发放用途或备注').fill(issueNote)))
    .toMatchObject({ input: { note: issueNote } })
  const rejection = page.waitForResponse(response => response.url().endsWith('/confirm') && response.status() === 409)
  await page.getByRole('button', { name: '确认入账', exact: true }).click()
  expect(await (await rejection).json()).toEqual({
    error: { code: 'EXPIRED_CONFIRMATION_REQUIRED', field: '/lines/0/confirmExpired' },
  })
  const acknowledged = page.getByRole('checkbox', { name: '确认发放此明细中的已过期批次' })
  await expect(acknowledged).toBeVisible()
  await capture(page, 'issue-expiry-review')
  expect(await autosaveIssue(() => acknowledged.check()))
    .toMatchObject({ input: { lines: [{ confirmExpired: true }] } })
  expect((await confirm(page)).kind).toBe('issue')
  const remaining = await wire<HoldingsData>(page.request, `/holdings?placeId=${seed.origin}&itemId=${lotItem}&lotId=${expired}`)
  expect(remaining.rows.map(row => [row.lotId, row.qty])).toEqual([[expired, '2']])
})

test('transfer with a destination override, damage stock, repair a portion and review disposal as a distinct account', async ({ page, browser, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  await grant(seed.principal.accountId, seed.temple, ['damage', 'repair', 'adjust'])
  await grant(seed.principal.accountId, seed.temple, ['dispose'], 'approval')
  await grant(seed.outsider.accountId, seed.temple, ['read', 'approve'])
  await login(page, seed.principal)
  await page.clock.install()
  await page.goto('/movements/new/transfer')
  await chooseMenuOption(page, page.getByRole('button', { name: '默认目标库位', exact: true }), new RegExp(destinationLabel))
  await chooseMenuOption(page, page.getByRole('button', { name: '来源库位', exact: true }), new RegExp(sourceLabel))
  const firstSource = await openStockPicker(page)
  await firstSource.getByRole('textbox', { name: '按名称或编码搜索物品' }).fill(lampName)
  await firstSource.getByRole('list', { name: '物品搜索结果' }).getByRole('button', { name: new RegExp(lampName) }).click()
  await page.clock.pauseAt(await page.evaluate(() => Date.now() + 1000))

  const draftsPath = '**/api/v1/drafts'
  let releaseSave!: () => void
  const holdSave = new Promise<void>(resolve => { releaseSave = resolve })
  let saveStarted = false
  await page.route(draftsPath, async route => {
    saveStarted = true
    await holdSave
    await route.continue()
  }, { times: 1 })
  const saveButton = page.getByRole('button', { name: '保存草稿', exact: true })
  const targets = page.getByRole('button', { name: '目标库位', exact: true })
  const persisted = page.waitForResponse(response => response.url().endsWith('/api/v1/drafts')
    && response.request().method() === 'POST')
  try {
    await firstSource.getByRole('button', { name: '加入明细' }).click()
    await expect(firstSource).toHaveCount(0)
    const effectiveTime = page.getByRole('region', { name: '生效时间', exact: true })
    await effectiveTime.getByRole('button', { name: '指定时间', exact: true }).click()
    await effectiveTime.getByRole('button', { name: '选择日期（纽约）', exact: true }).click()
    const calendar = page.getByRole('dialog', { name: '选择日期（纽约）', exact: true })
    await expect(calendar).toBeVisible()
    await page.clock.runFor(1200)
    expect(saveStarted, 'M7IR-05 defers transfer autosave while the effective date calendar is open').toBe(false)
    await page.keyboard.press('Escape')
    await expect(calendar).toBeHidden()
    await effectiveTime.getByRole('button', { name: '使用自动时间', exact: true }).click()

    const secondSource = await openStockPicker(page)
    await page.clock.runFor(1200)
    await expect(page).toHaveURL(/\/movements\/new\/transfer$/)
    await expect(secondSource).toBeVisible()
    expect(saveStarted).toBe(false)

    await secondSource.getByRole('textbox', { name: '按名称或编码搜索物品' }).fill(bowlName)
    await page.clock.runFor(200)
    await secondSource.getByRole('list', { name: '物品搜索结果' }).getByRole('button', { name: new RegExp(bowlName) }).click()
    await secondSource.getByRole('button', { name: '加入明细' }).click()
    await expect(secondSource).toHaveCount(0)
    await targets.nth(1).click()
    await page.clock.runFor(1200)
    expect(saveStarted).toBe(false)
    await page.getByRole('listbox', { name: '目标库位' }).getByRole('option', { name: /合成盘点库位/ }).click()
    await expect(saveButton).toBeEnabled()

    await page.clock.resume()
    await expect.poll(() => saveStarted).toBe(true)
    await expect(saveButton).toBeDisabled()
  } finally {
    releaseSave()
  }
  const response = await persisted
  expect(response.status()).toBe(201)
  expect(response.request().postDataJSON()).toMatchObject({ input: { lines: [
    { itemId: seed.lamp, to: seed.destination }, { itemId: seed.bowl, to: seed.countPlace },
  ] } })
  await expect(page).toHaveURL(/\/drafts\/[a-f0-9-]+$/)
  await expect(page.getByRole('button', { name: '确认入账', exact: true })).toBeEnabled()
  await expect(targets.first()).toContainText(destinationLabel)
  await expect(targets.nth(1)).toContainText('合成盘点库位')
  expect((await wire<{ place: { id: string } }>(page.request, '/preferences/destinations/transfer')).place.id).toBe(seed.destination)
  await capture(page, 'transfer-with-override')
  expect((await confirm(page)).placeIds).toHaveLength(3)

  await page.goto('/movements/new/damage')
  await chooseMenuOption(page, page.getByRole('button', { name: '来源库位', exact: true }), new RegExp(sourceLabel))
  await chooseStock(page, lampName)
  await expect(page.getByText(sourceLabel, { exact: false }).first()).toBeVisible()
  await page.getByLabel('录入数量').fill('2')
  await saveReview(page)
  await confirm(page)
  const damage = `/browse/damage?profile=operator&locationDetail=true&lotDetail=true&placeId=${seed.origin}&itemId=${seed.lamp}`
  const pickDamage = async (action: '修复' | '报废') => {
    await page.goto(damage)
    await page.getByRole('button', { name: '选择', exact: true }).click()
    await page.getByRole('checkbox', { name: `选择 ${lampName}`, exact: true }).check()
    const selection = page.locator('.browse-selection')
    await selection.getByRole('combobox', { name: '选择操作' }).click()
    await page.getByRole('listbox').getByRole('option', { name: action, exact: true }).click()
    await selection.getByRole('button', { name: action, exact: true }).click()
    const review = page.getByRole('dialog', { name: '检查所选项目' })
    await expect(review).toContainText('已核对 1 项，共 1 条可用明细')
    return review
  }
  const repair = await pickDamage('修复')
  await expect(repair).toHaveCSS('opacity', '1')
  await capture(page, 'pending-damage')
  await repair.getByRole('button', { name: '继续填写' }).click()
  await expect(page).toHaveURL(/action=repair/)
  await page.getByLabel('录入数量').fill('1')
  await saveReview(page)
  await confirm(page)

  const pending = await wire<{ rows: { remaining: string }[] }>(page.request, `/damage/pending?placeId=${seed.origin}&itemId=${seed.lamp}`)
  expect(pending.rows.map(row => row.remaining)).toEqual(['1'])
  const dispose = await pickDamage('报废')
  await dispose.getByRole('button', { name: '继续填写' }).click()
  await expect(page).toHaveURL(/action=dispose/)
  await saveReview(page)
  const rejection = page.waitForResponse(response => response.url().endsWith('/confirm') && response.status() === 409)
  await page.getByRole('button', { name: '确认入账', exact: true }).click()
  expect(await (await rejection).json()).toEqual({ error: { code: 'APPROVAL_REQUIRED', field: null } })
  await page.getByRole('button', { name: '提交审批' }).click()
  await page.getByRole('link', { name: '查看审批' }).click()
  await expect(page.getByRole('button', { name: '批准并入账' })).toHaveCount(0)
  const reviewPath = new URL(page.url()).pathname
  const mobile = test.info().project.name === 'mobile'
  const reviewerContext = await browser.newContext({ baseURL: origin, viewport: page.viewportSize(), isMobile: mobile, hasTouch: mobile })
  const reviewer = await reviewerContext.newPage()
  try {
    await login(reviewer, seed.outsider)
    await reviewer.goto('/approvals')
    await reviewer.getByRole('link', { name: '审核处置' }).click()
    await expect(reviewer).toHaveURL(new RegExp(reviewPath + '$'))
    await expect(reviewer.getByText('变化 -1 个')).toBeVisible()
    await capture(reviewer, 'distinct-approval')
    await reviewer.getByRole('button', { name: '批准并入账' }).click()
    await expect(reviewer).toHaveURL(/\/events\/[0-9]+$/)
  } finally {
    await reviewerContext.close()
  }
  await page.goto(damage)
  await expect(page.getByRole('heading', { name: '没有匹配的结果', exact: true })).toBeVisible()
  const balances = `/balances?placeId=${seed.origin}&itemId=${seed.lamp}`
  expect((await wire<{ fit: string }>(page.request, balances)).fit).toBe('6')
  await page.goto('/operations')
  await page.getByRole('link', { name: '登记盘亏' }).click()
  await chooseMenuOption(page, page.getByRole('button', { name: '来源库位', exact: true }), new RegExp(sourceLabel))
  await chooseStock(page, lampName)
  await showSupplementaryRecords(page)
  await page.getByLabel('原因或备注').fill('合成盘亏原因')
  await saveReview(page)
  await confirm(page)
  expect((await wire<{ fit: string }>(page.request, balances)).fit).toBe('5')
})

test('room go-live shows missing opening and requires permanent confirmation for an empty reviewed room', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  const id = randomUUID()
  await grant(seed.principal.accountId, seed.temple, ['commission', 'manage_places'])
  const db = await connectFixtureDb()
  try {
    await db.query(`INSERT INTO kufang.place (id,parent_id,room_id,code,label,kind,storable,phase)
      VALUES ($1,$2,$1,'M3-ROOM','合成待启用库房','room',true,'commissioning')`, [id, seed.temple])
  } finally {
    await db.end()
  }
  const { csrfToken } = await login(page, seed.principal)
  await page.goto('/admin/places')
  await page.getByRole('link', { name: '启用库房', exact: true }).click()
  const readiness = `/admin/places/rooms/${id}/go-live`
  await expect(page).toHaveURL(new RegExp(readiness + '$'))
  await expect(page.getByText(/还没有经过审核的期初库存/)).toBeVisible()
  await expect(page.getByRole('button', { name: '确认启用库房' })).toHaveCount(0)
  await capture(page, 'room-missing-opening')
  await wire(page.request, '/openings/replace', { method: 'POST', origin, csrf: csrfToken, status: 201,
    data: { roomId: id, expectedRevision: 0, targets: [] } })
  await page.reload()
  const activation = page.getByRole('button', { name: '确认启用库房' })
  await expect(activation).toBeDisabled()
  await page.getByRole('checkbox', { name: '我确认永久启用此库房' }).check()
  await activation.click()
  await expect(page.getByText(/库房已启用/)).toBeVisible()
  await capture(page, 'room-live')
})
