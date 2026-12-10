import { readFile } from 'node:fs/promises'
import AxeBuilder from '@axe-core/playwright'
import { expect, type Page } from '@playwright/test'
import { test } from './worker-fixture.ts'
import type { ApprovalDraftReview, Draft, LoginResult } from '../../resources/js/wire.ts'
import { chooseMenuOption, connectFixtureDb, fixtureOrigin, openEditorDisclosure, runFixtureWorker, seedScenario, showSupplementaryRecords, synthetic, wire } from './fixtures.ts'

test.skip(synthetic, 'M3 draft and history verification uses the native app.')

async function login(page: Page, actor: { login: string; password: string }) {
  await page.goto('/login')
  await page.getByLabel('账号').fill(actor.login)
  await page.getByLabel('密码').fill(actor.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/dashboard$/)
  return page.evaluate(() => JSON.parse(sessionStorage.getItem('kufang.csrf') ?? 'null') as LoginResult)
}

async function capture(page: Page, name: string) {
  const results = await new AxeBuilder({ page }).analyze()
  expect(results.violations.filter(rule => rule.impact === 'serious' || rule.impact === 'critical')).toEqual([])
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  await page.screenshot({ path: test.info().outputPath(`${name}.png`), fullPage: true })
}

function hold() {
  let release!: () => void
  const until = new Promise<void>(resolve => { release = resolve })
  return { until, release }
}

test('valid edits autosave across devices and a stale editor offers explicit recovery', async ({ page, browser, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed, draft } = await seedScenario(origin, false)
  await login(page, seed.principal)
  const other = await browser.newContext({ baseURL: origin })
  try {
    const otherPage = await other.newPage()
    await login(otherPage, seed.principal)
    const path = `/drafts/${draft.id}`
    await Promise.all([page.goto(path), otherPage.goto(path)])
    await Promise.all([showSupplementaryRecords(page), showSupplementaryRecords(otherPage)])
    await page.getByLabel('备注', { exact: true }).fill('同一账号的另一部设备可以看见此版本')
    await expect.poll(async () => (await wire<Draft>(otherPage.request, path)).version).toBe(2)
    await expect(page.getByRole('button', { name: /^补充记录/ })).toHaveAttribute('aria-expanded', 'true')
    await otherPage.getByLabel('备注', { exact: true }).fill('第二部设备上保留的输入')
    await expect(otherPage.getByRole('region', { name: '草稿恢复' })).toContainText('当前保存版本为 2')
    await expect(otherPage.getByRole('button', { name: '确认入账' })).toHaveCount(0)
    await otherPage.getByRole('button', { name: '取回本机输入' }).click()
    await showSupplementaryRecords(otherPage)
    await expect(otherPage.getByLabel('备注', { exact: true })).toHaveValue('第二部设备上保留的输入')
    expect((await wire<Draft>(page.request, path)).version).toBe(2)
    await capture(otherPage, 'draft-recovery')
  } finally {
    await other.close()
  }
})

test('a lost save acknowledgement retries the same payload and idempotency key', async ({ page, baseURL }) => {
  const { seed, draft } = await seedScenario(fixtureOrigin(baseURL), false)
  await login(page, seed.principal)
  const path = `/drafts/${draft.id}`
  await page.goto(path)
  const requests: { key: string | undefined; body: string | null }[] = []
  await page.route(`**/api/v1${path}`, async route => {
    if (route.request().method() !== 'PUT') return route.continue()
    requests.push({ key: route.request().headers()['idempotency-key'], body: route.request().postData() })
    if (requests.length === 1) {
      const completed = await route.fetch()
      expect(completed.status()).toBe(200)
      await route.abort()
    } else await route.continue()
  })
  await showSupplementaryRecords(page)
  await page.getByLabel('备注', { exact: true }).fill('需要确认的保存')
  await expect(page.getByRole('button', { name: '重试保存' })).toBeVisible()
  await page.getByRole('button', { name: '重试保存' }).click()
  await expect.poll(() => requests.length).toBe(2)
  expect(requests[0]).toEqual(requests[1])
  expect((await wire<Draft>(page.request, path)).version).toBe(2)
})

