import { createHash, randomUUID } from 'node:crypto'
import AxeBuilder from '@axe-core/playwright'
import { expect, type Locator, type Page } from '@playwright/test'
import { connectFixtureDb, fixtureOrigin, lampName, runFixtureWorker, seedScenario, synthetic, wire } from './fixtures.ts'
import { test } from './worker-fixture.ts'
import type { LoginResult } from '../../resources/js/wire.ts'

test.skip(synthetic, 'Uses the native PostgreSQL and guarded media routes.')

type Seed = Awaited<ReturnType<typeof seedScenario>>['seed']

async function login(page: Page, seed: Seed) {
  await page.goto('/login')
  await page.getByLabel('账号').fill(seed.principal.login)
  await page.getByLabel('密码').fill(seed.principal.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/dashboard$/)
  return page.evaluate(() => (JSON.parse(sessionStorage.getItem('kufang.csrf')!) as LoginResult).csrfToken)
}

async function seedPhotos(page: Page, baseURL?: string) {
  const base = fixtureOrigin(baseURL)
  const { seed, draft, receipt } = await seedScenario(base, true)
  const db = await connectFixtureDb()
  try {
    await db.query(`INSERT INTO kufang.capability (account_id,name,mode) VALUES
      ($1,'catalog_write','direct'),($1,'attach','direct'),($1,'correct','direct') ON CONFLICT DO NOTHING`, [seed.principal.accountId])
  } finally {
    await db.end()
  }
  const csrf = await login(page, seed)
  const photos = []
  for (const [placeId, background, accent] of [
    [null, '#e2eadc', '#365246'],
    [seed.origin, '#f7e9cd', '#695337'],
  ] as const) {
    const image = await page.evaluate(({ background, accent }) => {
      const canvas = document.createElement('canvas')
      canvas.width = 720
      canvas.height = 480
      const ctx = canvas.getContext('2d')!
      ctx.fillStyle = background
      ctx.fillRect(0, 0, 720, 480)
      ctx.fillStyle = accent
      ctx.fillRect(348, 142, 24, 230)
      ctx.beginPath()
      ctx.moveTo(302, 105)
      ctx.lineTo(418, 105)
      ctx.lineTo(470, 240)
      ctx.lineTo(250, 240)
      ctx.closePath()
      ctx.fill()
      ctx.beginPath()
      ctx.ellipse(360, 370, 98, 14, 0, 0, Math.PI * 2)
      ctx.fill()
      return canvas.toDataURL('image/png').split(',')[1]!
    }, { background, accent })
    const bytes = Buffer.from(image, 'base64')
    const digest = createHash('sha256').update(bytes).digest('hex')
    const uploaded = await page.request.post('/api/v1/uploads', {
      data: bytes, headers: { 'Content-Type': 'image/png', 'X-Content-Sha256': digest, Origin: base,
        'X-CSRF-Token': csrf, 'Idempotency-Key': randomUUID(), Accept: 'application/json' },
    })
    expect(uploaded.status()).toBe(201)
    const { data: { uploadId } } = await uploaded.json()
    const mutation = { origin: base, csrf }
    const path = `/items/${seed.lamp}/media`
    const gallery = await wire<{ attachmentId: string; version: number }>(page.request, path, {
      ...mutation, method: 'POST', status: 201,
      data: { placeId, expectedVersion: 1, uploadId, role: 'gallery', filename: placeId ? '本库位灯具.png' : '全局灯具.png' },
    })
    const layout = await wire<{ cover: { id: string } }>(page.request, `${path}/layout`, {
      ...mutation, method: 'PUT',
      data: { placeId, expectedVersion: gallery.version, coverAttachmentId: gallery.attachmentId, galleryAttachmentIds: [gallery.attachmentId] },
    })
    const jobs = await connectFixtureDb()
    try {
      const { rows } = await jobs.query<{ outbox_id: string }>(
        'SELECT outbox_id::text FROM kufang.m4_media_derivation WHERE original_digest = $1 ORDER BY profile', [digest])
      expect(rows).toHaveLength(2)
      for (const job of rows) await runFixtureWorker(job.outbox_id)
    } finally {
      await jobs.end()
    }
    photos.push({ cover: layout.cover.id, gallery: gallery.attachmentId })
  }
  return { seed, draft, cutoff: receipt.effectiveAt, global: photos[0]!, local: photos[1]! }
}

function observeViewer(page: Page) {
  const reads: string[] = []
  const previews: string[] = []
  page.on('request', request => {
    const url = new URL(request.url())
    if (/\/operator\/items\/[^/]+\/images$/.test(url.pathname)) reads.push(url.pathname + url.search)
    if (/\/attachments\/[^/]+\/preview$/.test(url.pathname)) previews.push(url.pathname.split('/').at(-2)!)
  })
  return { reads, previews }
}

