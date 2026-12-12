import { randomUUID } from 'node:crypto'
import AxeBuilder from '@axe-core/playwright'
import { expect, type Locator, type Page } from '@playwright/test'
import { test } from './worker-fixture.ts'
import { chooseMenuOption, destinationLabel, fixtureOrigin, lampName, pdfFixture, seedReport, synthetic, wire } from './fixtures.ts'
import { accessibilityFixture, fixturePost, signInForFixture } from './m6-accessibility-fixtures.ts'
import type { Draft, PlaceSummary } from '../../resources/js/wire.ts'

test.skip(synthetic, 'M6 accessibility uses the native disposable application and its actual route and role checks.')
test.setTimeout(180_000)

const cspConsole = new WeakMap<Page, string[]>()
test.beforeEach(({ page }) => { observeCsp(page) })
test.afterEach(({ page }) => { expect(cspConsole.get(page)).toEqual([]) })

function observeCsp(page: Page) {
  const messages: string[] = []
  cspConsole.set(page, messages)
  page.on('console', message => {
    if (/content security policy|content-security-policy/i.test(message.text())) messages.push(message.text())
  })
}

async function audit(page: Page, state: string, screenshot = false, dialog = false) {
  await expect(page.locator('html')).toHaveAttribute('lang', 'zh-CN')
  if (dialog) {
    await expect(page.getByRole('dialog')).toBeVisible()
    await expect(page.getByRole('main')).toHaveCount(0)
  } else {
    await expect(page.getByRole('main')).toHaveCount(1)
    await expect(page.getByRole('main').getByRole('heading', { level: 1 })).toBeVisible()
  }
  const { violations, incomplete } = await new AxeBuilder({ page }).analyze()
  if (violations.length || incomplete.length) {
    const summarize = (issues: typeof violations) => issues.map(({ id, impact, nodes }) => ({
      id, impact, targets: nodes.map(({ target }) => target),
    }))
    await test.info().attach(`axe-${state}`, {
      body: JSON.stringify({ violations: summarize(violations), incomplete: summarize(incomplete) }, null, 2),
      contentType: 'application/json',
    })
  }
  expect(violations.filter(({ impact }) => impact === 'serious' || impact === 'critical'), state).toEqual([])
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), { message: state }).toBe(true)
  if (screenshot) {
    const path = test.info().outputPath(`${state}.png`)
    await page.screenshot({ path, fullPage: true })
    await test.info().attach(state, { path, contentType: 'image/png' })
  }
}

async function visit(page: Page, label: string, path: string, status = 200, screenshot = false) {
  await test.step(label, async () => {
    const response = await page.goto(path)
    expect(response?.status(), path).toBe(status)
    await expect(page).toHaveURL(url => url.pathname + url.search === path)
    if (process.env.KUFANG_A11Y_REQUIRE_CSP === '1') {
      expect(await response?.headerValue('content-security-policy'), path).toContain("script-src 'self'")
    }
    await audit(page, label, screenshot)
  })
}

async function tabTo(page: Page, target: Locator, key: 'Tab' | 'Shift+Tab' = 'Tab') {
  await expect(target).toBeVisible()
  for (let step = 0; step < 100; step++) {
    if (await target.evaluate(el => el === document.activeElement)) return
    await page.keyboard.press(key)
  }
  await expect(target, `reachable via ${key}`).toBeFocused()
}

async function focusedTarget(target: Locator) {
  await expect(target).toBeFocused()
  const focus = await target.evaluate(el => {
    const style = getComputedStyle(el)
    const rect = el.getBoundingClientRect()
    return {
      visible: el.matches(':focus-visible') && style.outlineStyle !== 'none' && Number.parseFloat(style.outlineWidth) > 0,
      width: rect.width,
      height: rect.height,
    }
  })
  expect(focus.visible).toBe(true)
  expect(focus.width).toBeGreaterThanOrEqual(44)
  expect(focus.height).toBeGreaterThanOrEqual(44)
}

async function activate(page: Page, target: Locator, key: 'Enter' | 'Space' = 'Enter') {
  await expect(target).toBeEnabled()
  await tabTo(page, target)
  await focusedTarget(target)
  await page.keyboard.press(key)
}