test('incomplete text is offered after refresh and discarded on sign-out', async ({ page, baseURL }) => {
  const { seed, draft } = await seedScenario(fixtureOrigin(baseURL), false)
  await login(page, seed.principal)
  const path = `/drafts/${draft.id}`
  await page.goto(path)
  await page.getByLabel('数量', { exact: true }).fill('.')
  await page.reload()
  await expect(page.getByRole('region', { name: '草稿恢复' })).toBeVisible()
  await page.getByRole('button', { name: '取回本机输入' }).click()
  await expect(page.getByLabel('数量', { exact: true })).toHaveValue('.')
  expect((await wire<Draft>(page.request, path)).version).toBe(1)
  await page.getByRole('button', { name: '账户菜单' }).click()
  await page.getByRole('menuitem', { name: '退出登录' }).click()
  await expect(page).toHaveURL(/\/login$/)
  expect(await page.evaluate(() => Object.keys(localStorage).filter(key => key.startsWith('kufang.draft.')))).toEqual([])
})

test('optional attribution can be cancelled when saving and stopped navigation retries only the GET', async ({ page, baseURL }) => {
  const { seed, draft } = await seedScenario(fixtureOrigin(baseURL), false)
  await login(page, seed.principal)
  const path = `/drafts/${draft.id}`
  await page.goto(path)
  await showSupplementaryRecords(page)
  await openEditorDisclosure(page, '活动和业务署名')
  const release = hold()
  const seen = hold()
  await page.route('**/api/v1/activities?**', async route => {
    seen.release()
    await release.until
    await route.fulfill({ json: { data: { rows: [], nextCursor: null } } }).catch(() => {})
  })
  await page.getByRole('button', { name: '查找活动', exact: true }).click()
  await seen.until
  let writes = 0
  let gets = 0
  await page.route(`**/api/v1${path}`, async route => {
    if (route.request().method() === 'PUT') writes++
    await route.continue()
  })
  await page.route(`**${path}`, async route => {
    if (route.request().isNavigationRequest() && ++gets === 1) await route.fulfill({ status: 204 })
    else await route.fallback()
  })
  try {
    await page.getByLabel('备注', { exact: true }).fill('保存时取消可选查找')
    await page.getByRole('button', { name: '保存草稿', exact: true }).click()
    await expect(page.getByText('已取消活动或业务署名查找。')).toBeVisible()
    await expect(page.getByRole('button', { name: '正在处理…', exact: true })).toBeDisabled()
    await expect(page.getByLabel('备注', { exact: true })).toBeDisabled()
    await page.getByRole('button', { name: '重新打开页面' }).click()
    await expect.poll(() => gets).toBe(2)
    expect(writes).toBe(1)
  } finally {
    release.release()
  }
})

test('superseded attribution cannot set choices and a stale response still handles 401', async ({ page, baseURL }) => {
  const { seed, draft } = await seedScenario(fixtureOrigin(baseURL), false)
  await login(page, seed.principal)
  await page.goto(`/drafts/${draft.id}`)
  await showSupplementaryRecords(page)
  await openEditorDisclosure(page, '活动和业务署名')
  for (const response of [200, 401]) {
    const release = hold()
    const seen = hold()
    await page.route('**/api/v1/activities?**', async route => {
      seen.release()
      await release.until
      await route.fulfill({ status: response, json: response === 200
        ? { data: { rows: [{ id: seed.lamp, label: '过时活动' }], nextCursor: null } }
        : { error: { code: 'UNAUTHENTICATED' } } })
    }, { times: 1 })
    await page.getByLabel('搜索活动').fill('旧查询')
    await page.getByRole('button', { name: '查找活动', exact: true }).click()
    await seen.until
    await page.getByLabel('搜索活动').fill('新查询')
    release.release()
    if (response === 200) {
      await expect(page.getByText('搜索内容已变更，请重新查找。')).toBeVisible()
      await expect(page.getByRole('button', { name: '过时活动' })).toHaveCount(0)
    } else {
      await expect(page).toHaveURL(/\/login$/)
      expect(await page.evaluate(() => sessionStorage.getItem('kufang.csrf'))).toBeNull()
    }
  }
})

