import { randomUUID } from 'node:crypto'
import AxeBuilder from '@axe-core/playwright'
import { expect, type Page } from '@playwright/test'
import { test } from './worker-fixture.ts'
import type { Account, CatalogItem, CatalogUnit, Draft, Grant, HoldingsData, PageRows, PlaceSummary, ReceiptLine, Session } from '../../resources/js/wire.ts'
import { boxUnit, bowlName, chooseMenuOption, connectFixtureDb, destinationLabel, fixtureOrigin, lampName, seedScenario, synthetic, wire } from './fixtures.ts'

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
  await expect(page).toHaveURL(/\/dashboard$/)
  const session = await wire<Session>(page.request, '/session')
  const csrf = await page.evaluate(() => JSON.parse(sessionStorage.getItem('kufang.csrf') ?? 'null').csrfToken as string)
  function write<T>(path: string, data: object, method: 'POST' | 'PUT' = 'POST') {
    return wire<T>(page.request, path, { data, csrf, origin, method, status: method === 'POST' ? 201 : 200 })
  }
  return { ...scenario, session, write }
}

function receiptLine(itemId: string, to: string, qty = '1'): ReceiptLine {
  return { itemId, to, qty, entryUnit: 'ea', allocations: [{ lotId: null, unitId: null, qty }] }
}

function receiptRow(page: Page, line: number) {
  return page.getByRole('group', { name: `第 ${line} 项` })
}

async function scanReceipt(page: Page, code: string) {
  const scan = page.getByLabel('扫描或输入编码')
  if (!await scan.isVisible()) await page.getByText('扫描入库明细', { exact: true }).click()
  await scan.fill(code)
  await scan.press('Enter')
}

const candidatesPath = /\/api\/v1\/scan\/candidates\?/

async function delayLookup(page: Page, path: string | RegExp, start: () => Promise<void>, whilePending: () => Promise<void>) {
  let release!: () => void
  const wait = new Promise<void>(resolve => { release = resolve })
  await page.route(path, async route => {
    await wait
    await route.continue()
  }, { times: 1 })
  const requested = page.waitForRequest(path)
  try {
    await Promise.all([start(), requested])
    await whilePending()
  } finally {
    release()
  }
}

async function emulateCamera(page: Page) {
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
  async function show(codes: string[]) {
    await page.evaluate(values => {
      document.documentElement.dataset.testCameraFrames = '0'
      window.dispatchEvent(new CustomEvent('test-camera-frame', { detail: values }))
    }, codes)
  }

  return {
    show,
    async frame(codes: string[]) {
      await show(codes)
      await page.waitForFunction(() => Number(document.documentElement.dataset.testCameraFrames) >= 3)
    },
    frames: () => page.evaluate(() => Number(document.documentElement.dataset.testCameraFrames)),
  }
}

const simpleItem = { name: '合成管理物品', description: '', category: null, variant: null, baseUnit: 'ea',
  isSet: false, compositionNote: null, aliases: [], conversions: [] }

async function lotReceipt(page: Page, baseURL?: string) {
  const { seed, write } = await adminFixture(page, baseURL)
  const itemId = randomUUID()
  const lots = ['A', 'B'].map(letter => ({ id: randomUUID(), code: `LOT-${letter}-${seed.tag}` }))
  await write('/items', { ...simpleItem, id: itemId, code: `LOT-ITEM-${seed.tag.toUpperCase()}`, tracking: 'lot' })
  for (const lot of lots) {
    await write('/lots', { ...lot, itemId, manufacturedOn: null, precision: 'unknown', first: null, last: null, sourceNote: null })
  }
  const line = { ...receiptLine(itemId, seed.origin), allocations: [{ lotId: lots[0]!.id, unitId: null, qty: '1' }] }
  const draft = await write<Draft>('/drafts', { id: randomUUID(), kind: 'receipt', input: { lines: [line] } })
  await page.goto(`/drafts/${draft.id}`)
  return { row: receiptRow(page, 1), first: lots[0]!, second: lots[1]!, tag: seed.tag }
}

