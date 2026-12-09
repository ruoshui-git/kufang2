import { createHash, randomUUID } from 'node:crypto'
import { crc32, deflateSync } from 'node:zlib'
import AxeBuilder from '@axe-core/playwright'
import { expect, type Page } from '@playwright/test'
import { test } from './worker-fixture.ts'
import type { ItemMediaData } from '../../resources/js/media.ts'
import { connectFixtureDb, fixtureOrigin, pdfFixture, runFixtureWorker, seedScenario, synthetic, wire } from './fixtures.ts'

test.skip(synthetic, 'M4 media requires the native disposable application.')

function png(color: number) {
  const chunk = (name: string, data: Buffer) => {
    const content = Buffer.concat([Buffer.from(name), data])
    const size = Buffer.alloc(4)
    const crc = Buffer.alloc(4)
    size.writeUInt32BE(data.length)
    crc.writeUInt32BE(crc32(content))
    return Buffer.concat([size, content, crc])
  }
  const header = Buffer.alloc(13)
  header.writeUInt32BE(8, 0)
  header.writeUInt32BE(3, 4)
  header[8] = 8
  header[9] = 2
  const rows = Buffer.alloc(3 * 25, color)
  for (let i = 0; i < 3; i++) rows[i * 25] = 0
  return Buffer.concat([Buffer.from('89504e470d0a1a0a', 'hex'), chunk('IHDR', header),
    chunk('tEXt', Buffer.from(`Fixture\0${randomUUID()}`)), chunk('IDAT', deflateSync(rows)), chunk('IEND', Buffer.alloc(0))])
}

async function login(page: Page, actor: { login: string; password: string }) {
  await page.goto('/login')
  await page.getByLabel('账号').fill(actor.login)
  await page.getByLabel('密码').fill(actor.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/dashboard$/)
}

async function capture(page: Page, name: string) {
  const results = await new AxeBuilder({ page }).analyze()
  expect(results.violations.filter(rule => rule.impact === 'serious' || rule.impact === 'critical')).toEqual([])
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  await page.screenshot({ path: test.info().outputPath(`${name}.png`), fullPage: true })
}

async function grantMedia(account: string) {
  const db = await connectFixtureDb()
  try {
    await db.query("INSERT INTO kufang.capability (account_id,name,mode) VALUES ($1,'catalog_write','direct'),($1,'attach','direct'),($1,'correct','direct')", [account])
  } finally {
    await db.end()
  }
}

async function add(page: Page, label: string, name: string, mimeType: string, buffer: Buffer) {
  const input = page.getByLabel(label, { exact: true })
  await input.setInputFiles({ name, mimeType, buffer })
  await page.locator('form').filter({ has: input }).getByRole('button', { name: '上传附件', exact: true }).click()
  await expect(page.getByText(name, { exact: true })).toBeVisible()
}

async function generate(original: Buffer) {
  const db = await connectFixtureDb()
  try {
    const digest = createHash('sha256').update(original).digest('hex')
    const jobs = await db.query<{ outbox_id: string }>(
      'SELECT outbox_id::text FROM kufang.m4_media_derivation WHERE original_digest = $1 ORDER BY profile', [digest])
    expect(jobs.rows).toHaveLength(2)
    for (const job of jobs.rows) await runFixtureWorker(job.outbox_id)
  } finally {
    await db.end()
  }
}

test('stages and attaches an upload that takes longer than the retry budget', async ({ page, baseURL }) => {
  const { seed } = await seedScenario(fixtureOrigin(baseURL), false)
  await grantMedia(seed.principal.accountId)
  await login(page, seed.principal)
  const scoped = `/items/${seed.lamp}/media?placeId=${seed.origin}`
  await page.goto(scoped)
  let attempts = 0
  await page.route('**/api/v1/uploads', async (route) => {
    attempts++
    await new Promise(resolve => setTimeout(resolve, 10_500))
    await route.continue()
  })

  const filename = '慢速上传.png'
  const image = png(82)
  const input = page.getByLabel('添加图片或附件', { exact: true })
  await input.setInputFiles({ name: filename, mimeType: 'image/png', buffer: image })
  await page.locator('form').filter({ has: input }).getByRole('button', { name: '上传附件', exact: true }).click()
  await expect(page.getByText(filename, { exact: true })).toBeVisible({ timeout: 16_000 })

  const { scopes: [scope] } = await wire<ItemMediaData>(page.request, scoped)
  expect(attempts).toBe(1)
  expect(scope.gallery.map(file => file.filename)).toEqual([filename])
  expect(await (await page.request.get(scope.gallery[0].originalUrl)).body()).toEqual(image)
})