test('camera choices survive frame exit and closing the camera until collapse', async ({ page, baseURL }) => {
  const { seed, draft } = await seedScenario(fixtureOrigin(baseURL), false)
  await page.addInitScript(() => {
    let codes = ['AMBIGUOUS']
    window.addEventListener('test-frame', event => { codes = (event as CustomEvent<string[]>).detail })
    Object.defineProperty(window, 'BarcodeDetector', { value: class {
      async detect() { return codes.map(rawValue => ({ rawValue })) }
    } })
    Object.defineProperty(navigator.mediaDevices, 'getUserMedia', { value: async () => new MediaStream() })
    HTMLMediaElement.prototype.play = async () => {}
  })
  await login(page, seed.principal)
  await page.goto(`/drafts/${draft.id}`)
  await page.route('**/api/v1/scan/candidates?**', route => route.fulfill({ json: { data: { matches: [
    { type: 'item', id: seed.lamp, itemId: seed.lamp, code: 'L', label: '待选灯具' },
    { type: 'item', id: seed.bowl, itemId: seed.bowl, code: 'B', label: '待选碗' },
  ] } } }))
  const summary = page.getByText('扫描入库明细', { exact: true })
  await summary.click()
  await page.getByRole('button', { name: '打开相机' }).click()
  const choices = page.getByRole('list', { name: '查找结果' })
  await expect(choices).toBeVisible()
  await page.evaluate(() => window.dispatchEvent(new CustomEvent('test-frame', { detail: [] })))
  await page.getByRole('button', { name: '关闭相机' }).click()
  await expect(choices).toBeVisible()
  await summary.click()
  await expect(choices).toBeHidden()
})

test('a stationary unaccepted code can apply after a row is selected', async ({ page, baseURL }) => {
  const { seed, draft } = await seedScenario(fixtureOrigin(baseURL), false)
  await page.addInitScript(() => {
    Object.defineProperty(window, 'BarcodeDetector', { value: class {
      async detect() { return [{ rawValue: 'LAMP' }] }
    } })
    Object.defineProperty(navigator.mediaDevices, 'getUserMedia', { value: async () => new MediaStream() })
    HTMLMediaElement.prototype.play = async () => {}
  })
  await login(page, seed.principal)
  await page.goto(`/drafts/${draft.id}`)
  await page.route('**/api/v1/scan/candidates?**', route => route.fulfill({ json: { data: { matches: [
    { type: 'item', id: seed.lamp, itemId: seed.lamp, code: 'LAMP', label: '合成测试灯具' },
  ] } } }))
  await page.getByRole('button', { name: '添加物品' }).click()
  await page.getByRole('group', { name: '第 2 项' }).getByRole('button', { name: '移除此项' }).click()
  await page.getByText('扫描入库明细', { exact: true }).click()
  await page.getByRole('button', { name: '打开相机' }).click()
  await expect(page.getByText('请先选择要扫描的明细。')).toBeVisible()
  await page.getByRole('group', { name: '第 1 项' }).getByLabel('数量', { exact: true }).focus()
  await expect(page.getByRole('button', { name: '撤销暂存' })).toBeVisible()
})

