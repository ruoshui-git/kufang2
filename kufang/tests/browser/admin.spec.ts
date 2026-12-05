import { randomUUID } from 'node:crypto'
import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page } from '@playwright/test'
import type { Account, CatalogItem, Draft, Grant, HoldingsData, PlaceSummary, Session } from '../../resources/js/wire.ts'
import { connectFixtureDb, destinationLabel, fixtureOrigin, lampName, seedScenario, synthetic, wire } from './fixtures.ts'

test.skip(synthetic, 'M2 admin tests exercise the real Laravel/PostgreSQL service.')
test.setTimeout(120_000)

async function capture(page: Page, name: string) {
  const result = await new AxeBuilder({ page }).analyze()
  expect(result.violations.filter(issue => issue.impact === 'serious' || issue.impact === 'critical'), name).toEqual([])
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(await page.evaluate(() => innerWidth))
  const path = test.info().outputPath(`${name}.png`)
  await page.screenshot({ path, fullPage: true })
  await test.info().attach(name, { path, contentType: 'image/png' })
}

function waitForDraftReload(page: Page, id: string) {
  return page.waitForResponse(response => response.request().isNavigationRequest()
    && response.frame() === page.mainFrame() && new URL(response.url()).pathname === `/drafts/${id}`)
}

async function adminFixture(page: Page, baseURL?: string, workflows = false) {
  const origin = fixtureOrigin(baseURL)
  const scenario = await seedScenario(origin, workflows)
  const { principal } = scenario.seed
  const db = await connectFixtureDb()
  try {
    await db.query(`INSERT INTO kufang.capability (account_id,name,place_id,mode)
      SELECT $1,name,NULL,'direct' FROM unnest($2::text[]) AS name`,
    [principal.accountId, ['catalog_write', 'manage_people', 'manage_grants', 'manage_places', 'read', 'retire_place']])
  } finally {
    await db.end()
  }
  await page.goto('/login')
  await page.getByLabel('账号').fill(principal.login)
  await page.getByLabel('密码').fill(principal.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/holdings$/)
  const session = await wire<Session>(page.request, '/session')
  const csrf = await page.evaluate(() => JSON.parse(sessionStorage.getItem('kufang.csrf') ?? 'null').csrfToken as string)
  function write<T>(path: string, data: object, method: 'POST' | 'PUT' = 'POST') {
    return wire<T>(page.request, path, { data, csrf, origin, method, status: method === 'POST' ? 201 : 200 })
  }
  return { ...scenario, session, write }
}

const simpleItem = { name: '合成管理物品', description: '', category: null, variant: null, baseUnit: 'ea',
  isSet: false, compositionNote: null, aliases: [], conversions: [] }

test('catalog, quantities and barcodes through admin pages', async ({ page, baseURL }) => {
  const { seed } = await adminFixture(page, baseURL)
  const index = await page.goto('/admin')
  expect(index?.status()).toBe(200)
  expect(await index?.headerValue('cache-control')).toContain('no-store')
  expect(await index?.headerValue('vary')).toContain('X-Inertia')
  await capture(page, 'admin-index')
  await page.getByRole('link', { name: '物品目录' }).click()
  await page.getByText('分类和单位', { exact: true }).click()
  const category = `合成分类 ${seed.tag}`
  await page.getByLabel('名称', { exact: true }).fill(category)
  await page.getByRole('button', { name: '保存分类' }).click()
  await expect(page.getByLabel('分类', { exact: true }).locator('option', { hasText: category })).toHaveCount(1)

  await page.getByRole('button', { name: '新建物品', exact: true }).click()
  const form = page.getByRole('form', { name: '新建物品' })
  const code = `UI-${seed.tag.toUpperCase()}`
  await form.getByLabel('物品编码').fill(code)
  await form.getByLabel('物品名称').fill(simpleItem.name)
  await form.getByLabel('分类', { exact: true }).selectOption({ label: category })
  await form.getByLabel('基本单位').selectOption('ea')
  await form.getByRole('button', { name: '添加换算' }).click()
  await form.getByLabel('录入单位').selectOption('syn-box')
  await form.getByLabel('换算为基本单位的倍数').fill('12')
  await form.getByRole('button', { name: '创建物品' }).click()
  await expect(page).toHaveURL(/\/admin\/catalog\/items\/[a-f0-9-]+$/)
  await expect(page.getByRole('heading', { name: simpleItem.name })).toBeVisible()
  const id = page.url().split('/').at(-1)!
  expect(await wire<CatalogItem>(page.request, `/catalog/items/${id}`)).toMatchObject({
    code, conversions: [{ entryUnit: 'syn-box', factor: '12' }],
  })
  await page.getByLabel('当前条码（每行一个）').fill(`BAR-${seed.tag}`)
  await page.getByRole('button', { name: '保存条码' }).click()
  await expect(page.getByText('条码已保存。')).toBeVisible()
  await capture(page, 'catalog-item')
  await page.getByLabel('停用物品').check()
  await page.getByRole('button', { name: '保存物品' }).click()
  await expect(page.getByText('已停用', { exact: true })).toBeVisible()
  expect(await wire<CatalogItem>(page.request, `/catalog/items/${id}`)).toMatchObject({ retired: true })
})