test('production CSP rejects inline resources and framing', async ({ page }) => {
  test.skip(process.env.KUFANG_A11Y_REQUIRE_CSP !== '1', 'The dev profile serves assets without CSP enforcement.')
  const isolated = await page.context().newPage()
  try {
    const response = await isolated.goto('/login')
    expect(response?.status()).toBe(200)
    expect(await response?.headerValue('x-frame-options')).toBe('DENY')
    expect(await response?.headerValue('x-content-type-options')).toBe('nosniff')
    const directives = await isolated.evaluate(async () => {
      const seen = new Set<string>()
      const blocked = await new Promise<string[]>(resolve => {
        const timer = window.setTimeout(() => resolve([...seen]), 2_000)
        document.addEventListener('securitypolicyviolation', event => {
          seen.add(event.effectiveDirective)
          if (seen.size >= 3) {
            window.clearTimeout(timer)
            resolve([...seen])
          }
        })
        const style = document.createElement('style')
        style.textContent = 'html { --synthetic-csp-style: applied; }'
        const script = document.createElement('script')
        script.textContent = 'document.documentElement.dataset.syntheticCspScript = "ran"'
        const frame = document.createElement('iframe')
        frame.src = '/login'
        document.body.append(style, script, frame)
      })
      const html = document.documentElement
      return { blocked, script: html.dataset.syntheticCspScript, style: getComputedStyle(html).getPropertyValue('--synthetic-csp-style') }
    })
    expect(directives.blocked).toEqual(expect.arrayContaining(['script-src-elem', 'style-src-elem', 'frame-src']))
    expect(directives.script).toBeUndefined()
    expect(directives.style).toBe('')
  } finally {
    await isolated.close()
  }
})

test('axe matrix for administration, inventory and every R1 operations page', async ({ page, browser, baseURL }, info) => {
  const origin = fixtureOrigin(baseURL)
  const { seed, room, receipt, draft, workflows } = await accessibilityFixture(origin)
  await visit(page, 'login', '/login')
  const login = await signInForFixture(page, origin, seed.principal)
  const post = fixturePost(page, origin, login.csrfToken)
  const proposal = randomUUID()
  await post('/approvals', {
    id: proposal, command: 'dispose', input: { purpose: 'dispose', lines: [{
      itemId: seed.lamp, qty: '1', entryUnit: 'ea', from: seed.origin, condition: 'fit',
      allocations: [{ qty: '1', lotId: null, unitId: null }],
    }] },
  })

  const routes = [
    ['admin', '/admin'], ['catalog', '/admin/catalog'], ['catalog-item', `/admin/catalog/items/${seed.lamp}`],
    ['places', '/warehouse?view=structure'], ['room-go-live', `/admin/places/rooms/${room}/go-live`],
    ['people', '/admin/people'], ['activities', '/admin/activities'],
    ['access', '/admin/access'], ['account', `/admin/access/${seed.outsider.accountId}`],
    ['holdings', '/browse/stock?profile=operator'], ['more', '/more'], ['operations', '/operations'],
    ['item-detail', `/items/${seed.lamp}`], ['place-detail', `/places/${seed.origin}`],
    ['receipt', '/movements/new/receipt'], ['transfer', '/movements/new/transfer'],
    ['issue', '/movements/new/issue'], ['damage', '/movements/new/damage'], ['damage-queue', '/browse/damage?profile=operator'],
    ['approvals', '/approvals'], ['approval-proposer', `/approvals/${proposal}`],
    ['drafts', '/drafts'], ['receipt-draft', `/drafts/${draft.id}`], ['transfer-draft', `/drafts/${workflows.transfer.id}`],
    ['draft-print', `/drafts/${draft.id}/print`], ['count-start', '/counts/new'],
    ['count-review', `/counts/${workflows.count.id}`], ['count-print', `/counts/${workflows.count.id}/print`],
    ['loans', '/browse/loans?profile=operator'], ['checkout', '/loans/new'], ['loan', `/loans/${workflows.loan.checkoutId}`],
    ['loan-settle', `/loans/${workflows.loan.checkoutId}/settle`], ['settlement', '/settlements/new'],
    ['events', '/browse/movements?profile=operator'], ['event', `/events/${receipt.eventId}`],
    ['correction', `/events/${receipt.eventId}/correct`], ['event-print', `/events/${receipt.eventId}/print`],
  ]
  const integrationScreenshots = new Set([
    'catalog-item', 'room-go-live', 'more', 'operations', 'item-detail', 'place-detail', 'receipt', 'transfer', 'issue',
    'damage', 'approval-proposer', 'drafts', 'transfer-draft', 'draft-print', 'count-start', 'count-review', 'count-print',
    'checkout', 'loan', 'loan-settle', 'settlement', 'correction',
  ])
  for (const [label, path] of routes) await visit(page, label, path, 200, integrationScreenshots.has(label))
  await page.goto(`/approvals/${proposal}`)
  await expect(page.getByRole('button', { name: '批准并入账' })).toHaveCount(0)

  const { viewport, deviceScaleFactor, isMobile, hasTouch, userAgent } = info.project.use
  const reviewer = await browser.newContext({ baseURL: origin, viewport, deviceScaleFactor, isMobile, hasTouch, userAgent })
  const review = await reviewer.newPage()
  try {
    observeCsp(review)
    await signInForFixture(review, origin, seed.outsider)
    await visit(review, 'approval-reviewer', `/approvals/${proposal}`, 200, true)
    await activate(review, review.getByRole('button', { name: '批准并入账' }))
    await expect(review).toHaveURL(/\/events\/\d+$/)
    expect(cspConsole.get(review)).toEqual([])
  } finally {
    await reviewer.close()
  }
})