async function checkOverlay(page: Page, dialog: Locator, surfaces: string[], name: string) {
  await expect(dialog).toBeVisible()
  await expect.poll(() => dialog.evaluate((element, selectors) => {
    const chrome = selectors.map(selector => document.querySelector(selector)!).filter(Boolean)
    const layer = getComputedStyle(document.documentElement).getPropertyValue('--layer-overlay').trim()
    const overlays = [...document.querySelectorAll('[class*="--layer-overlay"]')]
      .filter(node => getComputedStyle(node).zIndex === layer && node.getBoundingClientRect().width > 0)
    const hits = chrome.map(node => {
      const rect = node.getBoundingClientRect()
      const x = Math.max(1, rect.left + Math.min(rect.width / 2, 30))
      const y = Math.max(1, Math.min(innerHeight - 2, rect.top + rect.height / 2))
      const hit = document.elementFromPoint(x, y)
      return { intercepted: overlays.some(overlay => overlay === hit || overlay.contains(hit)),
        behind: (Number(getComputedStyle(node).zIndex) || 0) < Number(layer),
        sticky: ['sticky', 'fixed'].includes(getComputedStyle(node).position) }
    })
    return { portal: !element.closest(selectors.join(',')), content: getComputedStyle(element).zIndex === layer,
      scrim: overlays.some(node => getComputedStyle(node).position === 'fixed' && node.getBoundingClientRect().height >= innerHeight),
      locked: [document.documentElement, document.body].some(node => getComputedStyle(node).overflowY === 'hidden'),
      hits }
  }, surfaces)).toEqual({ portal: true, content: true, scrim: true, locked: true,
    hits: surfaces.map(() => ({ intercepted: true, behind: true, sticky: true })) })
  await expect.poll(() => dialog.evaluate(element => element.contains(document.activeElement))).toBe(true)
  for (let tab = 0; tab < 4; tab++) {
    await page.keyboard.press(tab % 2 ? 'Shift+Tab' : 'Tab')
    await expect.poll(() => dialog.evaluate(element => element.contains(document.activeElement))).toBe(true)
  }
  const { violations } = await new AxeBuilder({ page }).analyze()
  expect(violations.filter(issue => ['serious', 'critical'].includes(issue.impact ?? ''))).toEqual([])
  const path = test.info().outputPath(`${name}.png`)
  await page.screenshot({ path, animations: 'disabled' })
  await test.info().attach(name, { path, contentType: 'image/png' })
}

async function swipe(page: Page, target: Locator, dx: number, dy: number) {
  const box = (await target.boundingBox())!
  const start = { x: Math.round(box.x + box.width / 2), y: Math.round(box.y + box.height / 2), id: 0 }
  const cdp = await page.context().newCDPSession(page)
  try {
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [start] })
    for (const step of [0.25, 0.5, 0.75, 1]) {
      await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [
        { x: start.x + dx * step, y: start.y + dy * step, id: start.id },
      ] })
    }
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] })
  } finally {
    await cdp.detach()
  }
}