test('place move confirmation, people, activities and account grants', async ({ page, baseURL }) => {
  const { seed, write } = await adminFixture(page, baseURL)
  const otherTemple = randomUUID()
  const templeLabel = `合成另一寺院 ${seed.tag}`
  await write('/places', { id: otherTemple, code: `OTHER-${seed.tag}`, parentId: null, label: templeLabel, kind: 'temple', storable: false })
  await page.goto('/admin/places')
  await page.getByLabel('库位名称或路径').fill(`SYN-BROWSER-${seed.tag}/DESTINATION`)
  await page.getByRole('button', { name: '搜索库位' }).click()
  await page.getByRole('button', { name: new RegExp(`^${destinationLabel} ·`) }).click()
  await page.getByLabel('上级库位').selectOption(otherTemple)
  await page.getByRole('button', { name: '检查移动影响' }).click()
  await expect(page.getByText(/原寺院的人员可能失去访问权限/)).toBeVisible()
  expect(await wire<PlaceSummary>(page.request, `/places/${seed.destination}`)).toMatchObject({ parentId: seed.temple })
  await capture(page, 'place-move-confirmation')
  await page.getByRole('button', { name: '确认移动' }).click()
  await expect(page.getByRole('button', { name: new RegExp(`OTHER-${seed.tag}/DESTINATION`) })).toBeVisible()
  expect(await wire<PlaceSummary>(page.request, `/places/${seed.destination}`)).toMatchObject({ parentId: otherTemple })

  await page.goto('/admin/people?view=attributions')
  await page.getByRole('button', { name: '新建署名人员' }).click()
  const person = `合成见证 ${seed.tag}`
  await page.getByLabel('显示姓名').fill(person)
  await page.getByLabel('署名角色').selectOption('witness')
  await page.getByLabel('库位范围').selectOption(seed.destination)
  await page.getByRole('button', { name: '添加署名范围' }).click()
  await capture(page, 'people-roles')
  await page.getByRole('button', { name: '保存人员' }).click()
  await expect(page.getByRole('button', { name: person })).toBeVisible()

  const typeId = randomUUID()
  await write('/activities/types', { id: typeId, label: `合成类型 ${seed.tag}`, position: 0, active: true })
  await page.goto('/admin/activities')
  await page.getByRole('button', { name: '新建活动' }).click()
  const activity = `合成活动 ${seed.tag}`
  await page.getByLabel('名称', { exact: true }).fill(activity)
  await page.getByLabel('活动类型', { exact: true }).selectOption(typeId)
  await page.getByLabel('开始日期', { exact: true }).fill('2026-12-04')
  await page.getByLabel('关联库位').selectOption(seed.destination)
  await page.getByRole('button', { name: '添加库位', exact: true }).click()
  await capture(page, 'activities')
  await page.getByRole('button', { name: '保存活动' }).click()
  await expect(page.getByRole('button', { name: activity })).toBeVisible()

  await page.goto('/admin/access')
  await page.getByLabel('登录名').fill(seed.outsider.login)
  await page.getByRole('button', { name: '搜索', exact: true }).click()
  await page.getByRole('link', { name: seed.outsider.login }).click()
  await page.getByText('运维命令', { exact: true }).click()
  const commands = page.locator('code')
  await expect(commands).toHaveText([
    './kufang/run account-create --login LOGIN --reason REASON',
    './kufang/run account-create --login LOGIN --reason REASON --first-admin',
    `./kufang/run account-enable --account ${seed.outsider.accountId} --reason REASON`,
    `./kufang/run account-disable --account ${seed.outsider.accountId} --reason REASON`,
    `./kufang/run password-reset --account ${seed.outsider.accountId} --reason REASON`,
  ])
  await expect(page.getByRole('form')).toHaveCount(1)
  await page.getByRole('button', { name: '添加权限' }).click()
  await page.getByLabel('操作').selectOption('adjust')
  await page.getByLabel('库位范围').selectOption(seed.destination)
  await page.getByLabel('权限方式').selectOption('approval')
  await capture(page, 'account-grants')
  await page.getByRole('button', { name: '保存权限' }).click()
  await expect(page.getByText('权限已保存。')).toBeVisible()
  await expect(page.getByRole('button', { name: '保存权限' })).toBeDisabled()
  const grants = await wire<{ grants: Grant[] }>(page.request, `/admin/accounts/${seed.outsider.accountId}/grants`)
  expect(grants.grants).toEqual([{ name: 'adjust', placeId: seed.destination, mode: 'approval' }])
  expect(await wire<Account>(page.request, `/admin/accounts/${seed.outsider.accountId}`)).toEqual({
    id: seed.outsider.accountId, login: seed.outsider.login, enabled: true,
  })

  const { viewport, deviceScaleFactor, isMobile, hasTouch } = test.info().project.use
  const outsider = await page.context().browser()!.newContext({ baseURL, viewport, deviceScaleFactor, isMobile, hasTouch })
  try {
    await wire(outsider.request, '/session', { method: 'POST', origin: fixtureOrigin(baseURL), data: { login: seed.outsider.login, password: seed.outsider.password } })
    const denied = await outsider.request.get('/admin/access')
    expect(denied.status()).toBe(403)
    expect(await denied.text()).not.toContain(seed.principal.login)

    await write('/admin/grants', { accountId: seed.outsider.accountId, grants: [
      { name: 'read', placeId: seed.destination, mode: 'direct' },
      { name: 'manage_places', placeId: seed.destination, mode: 'direct' },
    ] }, 'PUT')
    const scoped = await outsider.newPage()
    await scoped.goto('/login')
    await scoped.getByLabel('账号').fill(seed.outsider.login)
    await scoped.getByLabel('密码').fill(seed.outsider.password)
    await scoped.getByRole('button', { name: '登录', exact: true }).click()
    await expect(scoped).toHaveURL(/\/holdings$/)
    const scopedPlaces = await scoped.goto('/admin/places')
    const scopedHtml = await scopedPlaces!.text()
    expect(scopedHtml).not.toContain(otherTemple)
    expect(scopedHtml).not.toContain(templeLabel)
    await scoped.getByRole('button', { name: `${destinationLabel} · DESTINATION` }).click()
    await expect(scoped.getByLabel('上级库位')).toHaveCount(0)
    await scoped.getByLabel('库位名称', { exact: true }).fill('合成改名库位')
    const rename = scoped.waitForResponse(response => new URL(response.url()).pathname === `/api/v1/places/${seed.destination}`
      && response.request().method() === 'PUT')
    await scoped.getByRole('button', { name: '保存库位' }).click()
    const renamed = await rename
    expect(renamed.status()).toBe(200)
    expect(renamed.request().postDataJSON()).not.toHaveProperty('parentId')
    await expect(scoped.getByRole('button', { name: '合成改名库位 · DESTINATION' })).toBeVisible()
    await capture(scoped, 'scoped-places')
  } finally {
    await outsider.close()
  }
})