test('axe matrix for reports, exports, media, inbox and the protected read error page', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed, receipt } = await accessibilityFixture(origin)
  const login = await signInForFixture(page, origin, seed.principal)
  const post = fixturePost(page, origin, login.csrfToken)
  const exported = await post<{ id: string }>('/exports', { view: 'stock', query: { placeId: seed.origin }, format: 'csv' }, 202)
  const report = await seedReport(page.request, seed.origin, login, origin)
  await visit(page, 'legacy-report', `/reports/${report.id}`)
  await visit(page, 'dashboard', '/dashboard')
  for (const view of ['stock', 'expiry', 'locations', 'damage', 'loans', 'movements', 'counts', 'activities', 'reconciliation']) {
    await visit(page, `browse-${view}`, `/browse/${view}?placeId=${seed.origin}`)
  }
  await visit(page, 'saved-views', '/saved-views')
  await visit(page, 'exports', '/exports')
  await visit(page, 'export-detail', `/exports/${exported.id}`, 200, true)
  await visit(page, 'item-media', `/items/${seed.lamp}/media?placeId=${seed.origin}`)
  await visit(page, 'inbox', '/inbox')
  await visit(page, 'protected-read-error', `/exports/${randomUUID()}`, 404)
  await expect(page.getByRole('heading', { name: '无法打开页面' })).toBeVisible()
  await expect(page.getByRole('link', { name: /下载/ })).toHaveCount(0)

  await page.goto(`/events/${receipt.eventId}`)
  await uploadAttachment(page, '添加补充附件', { name: '合成无障碍附件.pdf', mimeType: 'application/pdf', buffer: pdfFixture() })
  const pdf = page.getByRole('listitem').filter({ hasText: '合成无障碍附件.pdf' })
  await activate(page, pdf.getByRole('button', { name: '预览', exact: true }))
  await expect(pdf.getByRole('img', { name: 'PDF 第 1 页' })).toBeVisible()
  await expect(pdf.locator('iframe, object, embed')).toHaveCount(0)
  await audit(page, 'event-pdf-preview')
  await activate(page, pdf.getByRole('button', { name: '关闭预览' }))
  await uploadAttachment(page, '添加补充附件', textFile)
  const attachment = page.getByRole('listitem').filter({ hasText: '合成无障碍附件.txt' })
  const preview = attachment.getByRole('button', { name: '预览', exact: true })
  await activate(page, preview)
  await expect(attachment.locator('pre')).toHaveText('<b>合成无障碍内容</b>')
  await expect(attachment.locator('pre b, iframe, object, embed')).toHaveCount(0)
  await audit(page, 'event-text-preview', true)
  await activate(page, attachment.getByRole('button', { name: '关闭预览' }))
  await expect(preview).toBeFocused()
  await expect(attachment.locator('pre')).toHaveCount(0)
  await dismissConfirm(page, attachment.getByRole('button', { name: '移除' }), '移除此单据附件？')
  await expect(attachment).toBeVisible()

  await page.goto(`/items/${seed.lamp}/media?placeId=${seed.origin}`)
  await uploadAttachment(page, '添加图片或附件', textFile)
  const itemAttachment = page.getByRole('listitem').filter({ hasText: '合成无障碍附件.txt' })
  await dismissConfirm(page, itemAttachment.getByRole('button', { name: '移除' }), '移除此附件？')
  await expect(itemAttachment).toBeVisible()
})