test('catalog, quantities and barcodes through admin pages', async ({ page, baseURL }) => {
  const { seed } = await adminFixture(page, baseURL)
  const index = await page.goto('/admin')
  expect(index?.status()).toBe(200)
  expect(await index?.headerValue('cache-control')).toContain('no-store')
  expect(await index?.headerValue('vary')).toContain('X-Inertia')
  await capture(page, 'admin-index')
  await page.getByRole('link', { name: '物品目录' }).click()
  await page.getByRole('button', { name: '查看计量单位', exact: true }).click()
  const unitLookup = page.getByRole('dialog', { name: '计量单位', exact: true })
  await expect(unitLookup.getByRole('region', { name: '计量单位使用情况' })).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(unitLookup).toBeHidden()
  const maintainUnits = page.getByRole('button', { name: '维护计量单位', exact: true })
  await maintainUnits.click()
  const unitForm = page.getByRole('form', { name: '维护计量单位', exact: true })
  await expect(unitForm.getByRole('button', { name: '保存单位资料', exact: true })).toBeVisible()
  await maintainUnits.click()
  await page.getByRole('button', { name: '管理分类', exact: true }).click()
  await page.getByRole('button', { name: '新建分类', exact: true }).click()
  const category = `合成分类 ${seed.tag}`
  await page.getByLabel('名称', { exact: true }).fill(category)
  await page.getByRole('button', { name: '保存分类' }).click()
  await expect(page.getByRole('heading', { name: category, exact: true })).toBeVisible()
  await page.getByRole('button', { name: '新建物品', exact: true }).click()
  const form = page.getByRole('form', { name: '新建物品' })
  const code = `UI-${seed.tag.toUpperCase()}`
  await form.getByLabel('物品编码').fill(code)
  await form.getByLabel('物品名称').fill(simpleItem.name)
  await form.getByRole('button', { name: '选择分类 · 未分类', exact: true }).click()
  const picker = page.getByRole('dialog', { name: '选择分类', exact: true })
  await picker.getByRole('searchbox', { name: '搜索分类' }).fill(category)
  await picker.getByRole('button', { name: category, exact: true }).click()
  await form.getByLabel('基本单位').selectOption('ea')
  await form.getByRole('button', { name: '添加换算' }).click()
  await form.getByLabel('录入单位').selectOption('syn-box')
  await form.getByLabel('换算为基本单位的倍数').fill('12')
  await form.getByRole('button', { name: '创建物品' }).click()
  await expect(page).toHaveURL(/\/admin\/catalog\/items\/[a-f0-9-]+$/)
  await expect(page.getByRole('heading', { name: simpleItem.name })).toBeVisible()
  const id = page.url().split('/').at(-1)!
  expect(await wire<CatalogItem>(page.request, `/catalog/items/${id}`)).toMatchObject({
    code, categoryId: expect.any(String), conversions: [{ entryUnit: 'syn-box', factor: '12' }],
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
  await expect(page).toHaveURL(url => url.searchParams.get('q') === destinationLabel)
  expect(await wire<PlaceSummary>(page.request, `/places/${seed.destination}`)).toMatchObject({ parentId: otherTemple })
  const movedPath = `OTHER-${seed.tag}/DESTINATION`
  await page.getByLabel('库位名称或路径').fill(movedPath)
  await page.getByRole('button', { name: '搜索库位' }).click()
  await expect(page.getByRole('button', { name: new RegExp(movedPath) })).toBeVisible()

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
  await page.getByRole('button', { name: '运维命令', exact: true }).click()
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
    await expect(scoped).toHaveURL(/\/dashboard$/)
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
  const camera = await emulateCamera(page)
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
  await expect.poll(async () => (await wire<Draft>(page.request, `/drafts/${draft.id}`)).input)
    .toMatchObject(draft.input)

  let cameraRequests = 0
  page.on('request', request => {
    if (new URL(request.url()).pathname === '/api/v1/scan/candidates') cameraRequests++
  })
  await page.getByRole('button', { name: '打开相机' }).click()
  await camera.frame([`UNIT-${seed.tag}`])
  await expect(page.getByRole('button', { name: '撤销暂存' })).toBeVisible()
  await page.getByRole('button', { name: '撤销暂存' }).click()
  await page.waitForFunction(() => Number(document.documentElement.dataset.testCameraFrames) >= 6)
  expect(cameraRequests).toBe(1)
  await expect(page.getByLabel('数量', { exact: true })).toHaveCount(1)
  await camera.frame([])
  await camera.frame([`UNIT-${seed.tag}`])
  await expect(page.getByRole('button', { name: '撤销暂存' })).toBeVisible()
  expect(cameraRequests).toBe(2)
  const stagedLine = page.getByRole('group', { name: '第 2 项' })
  await stagedLine.getByLabel('数量', { exact: true }).fill('2')
  await expect(page.getByRole('button', { name: '撤销暂存' })).toHaveCount(0)
  await stagedLine.getByRole('button', { name: '移除此项' }).click()
  await page.getByRole('button', { name: '关闭相机' }).click()

  await chooseMenuOption(page, page.getByRole('button', { name: '默认目标库位' }), new RegExp(destinationLabel))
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
  await expect(page.getByRole('button', { name: '默认目标库位' })).toContainText(destinationLabel)
  await capture(page, 'receipt-generated-lot')
  await page.getByRole('button', { name: '改变此项批次日期' }).click()
  await chooseMenuOption(page, page.getByRole('button', { name: '有效期精度' }), '具体日期')
  await page.getByRole('textbox', { name: /^有效期起始日期/ }).fill('2027-01-01')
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
  await chooseMenuOption(page, page.getByRole('button', { name: '默认目标库位' }), /合成盘点库位/)
  await chooseMenuOption(page, page.getByRole('button', { name: '目标库位', exact: true }), /^使用默认目标库位 · 合成盘点库位/)
  const navigated = waitForDraftReload(page, transferId)
  await page.getByRole('button', { name: '保存草稿' }).click()
  expect((await navigated).status()).toBe(200)
  await expect(page.getByRole('button', { name: '保存草稿' })).toBeDisabled()
  expect(await wire<{ place: PlaceSummary }>(page.request, '/preferences/destinations/transfer')).toMatchObject({ place: { id: seed.countPlace } })
  expect(await wire<Draft>(page.request, `/drafts/${transferId}`)).toMatchObject({ input: { lines: [{ to: seed.countPlace }] } })
  await expect(page.locator('main')).toContainText(lampName)
  await chooseMenuOption(page, page.getByRole('button', { name: '默认目标库位' }), '无默认库位')
  await chooseMenuOption(page, page.getByRole('button', { name: '目标库位', exact: true }), new RegExp(destinationLabel))
  const overridesSaved = waitForDraftReload(page, transferId)
  await page.getByRole('button', { name: '保存草稿' }).click()
  expect((await overridesSaved).status()).toBe(200)
  await expect(page.getByRole('button', { name: '目标库位', exact: true })).toContainText(destinationLabel)
  expect(await wire(page.request, '/preferences/destinations/transfer')).toEqual({ place: null })
  expect(await wire<Draft>(page.request, `/drafts/${transferId}`)).toMatchObject({ input: { lines: [{ to: seed.destination }] } })

  await page.goto(`/counts/${workflows.count.id}`)
  await page.getByText('扫描定位盘点明细', { exact: true }).click()
  const countCode = page.getByLabel('扫描或输入编码')
  await countCode.fill(`SYN-BOWL-${seed.tag.toUpperCase()}`)
  const countConfirm = page.getByRole('button', { name: '确认盘点' })
  await delayLookup(page, candidatesPath, () => countCode.press('Enter'), async () => {
    await expect(countConfirm).toBeDisabled()
  })
  await expect(page.locator('#count-row-0')).toBeFocused()
  await expect(countConfirm).toBeEnabled()
  expect(await wire(page.request, `/counts/${workflows.count.id}`)).toEqual(workflows.count)
  await capture(page, 'count-scan-focus')
})

test('M2R-05 repeat item scans stage separate rows and undo only the latest unedited row', async ({ page, baseURL }) => {
  const { seed, draft, write } = await adminFixture(page, baseURL)
  const draftPath = `/drafts/${draft.id}`
  const stockPath = `/holdings?placeId=${seed.origin}&itemId=${seed.lamp}`
  const untouched = await wire<Draft>(page.request, draftPath)
  const originalStock = (await wire<HoldingsData>(page.request, stockPath)).rows
  const retiredCode = `RETIRED-SCAN-${seed.tag.toUpperCase()}`
  const retiredId = randomUUID()
  const retiredItem = { ...simpleItem, code: retiredCode, tracking: 'none' }
  await write('/items', { ...retiredItem, id: retiredId })
  await write(`/items/${retiredId}`, { ...retiredItem, expectedVersion: 1, retired: true }, 'PUT')

  await page.goto(draftPath)
  const undo = page.getByRole('button', { name: '撤销暂存' })
  const quantity = (line: number) => receiptRow(page, line).getByLabel('数量', { exact: true })
  const lamp = `SYN-LAMP-${seed.tag.toUpperCase()}`
  await scanReceipt(page, retiredCode)
  await expect(page.getByText('此物品不可用于入库。')).toBeVisible()
  await expect(quantity(1)).toHaveValue('2')
  await expect(receiptRow(page, 2)).toHaveCount(0)
  await expect(undo).toHaveCount(0)

  await quantity(1).fill('')
  await scanReceipt(page, lamp)
  await expect(quantity(2)).toHaveValue('1')
  await scanReceipt(page, lamp)
  await expect(quantity(3)).toHaveValue('1')
  await expect(quantity(1)).toHaveValue('')
  await expect(quantity(2)).toHaveValue('1')
  expect(await wire<Draft>(page.request, draftPath)).toEqual(untouched)

  await quantity(1).fill('5')
  await undo.click()
  await expect(receiptRow(page, 3)).toHaveCount(0)
  await expect(quantity(1)).toHaveValue('5')
  await expect(quantity(2)).toHaveValue('1')
  await expect(undo).toHaveCount(0)

  await scanReceipt(page, lamp)
  await expect(undo).toBeEnabled()
  await quantity(3).fill('2')
  await expect(undo).toHaveCount(0)
  await expect(quantity(3)).toHaveValue('2')
  await receiptRow(page, 3).getByRole('button', { name: '移除此项' }).click()

  await page.getByRole('button', { name: '添加物品' }).click()
  await scanReceipt(page, lamp)
  await expect(quantity(4)).toHaveValue('1')
  await expect(receiptRow(page, 3).getByRole('button', { name: '选择物品', exact: true })).toBeVisible()
  await undo.click()
  await expect(receiptRow(page, 4)).toHaveCount(0)
  await receiptRow(page, 3).getByRole('button', { name: '移除此项' }).click()

  const lines = [receiptLine(seed.lamp, seed.origin, '5'), receiptLine(seed.lamp, seed.origin)]
  await expect.poll(() => wire<Draft>(page.request, draftPath)).toMatchObject({ input: { lines } })
  expect((await wire<HoldingsData>(page.request, stockPath)).rows).toEqual(originalStock)
  await capture(page, 'receipt-staged-item')
  await page.getByRole('button', { name: '确认入账' }).click()
  await expect(page).toHaveURL(/\/events\/\d+\/print$/)
  expect(await wire<Draft>(page.request, draftPath)).toMatchObject({ status: 'posted', input: { lines } })
})

test('M3 receipt autosaves and reopens a saved item outside the first catalog page', async ({ page, baseURL }) => {
  const { seed, draft } = await adminFixture(page, baseURL)
  const ids = Array.from({ length: 50 }, () => randomUUID())
  const db = await connectFixtureDb()
  try {
    await db.query('BEGIN')
    await db.query(`INSERT INTO kufang.item (id,name,base_unit,tracking)
      SELECT unnest($1::uuid[]), '合成分页物品', 'ea', 'none'`, [ids])
    await db.query(`INSERT INTO kufang.item_code (code,item_id,canonical)
      SELECT $2 || position, id, true FROM unnest($1::uuid[]) WITH ORDINALITY AS items(id, position)`,
    [ids, `000-PAGE-${seed.tag.toUpperCase()}-`])
    await db.query('COMMIT')

    const draftPath = `/drafts/${draft.id}`
    const catalogResponse = page.waitForResponse(response => new URL(response.url()).pathname === draftPath
      && response.request().headers()['x-inertia-partial-data']?.split(',').includes('itemOptions'))
    await page.goto(draftPath)
    const response = await catalogResponse
    expect(response.ok()).toBe(true)
    const { props } = await response.json() as { props: { itemOptions: { id: string }[] } }
    expect(props.itemOptions).toHaveLength(50)
    expect(props.itemOptions.map(item => item.id)).not.toContain(seed.lamp)

    const quantity = receiptRow(page, 1).getByLabel('数量', { exact: true })
    await expect(quantity).toHaveValue('2')
    await quantity.fill('5')
    await expect.poll(() => wire<Draft>(page.request, draftPath)).toMatchObject({
      version: draft.version + 1,
      status: 'draft',
      input: { lines: [receiptLine(seed.lamp, seed.origin, '5')] },
    })

    await page.reload()
    await expect(receiptRow(page, 1).getByRole('button', { name: lampName, exact: true })).toBeVisible()
    await expect(quantity).toHaveValue('5')
    await capture(page, 'receipt-saved-item-outside-catalog-page')
  } finally {
    try {
      await db.query('ROLLBACK')
      await db.query('UPDATE kufang.item SET retired = true WHERE id = ANY($1::uuid[])', [ids])
    } finally {
      await db.end()
    }
  }
})

test('M2R2-01 / M2R3-01 scans inherit separate destination modes at the same place', async ({ page, baseURL }) => {
  const { seed, write } = await adminFixture(page, baseURL)
  const original = receiptLine(seed.bowl, seed.origin, '2')
  const explicit = receiptLine(seed.bowl, seed.origin)
  const draft = await write<Draft>('/drafts', { id: randomUUID(), kind: 'receipt', input: { lines: [original, explicit] } })
  await write('/preferences/destinations/receipt', { placeId: seed.origin }, 'PUT')
  const draftPath = `/drafts/${draft.id}`
  await page.goto(draftPath)
  await receiptRow(page, 1).getByRole('button', { name: '此项使用默认库位' }).click()
  const code = `SYN-LAMP-${seed.tag.toUpperCase()}`

  await scanReceipt(page, code)
  await expect(receiptRow(page, 3).getByLabel('数量', { exact: true })).toHaveValue('1')
  await receiptRow(page, 2).getByLabel('数量', { exact: true }).click()
  await scanReceipt(page, code)
  await expect(receiptRow(page, 4).getByLabel('数量', { exact: true })).toHaveValue('1')
  await expect(receiptRow(page, 3).getByLabel('数量', { exact: true })).toHaveValue('1')
  await expect(receiptRow(page, 3).getByRole('button', { name: '此项使用默认库位' })).toHaveCount(0)
  await expect(receiptRow(page, 4).getByRole('button', { name: '此项使用默认库位' })).toBeVisible()

  const saved = page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1' + draftPath
    && response.request().method() === 'PUT'
    && response.request().postDataJSON()?.input.lines[2]?.to === seed.destination)
  await chooseMenuOption(page, page.getByRole('button', { name: '默认目标库位' }), new RegExp(destinationLabel))
  await expect(receiptRow(page, 3).getByRole('button', { name: `入库库位 ${destinationLabel}`, exact: true })).toBeVisible()
  await expect(receiptRow(page, 4).getByRole('button', { name: `入库库位 ${destinationLabel}`, exact: true })).toHaveCount(0)
  expect((await saved).status()).toBe(200)
  await expect(page.getByRole('button', { name: '确认入账' })).toBeEnabled()
  await capture(page, 'scan-destination-modes')
  expect(await wire<Draft>(page.request, draftPath)).toMatchObject({ input: { lines: [
    { ...original, to: seed.destination }, explicit,
    receiptLine(seed.lamp, seed.destination), receiptLine(seed.lamp, seed.origin),
  ] } })
})

test('M2R2-02 scans leave whole and fractional box rows intact and add one base unit each', async ({ page, baseURL }) => {
  const { seed, write } = await adminFixture(page, baseURL)
  const fractionalBox = `fractional-box-${seed.tag}`
  await write('/catalog/units', { code: fractionalBox, label: `合成分装箱 ${seed.tag}`, categoryCode: 'legacy', scale: 1 })
  const db = await connectFixtureDb()
  try {
    await db.query('INSERT INTO kufang.conversion VALUES ($1,$2,10)', [seed.bowl, fractionalBox])
    await db.query("DELETE FROM kufang.capability WHERE account_id = $1 AND name = 'catalog_write'", [seed.principal.accountId])
  } finally {
    await db.end()
  }
  const box = { ...receiptLine(seed.bowl, seed.origin), entryUnit: boxUnit, allocations: [{ lotId: null, unitId: null, qty: '10' }] }
  const fractional = { ...box, to: seed.countPlace, entryUnit: fractionalBox }
  const draft = await write<Draft>('/drafts', { id: randomUUID(), kind: 'receipt', input: { lines: [box, fractional] } })
  const draftPath = `/drafts/${draft.id}`
  await page.goto(draftPath)
  const code = `SYN-BOWL-${seed.tag.toUpperCase()}`
  await scanReceipt(page, code)
  await expect(receiptRow(page, 3).getByLabel('数量', { exact: true })).toHaveValue('1')
  await receiptRow(page, 2).getByLabel('数量', { exact: true }).click()
  await scanReceipt(page, code)
  await expect(receiptRow(page, 4).getByLabel('数量', { exact: true })).toHaveValue('1')
  for (const n of [1, 2]) await expect(receiptRow(page, n).getByLabel('数量', { exact: true })).toHaveValue('1')
  const units = await wire<PageRows<CatalogUnit>>(page.request, '/catalog/units?limit=100')
  const each = units.rows.find(unit => unit.code === 'ea')
  if (!each) throw new Error('Missing fixture base unit.')
  for (const n of [3, 4]) await expect(receiptRow(page, n).getByRole('button', { name: /^录入单位/ })).toHaveText(each.label)
  await expect.poll(() => wire<Draft>(page.request, draftPath)).toMatchObject({ input: { lines: [
    box, fractional, receiptLine(seed.bowl, seed.origin), receiptLine(seed.bowl, seed.countPlace),
  ] } })
  await capture(page, 'scan-base-unit')
})

test('M2R3-02 repeated lot-item scans post one unit for each selected lot', async ({ page, baseURL }) => {
  const { seed, draft, write } = await adminFixture(page, baseURL)
  const itemId = randomUUID()
  const itemCode = `LOT-SCAN-${seed.tag.toUpperCase()}`
  await write('/items', { ...simpleItem, id: itemId, code: itemCode, tracking: 'lot' })
  const lots = [1, 2].map(n => ({ id: randomUUID(), code: `LOT-SPLIT-${seed.tag}-${n}` }))
  for (const lot of lots) {
    await write('/lots', { ...lot, itemId, manufacturedOn: null, precision: 'unknown', first: null, last: null, sourceNote: null })
  }
  const draftPath = `/drafts/${draft.id}`
  await page.goto(draftPath)
  await scanReceipt(page, itemCode)
  await expect(receiptRow(page, 2).getByText('尚未选择', { exact: true })).toBeVisible()
  await scanReceipt(page, itemCode)
  await expect(receiptRow(page, 3).getByText('尚未选择', { exact: true })).toBeVisible()
  await scanReceipt(page, lots[1]!.code)
  await expect(receiptRow(page, 3).getByText(lots[1]!.code, { exact: true })).toBeVisible()
  await expect(receiptRow(page, 2).getByText('尚未选择', { exact: true })).toBeVisible()
  await receiptRow(page, 2).getByLabel('数量', { exact: true }).click()
  const saved = page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1' + draftPath
    && response.request().method() === 'PUT')
  await scanReceipt(page, lots[0]!.code)
  await expect(receiptRow(page, 2).getByText(lots[0]!.code, { exact: true })).toBeVisible()
  for (const n of [2, 3]) {
    await expect(receiptRow(page, n).getByLabel('数量', { exact: true })).toHaveValue('1')
    await expect(receiptRow(page, n).getByLabel('分配数量（基本单位）')).toHaveValue('1')
  }
  expect((await saved).status()).toBe(200)
  await expect(page.getByRole('button', { name: '确认入账' })).toBeEnabled()
  await capture(page, 'scan-lot-split')

  const lines = [receiptLine(seed.lamp, seed.origin, '2'), ...lots.map(lot => ({
    ...receiptLine(itemId, seed.origin), allocations: [{ lotId: lot.id, unitId: null, qty: '1' }],
  }))]
  expect(await wire<Draft>(page.request, draftPath)).toMatchObject({ input: { lines } })
  const confirm = page.waitForResponse(response => new URL(response.url()).pathname === `/api/v1${draftPath}/confirm`)
  await page.getByRole('button', { name: '确认入账' }).click()
  expect((await confirm).status()).toBe(201)
  await expect(page).toHaveURL(/\/events\/\d+\/print$/)
  const holdings = await wire<HoldingsData>(page.request, `/holdings?placeId=${seed.origin}&itemId=${itemId}`)
  expect(holdings.rows).toHaveLength(2)
  expect(holdings.rows).toEqual(expect.arrayContaining(lots.map(({ id }) => expect.objectContaining({ lotId: id, qty: '1' }))))
})