test('receipt defaults, ambiguous scan and one-shot undo, generated lots and count focus', async ({ page, baseURL }) => {
  const { seed, draft, workflows, write } = await adminFixture(page, baseURL, true)
  if (!workflows) throw new Error('Count and transfer fixtures missing.')
  const assetId = randomUUID()
  const itemId = randomUUID()
  const duplicate = `SYN-LAMP-${seed.tag.toUpperCase()}`
  await write('/items', { ...simpleItem, id: itemId, name: '合成跟踪单件', code: `SERIAL-${seed.tag.toUpperCase()}`, tracking: 'serial' })
  await write('/units/tracked', { id: assetId, itemId, assetTag: `UNIT-${seed.tag}`, manufacturerSerial: duplicate })
  await page.addInitScript(() => {
    let marks: string[] = []
    let frames = 0
    window.addEventListener('test-camera-frame', event => {
      marks = (event as CustomEvent<string[]>).detail
      frames = 0
    })
    Object.defineProperty(window, 'BarcodeDetector', { configurable: true, value: class {
      detect() {
        document.documentElement.dataset.testCameraFrames = String(++frames)
        return Promise.resolve(marks.map(rawValue => ({ rawValue })))
      }
    } })
    Object.defineProperty(navigator.mediaDevices, 'getUserMedia', { configurable: true,
      value: () => Promise.resolve(new MediaStream()),
    })
    HTMLMediaElement.prototype.play = () => Promise.resolve()
  })
  await page.goto(`/drafts/${draft.id}`)
  await page.getByText('扫描入库明细', { exact: true }).click()
  const scan = page.getByLabel('扫描或输入编码')
  await scan.fill(duplicate)
  await scan.press('Enter')
  await expect(page.getByText('此编码有多个匹配，请选择一项。')).toBeVisible()
  await expect(page.getByRole('button', { name: '撤销暂存' })).toHaveCount(0)
  await page.getByRole('button', { name: new RegExp(`单件.*UNIT-${seed.tag}`) }).click()
  await expect(page.getByText('已暂存一件。请保存草稿。')).toBeVisible()
  await expect(page.getByLabel('数量', { exact: true })).toHaveCount(2)
  await capture(page, 'receipt-scan-staged')
  await page.getByRole('button', { name: '撤销暂存' }).click()
  await expect(page.getByLabel('数量', { exact: true })).toHaveCount(1)
  await expect(page.getByRole('button', { name: '撤销暂存' })).toHaveCount(0)
  expect(await wire<Draft>(page.request, `/drafts/${draft.id}`)).toMatchObject({ version: draft.version })

  let cameraRequests = 0
  page.on('request', request => {
    if (new URL(request.url()).pathname === '/api/v1/scan/candidates') cameraRequests++
  })
  async function cameraFrame(codes: string[]) {
    await page.evaluate(values => {
      document.documentElement.dataset.testCameraFrames = '0'
      window.dispatchEvent(new CustomEvent('test-camera-frame', { detail: values }))
    }, codes)
    await page.waitForFunction(() => Number(document.documentElement.dataset.testCameraFrames) >= 3)
  }
  await page.getByRole('button', { name: '打开相机' }).click()
  await cameraFrame([`UNIT-${seed.tag}`])
  await expect(page.getByRole('button', { name: '撤销暂存' })).toBeVisible()
  await page.getByRole('button', { name: '撤销暂存' }).click()
  await page.waitForFunction(() => Number(document.documentElement.dataset.testCameraFrames) >= 6)
  expect(cameraRequests).toBe(1)
  await expect(page.getByLabel('数量', { exact: true })).toHaveCount(1)
  await cameraFrame([])
  await cameraFrame([`UNIT-${seed.tag}`])
  await expect(page.getByRole('button', { name: '撤销暂存' })).toBeVisible()
  expect(cameraRequests).toBe(2)
  const stagedLine = page.getByRole('group', { name: '第 2 项' })
  await stagedLine.getByLabel('数量', { exact: true }).fill('2')
  await expect(page.getByRole('button', { name: '撤销暂存' })).toHaveCount(0)
  await stagedLine.getByRole('button', { name: '移除此项' }).click()
  await page.getByRole('button', { name: '关闭相机' }).click()

  await page.getByLabel('默认目标库位').selectOption(seed.destination)
  await page.getByRole('button', { name: '在入库草稿中创建物品' }).click()
  const form = page.getByRole('form', { name: '新建物品' })
  const name = `合成批次物品 ${seed.tag}`
  await form.getByLabel('物品名称').fill(name)
  await form.getByLabel('物品编码').fill(`LOT-UI-${seed.tag.toUpperCase()}`)
  await form.getByLabel('基本单位').selectOption('ea')
  await form.getByLabel('跟踪方式').selectOption('lot')
  await form.getByRole('button', { name: '创建物品' }).click()
  await expect(page.getByRole('button', { name, exact: true })).toBeVisible()
  await page.getByRole('button', { name: '此项使用默认库位' }).click()
  await page.getByRole('button', { name: '生成批次', exact: true }).click()
  const saved = page.waitForResponse(response => response.url().endsWith(`/drafts/${draft.id}/receipt-lots`))
  await page.getByRole('button', { name: '保存草稿' }).click()
  expect((await saved).status()).toBe(200)
  await expect(page.getByText('草稿生成')).toBeVisible()
  expect(await wire<{ place: PlaceSummary }>(page.request, '/preferences/destinations/receipt')).toMatchObject({ place: { id: seed.destination } })
  const retained = await wire<Draft>(page.request, `/drafts/${draft.id}`)
  if (retained.kind !== 'receipt') throw new Error('Expected a receipt draft.')
  expect(retained.input.lines[0]).toMatchObject({ to: seed.destination, allocations: [{ lotId: expect.any(String) }] })
  const pageReload = await page.reload()
  const html = await pageReload!.text()
  expect(html).toContain('generatedLotGroups')
  const lot = retained.input.lines[0]!.allocations[0]!.lotId
  expect(html).toContain(JSON.stringify({ lineIndex: 0, allocationIndex: 0, lotId: lot }).slice(1, -1))
  await expect(page.getByLabel('默认目标库位')).toHaveValue(seed.destination)
  await capture(page, 'receipt-generated-lot')
  await page.getByRole('button', { name: '改变此项批次日期' }).click()
  await page.getByLabel('有效期精度').selectOption('day')
  await page.getByLabel('有效期起始日期').fill('2027-01-01')
  const split = page.waitForResponse(response => response.url().endsWith(`/drafts/${draft.id}/receipt-lots`))
  const reopened = waitForDraftReload(page, draft.id)
  await page.getByRole('button', { name: '保存草稿' }).click()
  expect((await split).status()).toBe(200)
  expect((await reopened).status()).toBe(200)
  const changed = await wire<Draft>(page.request, `/drafts/${draft.id}`)
  if (changed.kind !== 'receipt') throw new Error('Expected a receipt draft.')
  expect(changed.input.lines[0]!.allocations[0]!.lotId).not.toBe(lot)
  await expect(page.getByText('草稿生成')).toBeVisible()

  const { id: transferId } = workflows.transfer
  await page.goto(`/drafts/${transferId}`)
  await page.getByLabel('默认目标库位').selectOption(seed.countPlace)
  await page.getByLabel('目标库位', { exact: true }).selectOption('')
  const navigated = waitForDraftReload(page, transferId)
  await page.getByRole('button', { name: '保存草稿' }).click()
  expect((await navigated).status()).toBe(200)
  await expect(page.getByRole('button', { name: '保存草稿' })).toBeDisabled()
  expect(await wire<{ place: PlaceSummary }>(page.request, '/preferences/destinations/transfer')).toMatchObject({ place: { id: seed.countPlace } })
  expect(await wire<Draft>(page.request, `/drafts/${transferId}`)).toMatchObject({ input: { lines: [{ to: seed.countPlace }] } })
  await expect(page.locator('main')).toContainText(lampName)
  await page.getByLabel('默认目标库位').selectOption('')
  await page.getByLabel('目标库位', { exact: true }).selectOption(seed.destination)
  const overridesSaved = waitForDraftReload(page, transferId)
  await page.getByRole('button', { name: '保存草稿' }).click()
  expect((await overridesSaved).status()).toBe(200)
  await expect(page.getByLabel('目标库位', { exact: true })).toHaveValue(seed.destination)
  expect(await wire(page.request, '/preferences/destinations/transfer')).toEqual({ place: null })
  expect(await wire<Draft>(page.request, `/drafts/${transferId}`)).toMatchObject({ input: { lines: [{ to: seed.destination }] } })

  await page.goto(`/counts/${workflows.count.id}`)
  await page.getByText('扫描定位盘点明细', { exact: true }).click()
  const countCode = page.getByLabel('扫描或输入编码')
  await countCode.fill(`SYN-BOWL-${seed.tag.toUpperCase()}`)
  await countCode.press('Enter')
  await expect(page.locator('#count-row-0')).toBeFocused()
  expect(await wire(page.request, `/counts/${workflows.count.id}`)).toEqual(workflows.count)
  await capture(page, 'count-scan-focus')
})