test('M8-05 stock viewer opens lazily from table, list and cards above sticky chrome', async ({ page, baseURL, isMobile }) => {
  const { seed, local, global } = await seedPhotos(page, baseURL)
  const { reads, previews } = observeViewer(page)
  await page.goto(`/browse/stock?profile=operator&placeId=${seed.origin}`)
  const cover = page.getByRole('button', { name: `查看封面：${lampName}`, exact: true })
  const dialog = page.getByRole('dialog', { name: lampName, exact: true })
  const stage = dialog.locator('[data-item-image-stage]')
  const chrome = ['.site-header', '.browse-toolbar', ...(isMobile ? ['.operator-nav'] : [])]
  const previous = dialog.getByRole('button', { name: '上一张' })
  const next = dialog.getByRole('button', { name: '下一张' })
  for (const [index, layout] of ['表格', '列表', '卡片'].entries()) {
    await page.getByRole('tab', { name: layout, exact: true }).click()
    await expect(cover.locator('img')).toBeVisible()
    expect(reads).toHaveLength(index)
    await cover.click()
    await expect(dialog.getByRole('img', { name: `${lampName}的图片` })).toBeVisible()
    await expect(dialog.getByText('1 / 4', { exact: true })).toBeVisible()
    await expect(previous).toBeDisabled()
    expect(reads.at(-1)).toBe(`/api/v1/operator/items/${seed.lamp}/images?placeId=${seed.origin}`)
    expect(previews.at(-1)).toBe(local.cover)
    if (index === 0) {
      await checkOverlay(page, dialog, chrome, 'item-image-viewer')
      await page.keyboard.press('ArrowLeft')
      if (isMobile) await swipe(page, stage, 70, 0)
      expect(previews).toEqual([local.cover])
      await next.click()
      await expect(dialog.getByText('2 / 4', { exact: true })).toBeVisible()
      await page.keyboard.press('ArrowRight')
      await expect(dialog.getByText('3 / 4', { exact: true })).toBeVisible()
      if (isMobile) {
        await swipe(page, stage, 5, 66)
        await expect(dialog.getByText('3 / 4', { exact: true })).toBeVisible()
        await swipe(page, stage, -70, 0)
      } else {
        await page.keyboard.press('ArrowRight')
      }
      await expect(dialog.getByText('4 / 4', { exact: true })).toBeVisible()
      await expect(next).toBeDisabled()
      await page.keyboard.press('ArrowRight')
      if (isMobile) await swipe(page, stage, -70, 0)
      await expect.poll(() => previews).toEqual([local.cover, local.gallery, global.cover, global.gallery])
    }
    await page.keyboard.press('Escape')
    await expect(dialog).toBeHidden()
    await expect(cover).toBeFocused()
  }

  const filter = page.getByRole('button', { name: '筛选', exact: true })
  await filter.click()
  const slideover = page.getByRole('dialog', { name: '筛选库存' })
  await checkOverlay(page, slideover, chrome, 'filter-slideover')
  const cutoffMode = slideover.getByLabel('截止方式')
  await cutoffMode.click()
  await page.getByRole('option', { name: '按纽约时间' }).click()
  await expect(slideover.getByRole('listbox')).toBeHidden()
  await expect(cutoffMode).toBeFocused()
  await page.keyboard.press('Escape')
  await expect(slideover).toBeHidden()
  await expect(filter).toBeFocused()
})

test('M8-05 detail, historical detail, dashboard and picker use the shared viewer', async ({ page, baseURL, isMobile }) => {
  const { seed, draft, cutoff, local } = await seedPhotos(page, baseURL)
  const { reads, previews } = observeViewer(page)
  const dialog = page.getByRole('dialog', { name: lampName, exact: true })
  const path = `/items/${seed.lamp}?placeId=${seed.origin}`
  await page.goto(path)
  const gallery = page.getByRole('button', { name: '查看图片：本库位灯具.png' })
  await expect(gallery).toBeVisible()
  expect(reads).toEqual([])
  expect(previews).toEqual([])
  // Let a request resolve after closing the viewer. No metadata or bytes may paint in the next session.
  const listUrl = (url: URL) => url.pathname === `/api/v1/operator/items/${seed.lamp}/images`
  let releaseList = () => {}
  const waiting = new Promise<void>(resolve => { releaseList = resolve })
  await page.route(listUrl, async route => {
    await waiting
    await route.fulfill({ json: { data: { itemId: seed.lamp, images: [] } } }).catch(() => {})
  }, { times: 1 })
  await gallery.click()
  await expect.poll(() => reads.length).toBe(1)
  await page.keyboard.press('Escape')
  await expect(gallery).toBeFocused()
  releaseList()
  expect(previews).toEqual([])

  await gallery.click()
  await expect(dialog.getByText('2 / 4', { exact: true })).toBeVisible()
  await expect(dialog.getByRole('img')).toBeVisible()
  expect(previews).toEqual([local.gallery])
  await page.keyboard.press('Escape')
  await expect(gallery).toBeFocused()
  await page.goto(`${path}&asOf=${encodeURIComponent(cutoff)}`)
  await expect(page.getByRole('link', { name: '图库与附件' })).toHaveCount(0)
  await expect(page.getByRole('link', { name: '编辑物品资料' })).toHaveCount(0)
  await page.getByRole('button', { name: `查看封面：${lampName}` }).click()
  await expect(dialog.getByText('1 / 4', { exact: true })).toBeVisible()

  await page.goto('/dashboard')
  const dashboardCover = page.getByRole('button', { name: '查看封面：物品图片', exact: true })
  await dashboardCover.first().click()
  const dashboardViewer = page.getByRole('dialog', { name: '物品图片', exact: true })
  await expect(dashboardViewer.getByRole('img')).toBeVisible()
  expect(previews.at(-1)).toBe(local.cover)
  await page.goto(`/drafts/${draft.id}`)
  const trigger = page.getByRole('button', { name: lampName, exact: true })
  await trigger.click()
  const picker = page.getByRole('dialog', { name: '选择入库物品' })
  await checkOverlay(page, picker, ['.site-header'], isMobile ? 'receipt-picker-drawer' : 'receipt-picker-modal')
  const search = picker.getByRole('textbox', { name: '按名称或编码搜索物品' })
  await search.fill(`SYN-LAMP-${seed.tag.toUpperCase()}`)
  const pickerCover = picker.getByRole('button', { name: `查看封面：${lampName}`, exact: true })
  await pickerCover.click()
  await expect(dialog.getByRole('img')).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(dialog).toBeHidden()
  await expect(picker).toBeVisible()
  await expect(pickerCover).toBeFocused()
  const choice = picker.getByRole('list', { name: '物品搜索结果' }).getByRole('button', { name: /SYN-LAMP/ })
  await expect(choice).toBeVisible()
  await search.press('ArrowDown')
  await expect(choice).toBeFocused()
  await page.keyboard.press('Escape')
  await expect(picker).toBeHidden()
  await expect(trigger).toBeFocused()

  await page.goto('/counts/new')
  await page.getByRole('checkbox', { name: /合成起始库位/ }).check()
  await page.getByRole('button', { name: '开始盘点' }).click()
  const countCover = page.getByRole('list', { name: '盘点录入明细' }).getByRole('button', { name: `查看封面：${lampName}` })
  await countCover.click()
  await expect(dialog.getByRole('img')).toBeVisible()
  expect(previews.at(-1)).toBe(local.cover)
  await page.keyboard.press('Escape')
  await expect(countCover).toBeFocused()

  if (!isMobile) {
    // Exercise the production drawer branch with the full desktop viewport.
    await page.addInitScript(() => {
      const match = window.matchMedia.bind(window)
      window.matchMedia = query => {
        const result = match(query)
        if (query === '(max-width: 599px)') Object.defineProperty(result, 'matches', { value: true })
        return result
      }
    })
    await page.goto(`/drafts/${draft.id}`)
    await trigger.click()
    await expect(picker).toHaveAttribute('data-vaul-drawer', '')
    await checkOverlay(page, picker, ['.site-header'], 'receipt-picker-drawer')
    await page.keyboard.press('Escape')
    await expect(picker).toBeHidden()
    await expect(trigger).toBeFocused()
  }
})