test('M2R3-03 a lot scan after an item scan targets the newly staged row', async ({ page, baseURL }) => {
  const { seed, write } = await adminFixture(page, baseURL)
  const itemId = randomUUID()
  const itemCode = `LOT-FOCUS-${seed.tag.toUpperCase()}`
  const lot = { id: randomUUID(), code: `LOT-FOCUS-BATCH-${seed.tag}` }
  await write('/items', { ...simpleItem, id: itemId, code: itemCode, tracking: 'lot' })
  await write('/lots', { ...lot, itemId, manufacturedOn: null, precision: 'unknown', first: null, last: null, sourceNote: null })
  const original = { ...receiptLine(itemId, seed.origin), allocations: [{ lotId: lot.id, unitId: null, qty: '1' }] }
  const draft = await write<Draft>('/drafts', { id: randomUUID(), kind: 'receipt', input: { lines: [
    original, receiptLine(seed.bowl, seed.origin),
  ] } })
  await page.goto(`/drafts/${draft.id}`)
  await receiptRow(page, 2).getByLabel('数量', { exact: true }).click()
  await scanReceipt(page, itemCode)
  await expect(page.getByText('已暂存一件。请保存草稿。')).toBeVisible()
  await scanReceipt(page, lot.code)
  await expect(receiptRow(page, 3).getByText(lot.code, { exact: true })).toBeVisible()
  await expect(receiptRow(page, 1).getByLabel('分配数量（基本单位）')).toHaveValue('1')
  await capture(page, 'scan-lot-active-row')
})