test('submitting a catalog creation after its target row was removed retains the item', async ({ page, baseURL }) => {
  const { seed, draft } = await seedScenario(fixtureOrigin(baseURL), false)
  const db = await connectFixtureDb()
  try {
    await db.query("INSERT INTO kufang.capability VALUES ($1, 'catalog_write', NULL, 'direct')", [seed.principal.accountId])
  } finally {
    await db.end()
  }
  await login(page, seed.principal)
  await page.goto(`/drafts/${draft.id}`)
  await page.getByRole('button', { name: '添加物品' }).click()
  await page.getByRole('button', { name: '在入库草稿中创建物品' }).click()
  const form = page.getByRole('form', { name: '新建物品' })
  const code = `SYN-REMOVED-${seed.tag.toUpperCase()}`
  await form.getByLabel('物品名称').fill('原明细已移除的合成物品')
  await form.getByLabel('物品编码').fill(code)
  await form.getByLabel('基本单位').selectOption('ea')
  await page.getByRole('group', { name: '第 2 项' }).getByRole('button', { name: '移除此项' }).click()
  const posted = page.waitForResponse(response => response.url().endsWith('/api/v1/items') && response.request().method() === 'POST')
  await form.getByRole('button', { name: '创建物品' }).click()
  expect((await posted).status()).toBe(201)
  await expect(page.getByText('物品已创建，但原明细已变更或移除，请手动选择新物品。')).toBeVisible()
})

test('saved event detail and Letter print show stable scope and do not wrap quantities per character', async ({ page, baseURL }) => {
  const { seed, receipt } = await seedScenario(fixtureOrigin(baseURL), false)
  await login(page, seed.principal)
  await page.goto(`/browse/movements?profile=operator&recordId=${receipt.eventId}`)
  await page.locator(`a[href="/events/${receipt.eventId}"]`).first().click()
  await expect(page.getByRole('heading', { name: '物品明细' })).toBeVisible()
  await capture(page, 'event-detail')
  await page.getByRole('link', { name: '打印凭证' }).click()
  await expect(page.getByRole('heading', { name: `业务凭证 ${receipt.eventId}` })).toBeVisible()
  await expect(page.getByText('入库凭证 · 已入账', { exact: true })).toBeVisible()
  await expect(page.getByRole('columnheader', { name: '基本数量' })).toBeVisible()
  await expect(page.getByText('签名', { exact: false })).toBeVisible()
  await page.emulateMedia({ media: 'print' })
  await expect(page.getByRole('button', { name: '生成 PDF' })).toBeHidden()
  await expect(page.locator('.page-mark')).toBeVisible()
  await capture(page, 'letter-event')
})