const textFile = { name: '合成无障碍附件.txt', mimeType: 'text/plain', buffer: Buffer.from('<b>合成无障碍内容</b>') }

async function uploadAttachment(page: Page, label: string, file: typeof textFile) {
  const input = page.getByLabel(label, { exact: true })
  await tabTo(page, input)
  await focusedTarget(input)
  const [chooser] = await Promise.all([page.waitForEvent('filechooser'), page.keyboard.press('Enter')])
  await chooser.setFiles(file)
  await activate(page, page.locator('form').filter({ has: input }).getByRole('button', { name: '上传附件' }))
  await expect(page.getByText(file.name, { exact: true })).toBeVisible()
}

async function dismissConfirm(page: Page, trigger: Locator, message: string | RegExp) {
  await tabTo(page, trigger)
  await focusedTarget(trigger)
  await Promise.all([
    page.waitForEvent('dialog').then(async dialog => {
      const type = dialog.type()
      const actual = dialog.message()
      await dialog.dismiss()
      expect(type).toBe('confirm')
      expect(actual).toMatch(message)
    }),
    page.keyboard.press('Enter'),
  ])
  await expect(trigger).toBeFocused()
}

test('keyboard login, skip link, stock filters and receipt disclosure', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed, draft } = await accessibilityFixture(origin)
  await page.goto('/login')
  await page.keyboard.press('Tab')
  const skip = page.getByRole('link', { name: '跳到主要内容' })
  await expect(skip).toBeFocused()
  await page.keyboard.press('Enter')
  await expect(page.getByRole('main')).toBeFocused()
  await page.keyboard.press('Tab')
  await focusedTarget(page.getByLabel('账号'))
  await page.keyboard.insertText(seed.principal.login)
  await page.keyboard.press('Tab')
  await focusedTarget(page.getByLabel('密码'))
  await page.keyboard.insertText('synthetic-incorrect-password')
  await page.keyboard.press('Enter')
  await expect(page.getByRole('alert')).toBeFocused()
  await audit(page, 'login-error')
  await tabTo(page, page.getByLabel('密码'))
  await page.keyboard.insertText(seed.principal.password)
  await page.keyboard.press('Enter')
  await expect(page).toHaveURL(/\/dashboard$/)
  await page.goto('/browse/stock?profile=operator')

  const search = page.getByRole('searchbox', { name: '搜索库存' })
  const searchShell = page.locator('.browse-search').filter({ has: search })
  await tabTo(page, search)
  await expect(search).toBeFocused()
  await expect(searchShell).toHaveCSS('outline-style', 'solid')
  const searchBox = await search.boundingBox()
  expect(searchBox?.width).toBeGreaterThanOrEqual(44)
  expect(searchBox?.height).toBeGreaterThanOrEqual(44)
  await search.blur()
  await page.keyboard.press('/')
  await expect(search).toBeFocused()
  await page.keyboard.press('Tab')
  await focusedTarget(page.getByRole('button', { name: '扫码', exact: true }))
  await page.keyboard.press('Shift+Tab')
  await expect(search).toBeFocused()
  await expect(searchShell).toHaveCSS('outline-style', 'solid')
  const lampCode = `SYN-LAMP-${seed.tag.toUpperCase()}`
  await page.keyboard.insertText(lampCode)
  await page.keyboard.press('Enter')
  await expect(page).toHaveURL(url => url.searchParams.get('q') === lampCode)
  const filteredRows = page.locator('[data-m7-view-ready] [data-m7-result-row]')
  await expect(filteredRows).toHaveCount(1)
  await expect(filteredRows.first()).toContainText(lampName)

  const operations = page.getByRole('navigation', { name: '主导航' }).getByRole('link', { name: '更多', exact: true })
  await activate(page, operations)
  await expect(page).toHaveURL(/\/more$/)
  await activate(page, page.getByRole('link', { name: '作业', exact: true }))
  await expect(page).toHaveURL(/\/operations$/)
  await activate(page, page.getByRole('link', { name: '入库', exact: true }))
  await expect(page).toHaveURL(/\/movements\/new\/receipt$/)
  await page.goto(`/drafts/${draft.id}`)
  const picker = page.getByRole('button', { name: '入库库位 合成起始库位', exact: true })
  const otherPlace = page.getByRole('radio', { name: new RegExp(destinationLabel) })
  await expect(otherPlace).toBeHidden()
  await activate(page, picker)
  await expect(picker).toHaveAttribute('aria-expanded', 'true')
  const checked = page.getByRole('radio', { name: /合成起始库位/ })
  await tabTo(page, checked)
  await expect(checked).toBeChecked()
  await audit(page, 'receipt-place-picker', true)
  await page.keyboard.press('Escape')
  await expect(otherPlace).toBeHidden()
  await expect(picker).toHaveAttribute('aria-expanded', 'false')
  await expect(picker).toBeFocused()
  await activate(page, page.getByRole('button', { name: '确认入账', exact: true }))
  await expect(page).toHaveURL(/\/events\/\d+(\/print)?$/)
})