test('M2R2-03 / M2R3-05 choosing the same lot merges allocations with trailing fractional zeros', async ({ page, baseURL }) => {
  const { seed, write } = await adminFixture(page, baseURL)
  const itemId = randomUUID()
  const lotId = randomUUID()
  const lotCode = `LOT-MERGE-${seed.tag}`
  await write('/items', { ...simpleItem, id: itemId, code: `LOT-ITEM-${seed.tag.toUpperCase()}`, tracking: 'lot' })
  await write('/lots', { id: lotId, itemId, code: lotCode, manufacturedOn: null, precision: 'unknown', first: null, last: null, sourceNote: null })
  const line = { ...receiptLine(itemId, seed.origin), allocations: [{ lotId, unitId: null, qty: '1' }] }
  const draft = await write<Draft>('/drafts', { id: randomUUID(), kind: 'receipt', input: { lines: [line] } })
  const draftPath = `/drafts/${draft.id}`
  await page.goto(draftPath)
  await page.getByText('扫描入库明细', { exact: true }).click()
  const row = receiptRow(page, 1)
  await row.getByLabel('数量', { exact: true }).fill('2')
  await row.getByRole('button', { name: '添加分配' }).click()
  const allocations = row.getByLabel('分配数量（基本单位）')
  await row.getByRole('button', { name: '查找已有批次' }).nth(1).click()
  const lookup = row.getByLabel('名称、路径或编码')
  await allocations.nth(1).fill('1.0000001')
  await lookup.fill(lotCode)
  await lookup.press('Enter')
  await row.getByRole('button', { name: new RegExp(lotCode) }).click()
  await expect(page.getByText('无法合并批次，请检查分配数量。')).toBeVisible()
  await expect(allocations).toHaveCount(2)
  await allocations.nth(1).fill('1.0000000')
  await lookup.fill(lotCode)
  await lookup.press('Enter')
  const saved = page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1' + draftPath
    && response.request().method() === 'PUT'
    && response.request().postDataJSON()?.input.lines[0]?.allocations.length === 1)
  await row.getByRole('button', { name: new RegExp(lotCode) }).click()
  await expect(allocations).toHaveCount(1)
  await expect(allocations).toHaveValue('2')
  expect((await saved).status()).toBe(200)
  await expect(page.getByRole('button', { name: '确认入账' })).toBeEnabled()
  await capture(page, 'manual-merged-lot')

  const confirm = page.waitForResponse(response => new URL(response.url()).pathname === `/api/v1${draftPath}/confirm`)
  await page.getByRole('button', { name: '确认入账' }).click()
  expect((await confirm).status()).toBe(201)
  await expect(page).toHaveURL(/\/events\/\d+\/print$/)
  expect(await wire<Draft>(page.request, draftPath)).toMatchObject({ status: 'posted', input: { lines: [
    { ...line, qty: '2', allocations: [{ lotId, unitId: null, qty: '2' }] },
  ] } })
})