test('choose and reorder gallery images, retain a cover, then reauthorize browser back', async ({ page, baseURL }) => {
  const { seed } = await seedScenario(fixtureOrigin(baseURL), false)
  await grantMedia(seed.principal.accountId)
  await login(page, seed.principal)
  const path = `/items/${seed.lamp}/media`
  const scoped = `${path}?placeId=${seed.origin}`
  await page.goto(scoped)
  const images = [png(41), png(142)]
  await add(page, '添加图片或附件', '合成一.png', 'image/png', images[0])
  await add(page, '添加图片或附件', '合成二.png', 'image/png', images[1])
  const gallery = page.getByRole('list', { name: '图片库' }).getByRole('listitem')
  await gallery.nth(1).getByRole('button', { name: '上移' }).click()
  await expect(gallery.first()).toContainText('合成二.png')
  await gallery.first().getByRole('button', { name: '设为封面' }).click()
  await expect(page.getByRole('heading', { name: '封面', exact: true })).toBeVisible()
  const { scopes: [scope] } = await wire<ItemMediaData>(page.request, scoped)
  expect(scope.gallery.map(file => file.filename)).toEqual(['合成二.png', '合成一.png'])
  expect(scope.cover?.id).not.toBe(scope.gallery[0].id)
  const original = await page.request.get(scope.cover!.originalUrl)
  expect(await original.body()).toEqual(images[1])
  await gallery.first().getByRole('button', { name: '预览' }).click()
  await expect(gallery.first().getByRole('status', { name: '' })).toHaveCount(0)
  await expect(gallery.first().getByText('正在生成预览，请稍后重试。')).toBeVisible()
  await generate(images[1])
  await gallery.first().getByRole('button', { name: '重试预览' }).click()
  await expect(gallery.first().getByRole('img', { name: '合成二.png' })).toBeVisible()
  expect(await gallery.first().getByRole('img', { name: '合成二.png' }).evaluate((image: HTMLImageElement) => image.naturalWidth / image.naturalHeight)).toBeCloseTo(8 / 3)
  await capture(page, 'media-gallery')
  await page.getByRole('button', { name: '清除封面' }).click()
  await page.getByText('保留的封面', { exact: true }).click()
  const retained = await wire<ItemMediaData>(page.request, scoped)
  expect(retained.scopes[0].retained[0].id).toBe(scope.cover?.id)
  expect(await (await page.request.get(retained.scopes[0].retained[0].originalUrl)).body()).toEqual(images[1])
  await page.goto('/browse/stock?profile=operator')
  const db = await connectFixtureDb()
  try {
    await db.query("INSERT INTO kufang.capability (account_id,name,place_id,mode) VALUES ($1,'read',$2,'deny')", [seed.principal.accountId, seed.origin])
  } finally {
    await db.end()
  }
  await page.goBack()
  await expect(page).toHaveURL(new URL(scoped, baseURL).href)
  await expect(page.getByRole('heading', { name: '无法打开页面' })).toBeVisible()
  await expect(page.getByRole('alert')).toHaveText('该内容不存在或您无权查看。')
  await expect(page.getByText('合成一.png', { exact: true })).toHaveCount(0)
  await expect(page.getByText('合成二.png', { exact: true })).toHaveCount(0)
  expect((await page.request.get(retained.scopes[0].retained[0].originalUrl)).status()).toBe(404)
})

test('preview an operation PDF and literal text, then detach optional evidence', async ({ page, baseURL }) => {
  const { seed, receipt } = await seedScenario(fixtureOrigin(baseURL), false)
  await grantMedia(seed.principal.accountId)
  await login(page, seed.principal)
  const downloaded: string[] = []
  await page.route('https://example.invalid/**', route => {
    downloaded.push(route.request().url())
    return route.abort()
  })
  await page.goto(`/events/${receipt.eventId}`)
  await add(page, '添加补充附件', '合成说明.pdf', 'application/pdf', pdfFixture())
  const payload = '<b>合成文本</b>'
  await add(page, '添加补充附件', '合成记录.txt', 'text/plain', Buffer.from(payload))
  const document = page.getByRole('listitem').filter({ has: page.getByText('合成说明.pdf', { exact: true }) })
  const literal = page.getByRole('listitem').filter({ has: page.getByText('合成记录.txt', { exact: true }) })
  await document.getByRole('button', { name: '预览' }).click()
  await expect(document.getByRole('img', { name: 'PDF 第 1 页' })).toBeVisible()
  await expect(document.locator('iframe, object, embed')).toHaveCount(0)
  await expect(document.getByRole('link')).toHaveCount(1)
  expect(downloaded).toEqual([])
  await literal.getByRole('button', { name: '预览' }).click()
  await expect(literal.locator('pre')).toHaveText(payload)
  await expect(literal.locator('pre b')).toHaveCount(0)
  await capture(page, 'media-event-evidence')
  const textUrl = await literal.getByRole('link', { name: '下载原件 合成记录.txt' }).getAttribute('href')
  page.once('dialog', dialog => dialog.accept())
  await literal.getByRole('button', { name: '移除' }).click()
  await expect(page.getByText('合成记录.txt', { exact: true })).toHaveCount(0)
  expect((await page.request.get(textUrl!)).status()).toBe(404)
})