test('revise a saved correction across devices, reject the earlier review and print the cancelled receipt', async ({ page, browser, request, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed, receipt } = await seedScenario(origin, false)
  const db = await connectFixtureDb()
  try {
    await db.query(`INSERT INTO kufang.capability (account_id,name,place_id,mode)
      SELECT $1,name,$2,'direct' FROM unnest(ARRAY['correct', 'adjust']) AS name`,
    [seed.principal.accountId, seed.origin])
    await login(page, seed.principal)
    const original = `/events/${receipt.eventId}`
    await page.goto(original)
    const detailsMenu = page.getByRole('button', { name: '更多操作', exact: true })
    const correct = page.getByRole('menuitem', { name: '更正凭证', exact: true })
    await expect(page.getByRole('heading', { name: `入库凭证 ${receipt.eventId}` })).toBeVisible()
    await expect(detailsMenu).toHaveCount(0)
    await db.query(`INSERT INTO kufang.capability (account_id,name,place_id,mode)
      SELECT $1,name,$2,'direct' FROM unnest(ARRAY['correct', 'adjust']) AS name`,
    [seed.principal.accountId, seed.countPlace])
    await db.query("INSERT INTO kufang.capability SELECT $1,name,$2,'direct' FROM unnest(ARRAY['read','approve']) AS name",
      [seed.outsider.accountId, seed.temple])
    await db.query("INSERT INTO kufang.capability VALUES ($1,'catalog_read',NULL,'direct')", [seed.outsider.accountId])
    await page.reload()
    await detailsMenu.click()
    await correct.click()
    await chooseMenuOption(page, page.getByRole('button', { name: '更正方式' }), '撤销原有库存变动')
    const firstReason = '合成撤销入库凭证'
    await page.getByLabel('更正原因').fill(firstReason)
    await page.getByRole('button', { name: '保存更正草稿' }).click()
    await expect(page).toHaveURL(/\/drafts\/[a-f0-9-]+$/)
    const draftPath = new URL(page.url()).pathname
    const firstDraft = await wire<Draft>(page.request, draftPath)
    const confirm = page.getByRole('button', { name: '确认入账' })
    await expect(confirm).toBeEnabled()
    async function propose() {
      const pending = page.waitForResponse(response => new URL(response.url()).pathname === `/api/v1${draftPath}/review`
        && response.request().method() === 'POST')
      await page.getByRole('button', { name: '提交审批' }).click()
      const result = await pending
      expect(result.status()).toBe(201)
      return (await result.json()).data as ApprovalDraftReview
    }
    const firstReview = await propose()
    const reason = '另一设备修订的合成撤销原因'
    const other = await browser.newContext({ baseURL: origin, viewport: page.viewportSize() })
    try {
      const device = await other.newPage()
      await login(device, seed.principal)
      await device.goto(draftPath)
      await expect(device.getByRole('button', { name: '更正方式' })).toContainText('撤销原有库存变动')
      await expect(device.getByLabel('更正原因')).toHaveValue(firstReason)
      await device.getByLabel('更正原因').fill(reason)
      const saving = device.waitForResponse(response => new URL(response.url()).pathname === `/api/v1${draftPath}`
        && response.request().method() === 'PUT')
      await device.getByRole('button', { name: '保存更正草稿' }).click()
      const saved = await saving
      expect(saved.status()).toBe(200)
      expect(saved.request().postDataJSON()).toMatchObject({ expectedVersion: firstDraft.version,
        input: { correction: { mode: 'reverse', reason } } })
      await expect(device.getByRole('button', { name: '确认入账' })).toBeEnabled()
      await capture(device, 'saved-correction-editor')
    } finally {
      await other.close()
    }
    const approvalSession = await wire<LoginResult>(request, '/session', {
      method: 'POST', origin, data: { login: seed.outsider.login, password: seed.outsider.password },
    })
    expect(await wire(request, `/approvals/${firstReview.approvalId}/approve`, {
      method: 'POST', status: 409, origin, csrf: approvalSession.csrfToken, data: { basisDigest: firstReview.basisDigest },
    })).toEqual({ code: 'STALE_VERSION', field: null })
    const finalizing = page.waitForResponse(response => new URL(response.url()).pathname === `/api/v1${draftPath}/confirm`
      && response.request().method() === 'POST')
    await confirm.click()
    const rejected = await finalizing
    expect(rejected.status()).toBe(409)
    expect(rejected.request().postDataJSON()).toEqual({ expectedVersion: firstDraft.version })
    expect(await rejected.json()).toEqual({ error: { code: 'STALE_VERSION', field: null } })
    await expect(page).toHaveURL(draftPath)
    await expect(page.getByRole('alert')).toContainText('记录已有变更')
    await page.getByRole('button', { name: '取回本机输入' }).click()
    await expect(page.getByLabel('更正原因')).toHaveValue(firstReason)
    await expect(confirm).toBeDisabled()
    const reapplying = page.waitForResponse(response => new URL(response.url()).pathname === `/api/v1${draftPath}`
      && response.request().method() === 'PUT')
    await page.getByRole('button', { name: '保存更正草稿' }).click()
    const reapplied = await reapplying
    expect(reapplied.status()).toBe(200)
    expect(reapplied.request().postDataJSON()).toMatchObject({
      expectedVersion: firstDraft.version + 1, input: { correction: { reason: firstReason } },
    })
    await expect(confirm).toBeEnabled()
    await capture(page, 'reapplied-correction-editor')
    expect((await propose()).approvalId).not.toBe(firstReview.approvalId)
    await confirm.click()
    await expect(page).toHaveURL(/\/events\/\d+\/print$/)
    const correctionPath = new URL(page.url()).pathname.replace(/\/print$/, '')
    const correctionId = correctionPath.split('/').at(-1)
    await page.goto(correctionPath)
    await expect(page.getByText(firstReason, { exact: true })).toBeVisible()
    await page.getByRole('link', { name: `原始凭证 ${receipt.eventId}` }).click()
    await expect(page).toHaveURL(original)
    await expect(page.getByText('已撤销', { exact: true })).toBeVisible()
    await expect(page.getByRole('link', { name: `撤销 ${correctionId}` })).toBeVisible()
    await capture(page, 'cancelled-receipt-with-correction')

    await page.getByRole('link', { name: '打印凭证', exact: true }).click()
    const queued = page.waitForResponse(response => response.url().endsWith('/api/v1/print-jobs')
      && response.request().method() === 'POST')
    await page.getByRole('button', { name: '生成 PDF' }).click()
    const jobResponse = await queued
    expect(jobResponse.ok()).toBe(true)
    const { data: job } = await jobResponse.json() as { data: { id: string; status: string } }
    expect(job.status).toBe('queued')
    await expect(page.getByRole('status').filter({ hasText: 'PDF 正在生成。' })).toBeVisible()
    const { rows } = await db.query<{ id: string }>('SELECT outbox_id::text AS id FROM kufang.record_pdf WHERE id = $1', [job.id])
    expect(rows).toHaveLength(1)
    await runFixtureWorker(rows[0]!.id)

    const file = page.waitForEvent('download')
    await page.getByRole('link', { name: '下载 PDF' }).click()
    const download = await file
    expect(download.suggestedFilename()).toBe(`kufang-${job.id}.pdf`)
    const bytes = await readFile(await download.path(), 'latin1')
    expect(bytes.startsWith('%PDF-')).toBe(true)
    expect(bytes).toMatch(/[/]MediaBox\s*\[\s*0\s+0\s+612\s+792\s*\]/)
    await capture(page, 'cancelled-letter-pdf-ready')
  } finally {
    await db.end()
  }
})