test('keyboard confirmations retain focus and cancelled administration makes no writes', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed, room } = await accessibilityFixture(origin)
  const login = await signInForFixture(page, origin, seed.principal)
  const post = fixturePost(page, origin, login.csrfToken)
  const otherTemple = randomUUID()
  const type = randomUUID()
  const category = randomUUID()
  const categoryLabel = `合成无障碍分类 ${seed.tag}`
  const activity = `合成无障碍活动 ${seed.tag}`
  await post('/places', { id: otherTemple, code: `SYN-A11Y-${seed.tag}`, parentId: null, label: '合成另一寺院', kind: 'temple', storable: false })
  await post('/catalog/categories', { id: category, parentId: null, label: categoryLabel })
  await post('/activities/types', { id: type, label: `合成无障碍类型 ${seed.tag}`, position: 0, active: true })
  await post('/activities', {
    id: randomUUID(), label: activity, typeId: type, startsOn: '2026-12-04',
    endsOn: null, archived: false, placeIds: [seed.destination],
  })
  await post('/openings/replace', { roomId: room, expectedRevision: 0, targets: [] })

  const writes: string[] = []
  page.on('request', request => {
    if (['POST', 'PUT', 'PATCH', 'DELETE'].includes(request.method())) writes.push(new URL(request.url()).pathname)
  })
  await page.goto(`/admin/places?q=${encodeURIComponent(`SYN-BROWSER-${seed.tag}/DESTINATION`)}`)
  await activate(page, page.getByRole('button', { name: new RegExp(`^${destinationLabel} ·`) }))
  const form = page.getByRole('form', { name: '库位资料' })
  // Fixture setup chooses another parent. The review and cancellation are keyboard-only.
  await form.getByLabel('上级库位').selectOption(otherTemple)
  const review = form.getByRole('button', { name: '检查移动影响' })
  await activate(page, review)
  const warning = form.getByRole('alert')
  await expect(warning).toBeFocused()
  await audit(page, 'place-move-confirmation', true, true)
  await page.keyboard.press('Tab')
  await focusedTarget(form.getByRole('button', { name: '确认移动' }))
  await page.keyboard.press('Escape')
  await expect(warning).toHaveCount(0)
  await expect(review).toBeFocused()
  await activate(page, review)
  await activate(page, form.getByRole('button', { name: '取消确认' }))
  await expect(review).toBeFocused()
  expect(await wire<PlaceSummary>(page.request, `/places/${seed.destination}`)).toMatchObject({ parentId: seed.temple })
  await dismissConfirm(page, page.getByRole('button', { name: '停用库位' }), /停用/)
  await dismissConfirm(page, page.getByRole('button', { name: '删除库位' }), /删除/)

  await page.goto(`/admin/catalog/items/${seed.lamp}`)
  await dismissConfirm(page, page.getByRole('button', { name: '删除物品' }), /删除物品/)
  await page.goto('/admin/catalog')
  await activate(page, page.getByRole('button', { name: '管理分类', exact: true }))
  const searchCategories = page.getByRole('searchbox', { name: '搜索分类' })
  await tabTo(page, searchCategories)
  await searchCategories.fill(categoryLabel)
  await activate(page, page.getByRole('button', { name: categoryLabel, exact: true }))
  await audit(page, 'catalog-structure-expanded')
  const archive = page.getByRole('button', { name: '归档', exact: true })
  await activate(page, archive)
  const archiveDialog = page.getByRole('dialog', { name: '归档分类', exact: true })
  await expect(archiveDialog).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(archiveDialog).toBeHidden()
  await expect(archive).toBeFocused()

  await page.goto(`/admin/activities?q=${encodeURIComponent(activity)}`)
  await activate(page, page.getByRole('button', { name: activity, exact: true }))
  await dismissConfirm(page, page.getByRole('button', { name: '删除活动', exact: true }), /删除活动/)
  await activate(page, page.getByRole('button', { name: '活动类型', exact: true }))
  await page.getByLabel('维护记录').selectOption(type)
  await audit(page, 'activity-type-expanded')
  const typeForm = page.getByRole('form', { name: '维护活动类型' })
  await dismissConfirm(page, typeForm.getByRole('button', { name: '删除类型', exact: true }), /删除活动类型/)
  expect(writes).toEqual([])

  await page.goto(`/admin/places/rooms/${room}/go-live`)
  const goLive = page.getByRole('button', { name: '确认启用库房' })
  await expect(goLive).toBeDisabled()
  const consent = page.getByRole('checkbox', { name: '我确认永久启用此库房' })
  await tabTo(page, consent)
  await expect(consent).toBeFocused()
  await page.keyboard.press('Space')
  await expect(consent).toBeChecked()
  await audit(page, 'room-go-live-consent')
  await activate(page, goLive)
  await expect(page.getByText(/库房已启用/)).toBeVisible()
})