const uploadOutcomes = [
  { label: 'retries one upload and attaches the original bytes', attempts: 2, status: 503, code: 'RETRYABLE', after: '1', saved: true },
  { label: 'shows the retryable error after four attempts', attempts: 4, status: 503, code: 'RETRYABLE' },
  { label: 'shows a permanent upload error without a retry', attempts: 1, status: 413, code: 'LIMIT' },
  { label: 'stops when Retry-After exceeds its deadline', attempts: 1, status: 503, code: 'RETRYABLE', after: '11' },
] as const

for (const scenario of uploadOutcomes) {
  test(`D-074 ${scenario.label}`, async ({ page, baseURL }) => {
    const { seed } = await seedScenario(fixtureOrigin(baseURL), false)
    await grantMedia(seed.principal.accountId)
    await login(page, seed.principal)
    const scoped = `/items/${seed.lamp}/media?placeId=${seed.origin}`
    await page.goto(scoped)
    const image = scenario.code !== 'LIMIT'
    const bytes = image ? png(91) : Buffer.from('Synthetic attachment')
    const name = image ? '合成重试.png' : '合成限制.txt'
    const uploads: { key: string; digest: string; bytes: Buffer | null; at: number }[] = []
    const saved = 'saved' in scenario && scenario.saved
    await page.route(image ? '**/api/v1/uploads' : '**/api/v1/media/uploads', async route => {
      const request = route.request()
      uploads.push({
        key: request.headers()['idempotency-key'],
        digest: request.headers()['x-content-sha256'],
        bytes: request.postDataBuffer(),
        at: performance.now(),
      })
      if (saved && uploads.length === scenario.attempts) return route.continue()
      await route.fulfill({
        status: scenario.status,
        headers: 'after' in scenario ? { 'Retry-After': scenario.after } : {},
        json: { error: { code: scenario.code, field: null } },
      })
    })
    const input = page.getByLabel('添加图片或附件', { exact: true })
    const form = page.locator('form').filter({ has: input })
    await input.setInputFiles({ name, mimeType: image ? 'image/png' : 'text/plain', buffer: bytes })
    await form.getByRole('button', { name: '上传附件', exact: true }).click()
    if (saved) {
      await expect(page.getByText(name, { exact: true })).toBeVisible()
      await expect(form.getByRole('alert')).toHaveCount(0)
      const { scopes: [scope] } = await wire<ItemMediaData>(page.request, scoped)
      expect(scope.gallery.map(file => file.filename)).toEqual([name])
      expect(await (await page.request.get(scope.gallery[0].originalUrl)).body()).toEqual(bytes)
      expect(uploads[1].at - uploads[0].at).toBeGreaterThanOrEqual(950)
    } else {
      await expect(form.getByRole('alert')).toHaveText(scenario.code === 'LIMIT'
        ? '文件超出大小限制。照片和 PDF 最大 16 MB，文本最大 1 MB。'
        : '服务器暂时无法完成请求，请使用相同的内容重试。')
      await expect(form.getByRole('button', { name: '上传附件', exact: true })).toBeEnabled()
      await expect(page.getByText(name, { exact: true })).toHaveCount(0)
    }
    expect(uploads).toHaveLength(scenario.attempts)
    expect(uploads[0].key).toMatch(/^[a-f0-9-]{36}$/)
    for (const upload of uploads) {
      expect(upload.bytes).toEqual(bytes)
      expect(upload.key).toBe(uploads[0].key)
      expect(upload.digest).toBe(createHash('sha256').update(bytes).digest('hex'))
      expect(upload.at - uploads[0].at).toBeLessThan(10_000)
    }
  })
}