for (const change of ['focus', 'mode', 'destination', 'removal'] as const) {
  test(`M2R3-04 delayed scan after ${change} uses the original row only if its destination is unchanged`, async ({ page, baseURL, isMobile }) => {
    const { seed, write } = await adminFixture(page, baseURL)
    const draft = await write<Draft>('/drafts', { id: randomUUID(), kind: 'receipt',
      input: { lines: [receiptLine(seed.bowl, seed.origin), receiptLine(seed.bowl, seed.destination)] } })
    await write('/preferences/destinations/receipt', { placeId: seed.origin }, 'PUT')
    const draftPath = `/drafts/${draft.id}`
    await page.goto(draftPath)
    const first = receiptRow(page, 1)
    const useDefault = first.getByRole('button', { name: '此项使用默认库位' })
    if (change === 'destination') await useDefault.click()
    else await first.getByLabel('数量', { exact: true }).click()
    const candidates = /\/api\/v1\/scan\/candidates\?/
    let release!: () => void
    const wait = new Promise<void>(resolve => { release = resolve })
    await page.route(candidates, async route => {
      await wait
      await route.continue()
    }, { times: 1 })
    const requested = page.waitForRequest(candidates)
    const scanButton = page.getByRole('button', { name: '解析编码', exact: true })
    const scanPanel = page.locator('[aria-busy]').filter({ has: scanButton })
    try {
      await scanReceipt(page, `SYN-LAMP-${seed.tag.toUpperCase()}`)
      await requested
      await expect(scanPanel).toHaveAttribute('aria-busy', 'true')
      await expect(scanButton).toHaveAttribute('disabled', '')
      if (change === 'focus') await receiptRow(page, 2).getByLabel('数量', { exact: true }).click()
      if (change === 'mode') await useDefault.click()
      if (change === 'destination') {
        const common = page.getByRole('button', { name: '默认目标库位' })
        await chooseMenuOption(page, common, /合成盘点库位/)
        await chooseMenuOption(page, common, /合成起始库位/)
      }
      if (change === 'removal') await first.getByRole('button', { name: '移除此项' }).click()
    } finally {
      release()
    }
    if (change === 'focus') {
      await expect(receiptRow(page, 3).getByLabel('数量', { exact: true })).toHaveValue('1')
      await expect(scanPanel).toHaveAttribute('aria-busy', 'false')
      const reload = waitForDraftReload(page, draft.id)
      await page.getByRole('button', { name: '保存草稿' }).click()
      expect((await reload).status()).toBe(200)
      expect(await wire<Draft>(page.request, draftPath)).toMatchObject({ input: { lines: [
        receiptLine(seed.bowl, seed.origin), receiptLine(seed.bowl, seed.destination), receiptLine(seed.lamp, seed.origin),
      ] } })
    } else {
      await expect(page.getByText('扫描时的明细已移除或库位已变更，请重新扫描。')).toBeVisible()
      await expect(page.getByLabel('数量', { exact: true })).toHaveCount(change === 'removal' ? 1 : 2)
      await expect(page.getByRole('button', { name: '撤销暂存' })).toHaveCount(0)
      await expect(scanPanel).toHaveAttribute('aria-busy', 'false')
    }
    if (change === 'removal') {
      await expect(scanButton).toBeEnabled()
      if (!isMobile) {
        await scanButton.hover()
        await expect(scanButton).toHaveCSS('background-color', 'rgb(31, 83, 63)')
      }
    }
    await capture(page, `scan-pending-${change}`)
  })
}

test('M2R4-01 scanning a lot already on the line leaves the blank allocation unchanged', async ({ page, baseURL }) => {
  const { row, first } = await lotReceipt(page, baseURL)
  await row.getByLabel('数量', { exact: true }).fill('2')
  await row.getByRole('button', { name: '添加分配' }).click()
  await delayLookup(page, candidatesPath, () => scanReceipt(page, first.code), async () => {
    await expect(row.getByText('尚未选择', { exact: true })).toBeVisible()
  })
  await expect(page.getByText('此批次已在此项明细中。')).toBeVisible()
  await expect(row.getByText(first.code, { exact: true })).toHaveCount(1)
  await expect(row.getByText('尚未选择', { exact: true })).toHaveCount(1)
  const amounts = row.getByLabel('分配数量（基本单位）')
  await expect(amounts.nth(0)).toHaveValue('1')
  await expect(amounts.nth(1)).toHaveValue('1')
  await capture(page, 'scan-duplicate-lot')
})

test('M2R4-02 removing the allocation under lookup leaves the following allocation unchanged', async ({ page, baseURL }) => {
  const { row, first, second } = await lotReceipt(page, baseURL)
  await page.getByText('扫描入库明细', { exact: true }).click()
  const add = row.getByRole('button', { name: '添加分配' })
  await add.click()
  await add.click()
  const amounts = row.getByLabel('分配数量（基本单位）')
  await amounts.nth(2).fill('3')
  await row.getByRole('button', { name: '查找已有批次' }).nth(1).click()
  const search = row.getByLabel('名称、路径或编码')
  await search.fill(second.code)
  await delayLookup(page, /\/api\/v1\/lots\?/, () => row.getByRole('button', { name: '搜索', exact: true }).click(), async () => {
    await row.getByRole('button', { name: '移除此分配' }).nth(1).click()
  })
  await expect(page.getByText('扫描时的明细或分配已变更，请重新查找。')).toBeVisible()
  await expect(row.getByLabel('查找结果')).toHaveCount(0)
  await expect(row.getByText(second.code, { exact: true })).toHaveCount(0)
  await expect(row.getByText(first.code, { exact: true })).toHaveCount(1)
  await expect(row.getByText('尚未选择', { exact: true })).toHaveCount(1)
  await expect(amounts.nth(1)).toHaveValue('3')
  await capture(page, 'scan-removed-allocation')
})

test('M2R4-02 a top-level lot scan is discarded after editing its bound allocation', async ({ page, baseURL }) => {
  const { row, second } = await lotReceipt(page, baseURL)
  const add = row.getByRole('button', { name: '添加分配' })
  await add.click()
  await add.click()
  const amounts = row.getByLabel('分配数量（基本单位）')
  await delayLookup(page, candidatesPath, () => scanReceipt(page, second.code), async () => {
    await amounts.nth(1).fill('2')
  })
  await expect(page.getByText('扫描时的明细或分配已变更，请重新查找。')).toBeVisible()
  await expect(row.getByText(second.code, { exact: true })).toHaveCount(0)
  await expect(row.getByText('尚未选择', { exact: true })).toHaveCount(2)
  await expect(amounts.nth(1)).toHaveValue('2')
  await expect(amounts.nth(2)).toHaveValue('1')
  await capture(page, 'scan-edited-allocation')
})