test('keyboard review, settlement, count and report-result focus', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed, receipt, workflows } = await accessibilityFixture(origin)
  const login = await signInForFixture(page, origin, seed.principal)
  const post = fixturePost(page, origin, login.csrfToken)

  await page.goto(`/drafts/${workflows.transfer.id}`)
  await activate(page, page.getByRole('button', { name: '确认入账', exact: true }))
  await expect(page).toHaveURL(/\/events\/\d+(\/print)?$/)

  await page.clock.install()
  for (const operation of ['issue', 'damage']) {
    await page.goto(`/movements/new/${operation}`)
    await chooseMenuOption(page, page.getByRole('button', { name: '来源库位', exact: true }), /合成起始库位/)
    await activate(page, page.getByRole('button', { name: '添加物品', exact: true }))
    const picker = page.getByRole('dialog', { name: '选择来源库存' })
    const search = picker.getByRole('textbox', { name: '按名称或编码搜索物品' })
    await search.fill(lampName)
    await picker.getByRole('list', { name: '物品搜索结果' }).getByRole('button', { name: new RegExp(lampName) }).click()
    await expect(picker).toHaveCSS('opacity', '1')
    // The keyboard test owns the save while it tabs through the line controls.
    await page.clock.pauseAt(await page.evaluate(() => Date.now() + 1000))
    const saved = page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1/drafts'
      && response.request().method() === 'POST')
    try {
      await activate(page, picker.getByRole('button', { name: '加入明细' }))
      await expect(picker).toHaveCount(0)
      await activate(page, page.getByRole('button', { name: '保存草稿', exact: true }))
    } finally {
      await page.clock.resume()
    }
    const response = await saved
    expect(response.status()).toBe(201)
    expect(response.request().postDataJSON()).toMatchObject({ kind: operation, input: { lines: [{ itemId: seed.lamp }] } })
    await expect(page).toHaveURL(/\/drafts\/[0-9a-f-]+$/)
    await activate(page, page.getByRole('button', { name: '确认入账', exact: true }))
    await expect(page).toHaveURL(/\/events\/\d+(\/print)?$/)
  }

  await page.goto(`/browse/damage?profile=operator&locationDetail=true&lotDetail=true&placeId=${seed.origin}&itemId=${seed.lamp}`)
  await activate(page, page.getByRole('button', { name: '选择', exact: true }))
  const arrival = page.getByRole('checkbox', { name: `选择 ${lampName}`, exact: true })
  await tabTo(page, arrival)
  await page.keyboard.press('Space')
  await expect(arrival).toBeChecked()
  await audit(page, 'damage-arrival-selected')
  await activate(page, page.locator('.browse-selection').getByRole('button', { name: '修复', exact: true }))
  const preflight = page.getByRole('dialog', { name: '检查所选项目' })
  await expect(preflight).toContainText('已核对 1 项')
  await expect(preflight).toHaveCSS('opacity', '1')
  await activate(page, preflight.getByRole('button', { name: '继续填写', exact: true }))
  await expect(page).toHaveURL(url => url.searchParams.get('action') === 'repair')
  await audit(page, 'repair-editor')

  const checkout = await post<Draft>('/drafts', {
    id: randomUUID(), kind: 'checkout', input: { memberId: seed.memberId, lines: [{
      itemId: seed.lamp, qty: '1', entryUnit: 'ea', from: seed.origin, loanAllocationIds: [randomUUID()],
      allocations: [{ qty: '1', lotId: null, unitId: null }],
    }] },
  })
  await page.goto(`/drafts/${checkout.id}`)
  await activate(page, page.getByRole('button', { name: '确认入账', exact: true }))
  await expect(page).toHaveURL(/\/events\/\d+(\/print)?$/)

  await page.goto(`/loans/${workflows.loan.checkoutId}/settle`)
  await activate(page, page.getByRole('button', { name: '保存结算草稿', exact: true }))
  await expect(page).toHaveURL(/\/drafts\/[0-9a-f-]+$/)
  await activate(page, page.getByRole('button', { name: '确认入账', exact: true }))
  await expect(page).toHaveURL(/\/events\/\d+(\/print)?$/)

  await page.goto(`/counts/${workflows.count.id}`)
  await activate(page, page.getByRole('button', { name: '确认盘点', exact: true }))
  await expect(page).toHaveURL(/\/events\/\d+(\/print)?$/)

  // Exercise the saved record's correction editor without changing stock.
  await page.goto(`/events/${receipt.eventId}/correct`)
  const reason = page.getByLabel('更正原因')
  await tabTo(page, reason)
  await page.keyboard.insertText('合成键盘更正原因')
  await focusedTarget(reason)
  // Autosave navigates to the persisted draft before the audit reads the page.
  await page.waitForURL(/\/drafts\/[0-9a-f-]+$/)
  await audit(page, 'correction-keyboard', true)

  await page.goto(`/browse/stock?placeId=${seed.origin}`)
  const query = page.getByLabel('搜索', { exact: true })
  await tabTo(page, query)
  await page.keyboard.insertText(lampName)
  await activate(page, page.getByRole('button', { name: '应用筛选' }))
  await expect(page.getByRole('heading', { name: '查询结果' })).toBeFocused()
  await expect(page.getByRole('cell', { name: lampName })).toBeVisible()
  await activate(page, page.getByRole('button', { name: '保存当前视图' }))
  await audit(page, 'report-save-view-expanded')
  await tabTo(page, page.getByLabel('视图名称'))
  await page.keyboard.insertText('合成无障碍视图')
  await activate(page, page.getByRole('button', { name: '保存视图', exact: true }))
  await expect(page.getByRole('status').filter({ hasText: '已保存' })).toContainText('合成无障碍视图')
  await activate(page, page.getByRole('button', { name: '预览导出', exact: true }))
  await expect(page.getByRole('table', { name: '导出明细首页' })).toBeVisible()
  await audit(page, 'report-export-preview', true)
  await page.goto('/saved-views')
  const remove = page.getByRole('button', { name: '删除', exact: true })
  await activate(page, remove)
  const prompt = page.getByRole('alert').filter({ hasText: '合成无障碍视图' })
  await expect(prompt).toBeFocused()
  await audit(page, 'saved-view-delete-confirmation', true)
  await page.keyboard.press('Escape')
  await expect(prompt).toHaveCount(0)
  await expect(remove).toBeFocused()
  await expect(page.getByRole('heading', { name: '合成无障碍视图' })).toBeVisible()

  await page.goto('/inbox')
  const digest = page.getByRole('checkbox', { name: '每日效期提醒' })
  await tabTo(page, digest)
  await page.keyboard.press('Space')
  await expect(digest).toBeChecked()
  await activate(page, page.getByRole('button', { name: '保存通知偏好' }))
  await expect(page.getByRole('status').filter({ hasText: '通知偏好已保存。' })).toBeVisible()
  await audit(page, 'inbox-notification-settings')
})