test('M8-05 pending previews and late detach cannot leave stale viewer bytes', async ({ page, baseURL }) => {
  const { seed, local, global } = await seedPhotos(page, baseURL)
  const { reads, previews } = observeViewer(page)
  const target = `/operator/items/${seed.lamp}/images`
  const url = (id: string) => `/api/v1/attachments/${id}/preview`
  await page.goto(`/browse/stock?profile=operator&placeId=${seed.origin}`)
  const cover = page.getByRole('button', { name: `查看封面：${lampName}`, exact: true })
  const dialog = page.getByRole('dialog', { name: lampName, exact: true })
  const retry = dialog.getByRole('button', { name: '重试', exact: true })
  await page.route(`**/api/v1${target}?*`, route => route.fulfill({ status: 503, json: { error: { code: 'RETRYABLE' } } }), { times: 1 })
  await page.route(`**${url(local.cover)}`, route => route.fulfill({ status: 409, json: { error: { code: 'FILE_PENDING' } } }), { times: 1 })
  await cover.click()
  await expect(dialog.getByText('无法加载图片列表')).toBeVisible()
  expect(previews).toEqual([])
  await retry.click()
  await expect(dialog.getByText('图片预览处理中')).toBeVisible()
  expect(previews).toEqual([local.cover])
  await retry.click()
  await expect(dialog.getByRole('img')).toBeVisible()

  const db = await connectFixtureDb()
  try {
    await db.query('UPDATE kufang.attachment SET detached = true WHERE id = $1', [local.gallery])
    await dialog.getByRole('button', { name: '下一张' }).click()
    await expect(dialog.getByText('图片不可用')).toBeVisible()
    await expect(dialog.getByRole('img')).toHaveCount(0)
    expect(previews).toEqual([local.cover, local.cover, local.gallery])
    expect(reads).toHaveLength(4)
    await dialog.getByRole('button', { name: '下一张' }).click()
    await expect(dialog.getByRole('img')).toBeVisible()
    expect(previews.at(-1)).toBe(global.cover)
    await page.keyboard.press('Escape')
    await expect(dialog).toBeHidden()

    await db.query('UPDATE kufang.attachment SET detached = true WHERE id = $1', [local.cover])
    await cover.click()
    await expect(dialog.getByText('1 / 2', { exact: true })).toBeVisible()
    await expect(dialog.getByRole('img')).toBeVisible()
    expect(previews.at(-1)).toBe(global.cover)
    await page.keyboard.press('Escape')

    await db.query('UPDATE kufang.attachment SET detached = true WHERE id = ANY($1)', [[global.cover, global.gallery]])
    const beforeEmpty = previews.length
    await cover.click()
    await expect(dialog.getByText('没有可查看的图片')).toBeVisible()
    expect(previews).toHaveLength(beforeEmpty)
  } finally {
    await db.end()
  }
})