test('M2R-05 receipt item scans stage one locally and undo only the latest eligible scan', async ({ page, baseURL }) => {
  const { seed, draft, write } = await adminFixture(page, baseURL)
  const draftPath = `/drafts/${draft.id}`
  const stockPath = `/holdings?placeId=${seed.origin}&itemId=${seed.lamp}`
  const untouched = await wire<Draft>(page.request, draftPath)
  const originalStock = (await wire<HoldingsData>(page.request, stockPath)).rows
  const lotCode = `LOT-SCAN-${seed.tag.toUpperCase()}`
  const lotId = randomUUID()
  await write('/items', { ...simpleItem, id: lotId, code: lotCode, tracking: 'lot' })
  const retiredCode = `RETIRED-SCAN-${seed.tag.toUpperCase()}`
  const retiredId = randomUUID()
  const retiredItem = { ...simpleItem, code: retiredCode, tracking: 'none' }
  await write('/items', { ...retiredItem, id: retiredId })
  await write(`/items/${retiredId}`, { ...retiredItem, expectedVersion: 1, retired: true }, 'PUT')

  await page.goto(draftPath)
  await page.getByText('扫描入库明细', { exact: true }).click()
  const scan = page.getByLabel('扫描或输入编码')
  const staged = page.getByRole('button', { name: '撤销暂存' })
  const quantity = (line: number) => page.getByRole('group', { name: `第 ${line} 项` }).getByLabel('数量', { exact: true })
  async function scanCode(code: string) {
    await scan.fill(code)
    await scan.press('Enter')
  }
  const lamp = `SYN-LAMP-${seed.tag.toUpperCase()}`
  await scanCode(retiredCode)
  await expect(page.getByText('此物品不可用于入库。')).toBeVisible()
  await expect(quantity(1)).toHaveValue('2')
  await expect(staged).toHaveCount(0)

  await scanCode(lamp)
  await expect(quantity(1)).toHaveValue('3')
  await scanCode(lamp)
  await expect(quantity(1)).toHaveValue('4')
  await staged.click()
  await expect(quantity(1)).toHaveValue('3')
  await expect(staged).toHaveCount(0)
  expect(await wire<Draft>(page.request, draftPath)).toEqual(untouched)

  await scanCode(lotCode)
  const lotLine = page.getByRole('group', { name: '第 2 项' })
  await expect(quantity(2)).toHaveValue('1')
  await staged.click()
  await expect(lotLine).toHaveCount(0)
  await expect(staged).toHaveCount(0)
  await scanCode(lotCode)
  await expect(quantity(2)).toHaveValue('1')
  await scanCode(lotCode)
  await expect(quantity(2)).toHaveValue('2')
  await expect(lotLine.getByLabel('分配数量（基本单位）')).toHaveCount(2)
  await quantity(1).fill('5')
  await staged.click()
  await expect(quantity(2)).toHaveValue('1')
  await expect(lotLine.getByLabel('分配数量（基本单位）')).toHaveCount(1)
  await expect(quantity(1)).toHaveValue('5')
  await lotLine.getByRole('button', { name: '移除此项' }).click()

  await scanCode(lamp)
  await expect(quantity(1)).toHaveValue('6')
  await quantity(1).fill('7')
  await expect(staged).toHaveCount(0)
  await scanCode(lamp)
  await expect(quantity(1)).toHaveValue('8')
  expect((await wire<HoldingsData>(page.request, stockPath)).rows).toEqual(originalStock)
  await capture(page, 'receipt-staged-item')
  const saved = waitForDraftReload(page, draft.id)
  await page.getByRole('button', { name: '保存草稿' }).click()
  expect((await saved).status()).toBe(200)
  await expect(quantity(1)).toHaveValue('8')
  await page.getByRole('button', { name: '确认入账' }).click()
  await expect(page).toHaveURL(/\/events\/\d+\/print$/)
  expect(await wire<Draft>(page.request, draftPath)).toMatchObject({ status: 'posted', input: { lines: [{ qty: '8' }] } })
  await page.goto(draftPath)
  await expect(page.getByText('已入账', { exact: true })).toBeVisible()
  await expect(staged).toHaveCount(0)
})

