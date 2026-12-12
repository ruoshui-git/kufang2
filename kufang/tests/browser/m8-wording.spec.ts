import { readFile } from 'node:fs/promises'
import { resolve } from 'node:path'
import AxeBuilder from '@axe-core/playwright'
import { expect, type Page } from '@playwright/test'
import { test } from './worker-fixture.ts'
import { connectFixtureDb, fixtureOrigin, seedScenario, wire } from './fixtures.ts'
import { documentTitle } from '../../resources/js/documentLabels.ts'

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
  const path = test.info().outputPath(`${name}.png`)
  await page.screenshot({ path, fullPage: true, animations: 'disabled' })
  await test.info().attach(name, { path, contentType: 'image/png' })
}

test('M8-07 browser title mapping covers every glossary document kind', () => {
  const names: Record<string, string> = {
    receipt: '入库单', issue: '出库单', distribution: '出库单', transfer: '调拨单', checkout: '借出单',
    settle: '归还结算单', settlement: '归还结算单', count: '盘点单', damage: '损坏登记单', repair: '修复单',
    dispose: '处置单', loss: '盘亏单', stock_loss: '盘亏单', reverse: '撤销单', correction: '更正单',
    provenance: '补充说明单', custody_recovery: '收回单', opening: '期初单', opening_declaration: '期初单',
  }
  for (const [kind, expected] of Object.entries(names)) expect(documentTitle(kind), kind).toBe(expected)
  expect(documentTitle('unknown')).toBe('业务单据')
})

test('M8-07 display audit keeps legacy print literals behind transformed renderers', async () => {
  const root = resolve(import.meta.dirname, '../..')
  const files = [
    'resources/js/pages/EventDetail.vue',
    'resources/js/pages/DraftReview.vue', 'resources/js/pages/CountReview.vue',
    'resources/js/pages/MovementDraft.vue', 'resources/js/pages/ApprovalReview.vue',
    'resources/js/pages/AdminPlaces.vue', 'resources/js/pages/OperatorTrace.vue',
    'resources/js/pages/LoanDetail.vue', 'resources/js/components/ReceiptEditor.vue',
    'resources/js/pages/LoanSettlement.vue', 'resources/js/components/SettlementEditor.vue',
    'resources/js/components/reports/DashboardPreview.vue',
    'resources/js/components/IntakeEvidenceList.vue', 'resources/js/components/LoanHistory.vue',
    'resources/js/components/CorrectionEditor.vue', 'resources/js/components/media/EventMedia.vue',
    'resources/js/locale.ts', 'resources/js/movement.ts', 'resources/js/documentLabels.ts',
    'app/Http/OperatorResourceEndpoints.php',
  ]
  for (const file of files) expect(await readFile(resolve(root, file), 'utf8'), file).not.toContain('凭证')
  // These are deliberately frozen DTO / old queued payload literals. The browser and PDF
  // presentation boundaries resolve type and known captions without modifying the payload.
  expect(await readFile(resolve(root, 'resources/js/pages/PrintableRecord.vue'), 'utf8')).toContain("label === '原始凭证' ? '原始单据' : label")
  expect(await readFile(resolve(root, 'app/Domain/Print/PrintRecords.php'), 'utf8')).toContain('原始凭证')
  expect(await readFile(resolve(root, 'app/Domain/Print/render.py'), 'utf8')).toContain('if label == "原始凭证"')
  expect(await readFile(resolve(root, 'tests/browser/synthetic-server.ts'), 'utf8')).toContain("title: '业务凭证'")
})

test('M8-07 event, browser print, and draft use glossary labels at both owner viewports', async ({ page, baseURL }) => {
  const { seed, receipt, draft } = await seedScenario(fixtureOrigin(baseURL), false)
  await login(page, seed.principal)
  await page.goto(`/events/${receipt.eventId}`)
  await expect(page.getByRole('heading', { name: `入库单 ${receipt.eventId}` })).toBeVisible()
  await expect(page.getByRole('link', { name: '打印单据' })).toBeVisible()
  await expect(page.getByText('凭证', { exact: false })).toHaveCount(0)
  await capture(page, 'm8-event')

  await page.goto(`/events/${receipt.eventId}/print`)
  await expect(page.getByRole('heading', { name: `入库单 ${receipt.eventId}` })).toBeVisible()
  await expect(page.getByRole('region', { name: '单据明细' })).toBeVisible()
  await expect(page.getByRole('button', { name: '打印单据' })).toBeVisible()
  await capture(page, 'm8-browser-print')

  await page.goto(`/drafts/${draft.id}`)
  await expect(page.getByText('打印单据', { exact: true })).toHaveCount(0)
  await expect(page.locator('body')).not.toContainText('凭证')
  await capture(page, 'm8-draft')

  const db = await connectFixtureDb()
  try {
    await db.query("INSERT INTO kufang.capability SELECT $1,'attach',place::uuid,'direct' FROM unnest(ARRAY[$2,$3]) AS place", [seed.principal.accountId, seed.origin, seed.countPlace])
  } finally {
    await db.end()
  }
  expect(await wire<{ canEdit: boolean }>(page.request, `/events/${receipt.eventId}/media`)).toMatchObject({ canEdit: true })
  await page.goto(`/events/${receipt.eventId}`)
  const input = page.getByLabel('添加补充附件', { exact: true })
  await input.setInputFiles({ name: '合成说明.txt', mimeType: 'text/plain', buffer: Buffer.from('synthetic attachment') })
  await page.getByRole('button', { name: '上传附件', exact: true }).click()
  await expect(page.getByRole('heading', { name: '单据附件' })).toBeVisible()
  await expect(page.getByText('合成说明.txt')).toBeVisible()
  await capture(page, 'm8-media-caption')
})