test('Letter print keeps the label and quantities with each continuation of a long allocation', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  const loginResult = await login(page, seed.principal)
  const db = await connectFixtureDb()
  try {
    await db.query('UPDATE kufang.place SET code = $1, revision = revision + 1 WHERE id = $2', ['SYNTHETIC-PATH-'.repeat(90), seed.origin])
  } finally {
    await db.end()
  }
  const receipt = await wire<{ eventId: string }>(page.request, '/receipts', {
    method: 'POST', origin, csrf: loginResult.csrfToken, status: 201,
    data: {
      effectiveAt: null,
      lines: [{
        itemId: seed.lamp, entryUnit: 'ea', qty: '7', to: seed.origin,
        allocations: [{ lotId: null, unitId: null, qty: '7' }],
      }],
    },
  })
  await page.goto(`/events/${receipt.eventId}/print`)
  const original = page.locator('.record-screen-rows tr')
  await expect(original).toHaveCount(1)
  const label = await original.getByRole('cell').first().innerText()
  const quantities = [await original.getByRole('cell').nth(3).innerText(), await original.getByRole('cell').nth(4).innerText()]

  await page.emulateMedia({ media: 'print' })
  const rows = page.locator('.record-paper-rows tr')
  await expect(original).toBeHidden()
  const parts = await rows.all()
  expect(parts.length).toBeGreaterThan(1)
  for (const part of parts) {
    const cells = part.getByRole('cell')
    await expect(cells.first()).toHaveText(label)
    await expect(cells.nth(3)).toHaveText(quantities[0])
    await expect(cells.nth(4)).toHaveText(quantities[1])
    await expect(part).toHaveCSS('break-inside', 'avoid')
  }
})