for (const kind of ['transfer', 'receipt'] as const) {
  test(`M2R-06 reopened ${kind} lines retain their concrete destinations until explicitly set to use default`, async ({ page, baseURL }) => {
    const { seed, write } = await adminFixture(page, baseURL)
    const line = { itemId: seed.lamp, entryUnit: 'ea', qty: '1', allocations: [{ lotId: null, unitId: null, qty: '1' }],
      ...(kind === 'transfer' ? { from: seed.origin, condition: 'fit' } : {}) }
    const draft = await write<Draft>('/drafts', { id: randomUUID(), kind, input: { lines: [
      { ...line, to: seed.destination }, { ...line, to: seed.countPlace },
    ] } })
    await write(`/preferences/destinations/${kind}`, { placeId: seed.destination }, 'PUT')
    await page.goto(`/drafts/${draft.id}`)
    const common = page.getByLabel('默认目标库位')
    const save = page.getByRole('button', { name: '保存草稿' })
    const transferTarget = page.getByLabel('目标库位', { exact: true }).first()
    const receiptRow = page.getByRole('group', { name: '第 1 项' })
    const receiptTarget = receiptRow.getByRole('button', { name: destinationLabel, exact: true })
    await expect(common).toHaveValue(seed.destination)
    await common.selectOption(seed.countPlace)
    if (kind === 'transfer') await expect(transferTarget).toHaveValue(seed.destination)
    else await expect(receiptTarget).toBeVisible()
    await capture(page, `${kind}-reopened-destinations`)
    const saved = waitForDraftReload(page, draft.id)
    await save.click()
    expect((await saved).status()).toBe(200)
    await expect(common).toHaveValue(seed.countPlace)
    expect(await wire<Draft>(page.request, `/drafts/${draft.id}`)).toMatchObject({
      input: { lines: [{ to: seed.destination }, { to: seed.countPlace }] },
    })

    if (kind === 'transfer') await transferTarget.selectOption('')
    else {
      await page.getByRole('button', { name: '添加物品' }).click()
      const added = page.getByRole('group', { name: '第 3 项' })
      await expect(added.getByRole('button', { name: '合成盘点库位', exact: true })).toBeVisible()
      await added.getByRole('button', { name: '移除此项' }).click()
      await receiptRow.getByRole('button', { name: '此项使用默认库位' }).click()
    }
    const switched = waitForDraftReload(page, draft.id)
    await save.click()
    expect((await switched).status()).toBe(200)
    expect(await wire<Draft>(page.request, `/drafts/${draft.id}`)).toMatchObject({
      input: { lines: [{ to: seed.countPlace }, { to: seed.countPlace }] },
    })
  })
}