test('M2R4-03 scanning after undo inherits the source row destination', async ({ page, baseURL }) => {
  const { seed, write } = await adminFixture(page, baseURL)
  const lines = [receiptLine(seed.bowl, seed.origin), receiptLine(seed.bowl, seed.destination)]
  const draft = await write<Draft>('/drafts', { id: randomUUID(), kind: 'receipt', input: { lines } })
  const draftPath = `/drafts/${draft.id}`
  await page.goto(draftPath)
  await receiptRow(page, 2).getByLabel('数量', { exact: true }).click()
  const code = `SYN-LAMP-${seed.tag.toUpperCase()}`
  await scanReceipt(page, code)
  await expect(receiptRow(page, 3).getByRole('button', { name: `入库库位 ${destinationLabel}`, exact: true })).toBeVisible()
  await page.getByRole('button', { name: '撤销暂存' }).click()
  await delayLookup(page, candidatesPath, () => scanReceipt(page, code), async () => {
    await expect(receiptRow(page, 3)).toHaveCount(0)
  })
  await expect(receiptRow(page, 3).getByRole('button', { name: `入库库位 ${destinationLabel}`, exact: true })).toBeVisible()
  await expect.poll(() => wire<Draft>(page.request, draftPath)).toMatchObject({
    input: { lines: [...lines, receiptLine(seed.lamp, seed.destination)] },
  })
  await capture(page, 'scan-destination-after-undo')
  expect((await page.reload())?.status()).toBe(200)

  await receiptRow(page, 2).getByLabel('数量', { exact: true }).click()
  await scanReceipt(page, code)
  await expect(receiptRow(page, 4)).toBeVisible()
  await receiptRow(page, 2).getByRole('button', { name: '移除此项' }).click()
  await receiptRow(page, 3).getByLabel('数量', { exact: true }).click()
  await page.getByRole('button', { name: '撤销暂存' }).click()
  await scanReceipt(page, code)
  await expect(page.getByText('请先选择要扫描的明细。')).toBeVisible()
  await expect(receiptRow(page, 3)).toHaveCount(0)
  await receiptRow(page, 1).getByLabel('数量', { exact: true }).click()
  await scanReceipt(page, code)
  await expect(receiptRow(page, 3)).toBeVisible()
})

test('M2R4-04 a pending scan blocks save and confirm until the result can be included', async ({ page, baseURL }) => {
  const { seed, write } = await adminFixture(page, baseURL)
  const lines = [receiptLine(seed.bowl, seed.origin), receiptLine(seed.bowl, seed.destination)]
  const draft = await write<Draft>('/drafts', { id: randomUUID(), kind: 'receipt', input: { lines } })
  const draftPath = `/drafts/${draft.id}`
  await page.goto(draftPath)
  const save = page.getByRole('button', { name: '保存草稿' })
  const confirm = page.getByRole('button', { name: '确认入账' })
  await expect(confirm).toBeEnabled()
  const scan = () => scanReceipt(page, `SYN-LAMP-${seed.tag.toUpperCase()}`)
  const itemPath = new RegExp(`/api/v1/items/${seed.lamp}$`)
  const saved = page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1' + draftPath
    && response.request().method() === 'PUT')
  await delayLookup(page, itemPath, () => delayLookup(page, candidatesPath, scan, async () => {
    await expect(confirm).toBeDisabled({ timeout: 1500 })
    await receiptRow(page, 2).getByLabel('数量', { exact: true }).fill('2')
    await expect(save).toBeDisabled()
    await capture(page, 'scan-pending-draft-actions')
  }), async () => {
    await expect(save).toBeDisabled()
    await expect(confirm).toBeDisabled()
  })
  await expect(receiptRow(page, 3)).toBeVisible()
  expect((await saved).status()).toBe(200)
  await expect(confirm).toBeEnabled()
  expect(await wire<Draft>(page.request, draftPath)).toMatchObject({ input: { lines: [
    lines[0], receiptLine(seed.bowl, seed.destination, '2'), receiptLine(seed.lamp, seed.origin),
  ] } })
  await delayLookup(page, candidatesPath, scan, async () => {
    await expect(confirm).toBeDisabled()
    await page.getByRole('button', { name: '取消查找' }).click()
    await expect(page.getByText('已取消查找。')).toBeVisible()
    await expect(confirm).toBeEnabled()
  })
  await expect(receiptRow(page, 4)).toHaveCount(0)
})

for (const result of ['rejected', 'successful'] as const) {
  test(`M2R2-04 ${result} receipt saves handle scan undo correctly`, async ({ page, baseURL }) => {
    const { seed, draft, write } = await adminFixture(page, baseURL)
    const draftPath = `/drafts/${draft.id}`
    const savePath = `/api/v1${draftPath}`
    await page.goto(draftPath)
    if (result === 'rejected') {
      await write(draftPath, { expectedVersion: draft.version, input: { ...draft.input, note: '合成并发更新' } }, 'PUT')
    }
    await scanReceipt(page, `SYN-LAMP-${seed.tag.toUpperCase()}`)
    const quantity = receiptRow(page, 2).getByLabel('数量', { exact: true })
    const undo = page.getByRole('button', { name: '撤销暂存' })
    await expect(quantity).toHaveValue('1')
    await expect(undo).toBeEnabled()

    let release!: () => void
    const wait = new Promise<void>(resolve => { release = resolve })
    await page.route(savePath, async route => {
      await wait
      await route.continue()
    }, { times: 1 })
    const request = page.waitForRequest(req => new URL(req.url()).pathname === savePath && req.method() === 'PUT')
    const response = page.waitForResponse(res => new URL(res.url()).pathname === savePath && res.request().method() === 'PUT', { timeout: 20_000 })
    try {
      await page.getByRole('button', { name: '保存草稿' }).click()
      await request
      await expect(undo).toBeVisible()
      await expect(undo).toBeDisabled()
    } finally {
      release()
    }
    const saved = await response
    if (result === 'rejected') {
      expect(saved.status()).toBe(409)
      expect(await saved.json()).toEqual({ error: { code: 'STALE_VERSION', field: null } })
      await expect(page.getByRole('alert')).toHaveText('记录已有变更，请重新加载后查看。')
      await expect(undo).toBeEnabled()
      await capture(page, 'scan-undo-after-stale-save')
      await undo.click()
      await expect(receiptRow(page, 2)).toHaveCount(0)
      await expect(receiptRow(page, 1).getByLabel('数量', { exact: true })).toHaveValue('2')
      await expect(undo).toHaveCount(0)
    } else {
      expect(saved.status()).toBe(200)
      await expect(page.getByRole('button', { name: '确认入账' })).toBeEnabled()
      await expect(quantity).toHaveValue('1')
      await page.getByText('扫描入库明细', { exact: true }).click()
      await expect(undo).toHaveCount(0)
      expect(await wire<Draft>(page.request, draftPath)).toMatchObject({ input: { lines: [receiptLine(seed.lamp, seed.origin, '2'), receiptLine(seed.lamp, seed.origin)] } })
      await capture(page, 'scan-undo-after-successful-save')
    }
  })
}

test('M2R2-05 serial scans follow the source destination mode through save and reopen', async ({ page, baseURL }) => {
  const { seed, write } = await adminFixture(page, baseURL)
  const itemId = randomUUID()
  await write('/items', { ...simpleItem, id: itemId, code: `SERIAL-ITEM-${seed.tag.toUpperCase()}`, tracking: 'serial' })
  const defaultId = randomUUID()
  const explicitId = randomUUID()
  const defaultTag = `UNIT-DEFAULT-${seed.tag}`
  const explicitTag = `UNIT-OVERRIDE-${seed.tag}`
  await write('/units/tracked', { id: defaultId, itemId, assetTag: defaultTag, manufacturerSerial: null })
  await write('/units/tracked', { id: explicitId, itemId, assetTag: explicitTag, manufacturerSerial: null })
  const line = receiptLine(seed.lamp, seed.origin)
  const override = receiptLine(seed.bowl, seed.countPlace)
  const draft = await write<Draft>('/drafts', { id: randomUUID(), kind: 'receipt', input: { lines: [line, override] } })
  await write('/preferences/destinations/receipt', { placeId: seed.origin }, 'PUT')

  const draftPath = `/drafts/${draft.id}`
  await page.goto(draftPath)
  await receiptRow(page, 1).getByRole('button', { name: '此项使用默认库位' }).click()
  await scanReceipt(page, defaultTag)
  await expect(receiptRow(page, 3).getByText(defaultTag, { exact: true })).toBeVisible()
  await receiptRow(page, 2).getByLabel('数量', { exact: true }).click()
  await scanReceipt(page, explicitTag)
  await expect(receiptRow(page, 4).getByText(explicitTag, { exact: true })).toBeVisible()
  const common = page.getByRole('button', { name: '默认目标库位' })
  await chooseMenuOption(page, common, new RegExp(destinationLabel))
  const reload = waitForDraftReload(page, draft.id)
  await page.getByRole('button', { name: '保存草稿' }).click()
  expect((await reload).status()).toBe(200)
  const lines = [
    { ...line, to: seed.destination }, override,
    { ...receiptLine(itemId, seed.destination), allocations: [{ lotId: null, unitId: defaultId, qty: '1' }] },
    { ...receiptLine(itemId, seed.countPlace), allocations: [{ lotId: null, unitId: explicitId, qty: '1' }] },
  ]
  expect(await wire<Draft>(page.request, draftPath)).toMatchObject({ input: { lines } })

  await chooseMenuOption(page, common, /合成起始库位/)
  await expect(receiptRow(page, 3).getByRole('button', { name: `入库库位 ${destinationLabel}`, exact: true })).toBeVisible()
  await capture(page, 'scan-serial-destination-on-reopen')
  const reopened = waitForDraftReload(page, draft.id)
  await page.getByRole('button', { name: '保存草稿' }).click()
  expect((await reopened).status()).toBe(200)
  expect(await wire<Draft>(page.request, draftPath)).toMatchObject({ input: { lines } })

  await page.goto(`/items/${itemId}`)
  const tracked = page.getByRole('link', { name: defaultTag, exact: true })
  await expect(tracked).toHaveAttribute('href', `/units/tracked/${defaultId}`)
  await tracked.click()
  await expect(page.getByRole('heading', { name: `序列号 ${defaultTag}` })).toBeVisible()
  await expect(page.getByText('未入库', { exact: true })).toBeVisible()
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
    const common = page.getByRole('button', { name: '默认目标库位' })
    const save = page.getByRole('button', { name: '保存草稿' })
    const transferTarget = page.getByRole('button', { name: '目标库位', exact: true }).first()
    const receiptRow = page.getByRole('group', { name: '第 1 项' })
    const receiptTarget = receiptRow.getByRole('button', { name: `入库库位 ${destinationLabel}`, exact: true })
    await expect(common).toContainText(destinationLabel)
    await chooseMenuOption(page, common, /合成盘点库位/)
    if (kind === 'transfer') await expect(transferTarget).toContainText(destinationLabel)
    else await expect(receiptTarget).toBeVisible()
    await capture(page, `${kind}-reopened-destinations`)
    const saved = waitForDraftReload(page, draft.id)
    await save.click()
    expect((await saved).status()).toBe(200)
    await expect(common).toContainText('合成盘点库位')
    expect(await wire<Draft>(page.request, `/drafts/${draft.id}`)).toMatchObject({
      input: { lines: [{ to: seed.destination }, { to: seed.countPlace }] },
    })

    if (kind === 'transfer') await chooseMenuOption(page, transferTarget, /^使用默认目标库位 · 合成盘点库位/)
    else {
      await page.getByRole('button', { name: '添加物品' }).click()
      const added = page.getByRole('group', { name: '第 3 项' })
      await expect(added.getByRole('button', { name: '入库库位 合成盘点库位', exact: true })).toBeVisible()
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

test('M2R5-01 a delayed item creation leaves the intervening lot scan intact', async ({ page, baseURL }) => {
  const camera = await emulateCamera(page)
  const { row, second, tag } = await lotReceipt(page, baseURL)
  await row.getByRole('button', { name: '添加分配' }).click()
  await page.getByRole('button', { name: '在入库草稿中创建物品' }).click()
  const form = page.getByRole('form', { name: '新建物品' })
  const name = '合成待选物品'
  const code = `UI-LATE-${tag.toUpperCase()}`
  await form.getByLabel('物品名称').fill(name)
  await form.getByLabel('物品编码').fill(code)
  await form.getByLabel('基本单位').selectOption('ea')
  await page.getByText('扫描入库明细', { exact: true }).click()
  await page.getByRole('button', { name: '打开相机' }).click()

  await delayLookup(page, /\/api\/v1\/items$/, () => form.getByRole('button', { name: '创建物品' }).click(), async () => {
    await camera.frame([second.code])
    await expect(row.getByText(second.code, { exact: true })).toBeVisible()
  })
  await expect(form).toHaveCount(0)
  await expect(row.getByText(second.code, { exact: true })).toBeVisible()
  await expect(page.getByText('物品已创建，但原明细已变更或移除，请手动选择新物品。')).toBeVisible()
  await row.getByRole('button', { name: '合成管理物品', exact: true }).click()
  const picker = page.getByRole('dialog', { name: '选择入库物品' })
  await picker.getByRole('textbox', { name: '按名称或编码搜索物品' }).fill(code)
  const option = picker.getByRole('list', { name: '物品搜索结果' }).getByRole('button').filter({ hasText: `${name} · ${code} · 合成起始库位` })
  await expect(option).toBeVisible()
  await capture(page, 'receipt-created-item-needs-selection')
  await option.click()
  await expect(row.getByRole('button', { name, exact: true })).toBeVisible()
})

test('M2R5-02 collapsing receipt and count scan panels stops the camera and cancels lookups', async ({ page, baseURL }) => {
  const camera = await emulateCamera(page)
  const { seed, draft, workflows } = await adminFixture(page, baseURL, true)
  if (!workflows) throw new Error('Count fixture missing.')
  const code = `SYN-BOWL-${seed.tag.toUpperCase()}`

  for (const view of [
    { path: `/drafts/${draft.id}`, summary: '扫描入库明细', confirm: '确认入账' },
    { path: `/counts/${workflows.count.id}`, summary: '扫描定位盘点明细', confirm: '确认盘点' },
  ]) {
    await page.goto(view.path)
    const summary = page.getByText(view.summary, { exact: true })
    const confirm = page.getByRole('button', { name: view.confirm })
    await summary.click()
    await page.getByRole('button', { name: '打开相机' }).click()
    await delayLookup(page, candidatesPath, () => camera.frame([code]), async () => {
      await expect(confirm).toBeDisabled()
      await summary.click()
      await expect(page.getByText('已取消查找。')).toBeVisible()
      await expect(confirm).toBeEnabled()
    })
    await camera.show([`SYN-LAMP-${seed.tag.toUpperCase()}`])
    await page.waitForTimeout(350)
    expect(await camera.frames()).toBe(0)
    await expect(receiptRow(page, 2)).toHaveCount(0)
    if (view.path.startsWith('/counts/')) await expect(page.locator('#count-row-0')).not.toBeFocused()
    await camera.show([])
    await summary.click()
    await expect(page.getByRole('button', { name: '打开相机' })).toBeVisible()
    await capture(page, view.path.startsWith('/counts/') ? 'count-camera-collapsed' : 'receipt-camera-collapsed')
    await page.getByRole('button', { name: '打开相机' }).click()
    await camera.frame([code])
    if (view.path.startsWith('/counts/')) await expect(page.locator('#count-row-0')).toBeFocused()
    else await expect(receiptRow(page, 2).getByRole('button', { name: bowlName, exact: true })).toBeVisible()
  }
})

test('M2R5-03 an exact camera lookup only merges a duplicate lot after explicit selection', async ({ page, baseURL }) => {
  const camera = await emulateCamera(page)
  const { row, first } = await lotReceipt(page, baseURL)
  await row.getByRole('button', { name: '添加分配' }).click()
  await row.getByRole('button', { name: '查找已有批次' }).nth(1).click()
  await row.getByRole('button', { name: '打开相机' }).click()
  const amounts = row.getByLabel('分配数量（基本单位）')
  await delayLookup(page, candidatesPath, () => camera.frame([first.code]), async () => {
    await expect(amounts).toHaveCount(2)
  })
  const match = row.getByLabel('查找结果').getByRole('button', { name: new RegExp(first.code) })
  await expect(match).toBeVisible()
  await expect(amounts.nth(0)).toHaveValue('1')
  await expect(amounts.nth(1)).toHaveValue('1')
  await capture(page, 'receipt-duplicate-lot-needs-selection')
  await match.click()
  await expect(amounts).toHaveCount(1)
  await expect(amounts).toHaveValue('2')
})

test('M2R5-04 the camera reports a code that leaves while busy and accepts one that stays', async ({ page, baseURL }) => {
  const camera = await emulateCamera(page)
  const { seed, draft } = await adminFixture(page, baseURL)
  await page.goto(`/drafts/${draft.id}`)
  await page.getByText('扫描入库明细', { exact: true }).click()
  await page.getByRole('button', { name: '打开相机' }).click()
  const lamp = `SYN-LAMP-${seed.tag.toUpperCase()}`
  const bowl = `SYN-BOWL-${seed.tag.toUpperCase()}`

  await delayLookup(page, candidatesPath, () => scanReceipt(page, lamp), async () => {
    await camera.frame([bowl])
    await camera.frame([])
    await expect(page.getByText('编码在完成前离开取景框，请重新扫描。')).toBeVisible()
    await expect(receiptRow(page, 2)).toHaveCount(0)
    await capture(page, 'receipt-camera-rescan')
    await camera.frame([bowl])
  })
  await expect(receiptRow(page, 2).getByRole('button', { name: lampName, exact: true })).toBeVisible()
  await expect(receiptRow(page, 3).getByRole('button', { name: bowlName, exact: true })).toBeVisible()
  await expect(page.getByText('编码在完成前离开取景框，请重新扫描。')).toHaveCount(0)
  await camera.frame([bowl])
  await expect(receiptRow(page, 4)).toHaveCount(0)
})

test('M2R5-05 switching allocation pickers reports the cancelled lookup', async ({ page, baseURL }) => {
  const camera = await emulateCamera(page)
  const { row, second } = await lotReceipt(page, baseURL)
  await row.getByRole('button', { name: '添加分配' }).click()
  const pickers = row.getByRole('button', { name: '查找已有批次' })
  await pickers.nth(1).click()
  await row.getByRole('button', { name: '打开相机' }).click()
  await delayLookup(page, candidatesPath, () => camera.frame([second.code]), async () => {
    await pickers.nth(0).click()
    await expect(page.getByText('已取消查找。')).toBeVisible()
    await expect(row.getByText('尚未选择', { exact: true })).toBeVisible()
    await expect(page.getByRole('button', { name: '取消查找' })).toHaveCount(0)
  })
  await expect(row.getByText(second.code, { exact: true })).toHaveCount(0)
  await capture(page, 'receipt-picker-cancelled')
})

test('M2R5-06 the receipt editor stays locked between successful save and document reload', async ({ page, baseURL }) => {
  await emulateCamera(page)
  await page.addInitScript(() => {
    // Record the departing document before the app conceals it on pagehide.
    window.addEventListener('pagehide', () => {
      const controls = [...document.querySelectorAll('[data-test-reload-lock]')]
      if (controls.length) {
        sessionStorage.setItem('test-reload-lock', JSON.stringify({
          disabled: controls.map(control => control.matches(':disabled')),
          frames: Number(document.documentElement.dataset.testCameraFrames),
        }))
      }
    }, { capture: true })
  })
  const { seed, draft } = await adminFixture(page, baseURL)
  const path = `/drafts/${draft.id}`
  await page.goto(path)
  await page.getByText('扫描入库明细', { exact: true }).click()
  await page.getByRole('button', { name: '打开相机' }).click()
  const qty = receiptRow(page, 1).getByLabel('数量', { exact: true })
  const code = page.getByLabel('扫描或输入编码')
  const confirm = page.getByRole('button', { name: '确认入账' })
  await Promise.all([qty, code, confirm].map(control => control.evaluate(element => {
    element.setAttribute('data-test-reload-lock', '')
  })))
  await page.evaluate(({ savePath, code }) => {
    const fetchRequest = window.fetch.bind(window)
    window.fetch = async (input, init) => {
      const response = await fetchRequest(input, init)
      if (input === savePath && init?.method === 'PUT' && response.ok) {
        window.setTimeout(() => {
          document.documentElement.dataset.testCameraFrames = '0'
          window.dispatchEvent(new CustomEvent('test-camera-frame', { detail: [code] }))
        }, 30)
      }
      return response
    }
  }, { savePath: `/api/v1${path}`, code: `SYN-BOWL-${seed.tag.toUpperCase()}` })

  let reloaded: ReturnType<typeof waitForDraftReload> | undefined
  const documentPath = new RegExp(`^https?://[^/]+${path}$`)
  await delayLookup(page, documentPath, async () => {
    await qty.fill('3')
    await page.getByRole('button', { name: '保存草稿' }).click()
  }, async () => {
    await page.waitForTimeout(500)
    reloaded = waitForDraftReload(page, draft.id)
  })
  expect((await reloaded)?.status()).toBe(200)
  await expect(qty).toBeEnabled()
  const departing = await page.evaluate(() => JSON.parse(sessionStorage.getItem('test-reload-lock') ?? 'null') as unknown)
  expect(departing).toEqual({ disabled: [true, true, true], frames: 0 })
  await expect(qty).toHaveValue('3')
  await expect(receiptRow(page, 2)).toHaveCount(0)
  await capture(page, 'receipt-reloaded')
})
