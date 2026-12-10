import { createHash } from 'node:crypto'
import { readFile } from 'node:fs/promises'
import AxeBuilder from '@axe-core/playwright'
import { expect, type Page } from '@playwright/test'
import { test } from './worker-fixture.ts'
import { connectFixtureDb, fixtureOrigin, runFixtureWorker, seedScenario, synthetic, wire } from './fixtures'
import type { ExportJob } from '../../resources/js/exportJobs'
import type { LoginResult } from '../../resources/js/wire'

test.skip(synthetic, 'M4 export acceptance uses the native app and worker.')

async function signIn(page: Page, actor: { login: string; password: string }) {
  await page.goto('/login')
  await page.getByLabel('账号').fill(actor.login)
  await page.getByLabel('密码').fill(actor.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).not.toHaveURL(/\/login$/)
  return page.evaluate(() => JSON.parse(sessionStorage.getItem('kufang.csrf') ?? 'null') as LoginResult)
}

async function runExport(id: string) {
  const db = await connectFixtureDb()
  try {
    const result = await db.query<{ id: string }>('SELECT outbox_id::text AS id FROM kufang.m4_export_job WHERE id = $1', [id])
    expect(result.rows).toHaveLength(1)
    await runFixtureWorker(result.rows[0]!.id)
  } finally {
    await db.end()
  }
}

async function checkPage(page: Page, filename: string) {
  const result = await new AxeBuilder({ page }).analyze()
  expect(result.violations.filter(violation => ['critical', 'serious'].includes(violation.impact ?? ''))).toEqual([])
  await page.screenshot({ path: test.info().outputPath(filename), fullPage: true })
}

test('queues the browser selection, restores progress from the list, and downloads verified CSVs', async ({ page, baseURL }, info) => {
  test.skip(info.project.name === 'mobile', 'D-012 exempts exports from phone acceptance.')
  const origin = fixtureOrigin(baseURL)
  const { seed, receipt } = await seedScenario(origin, false)
  await signIn(page, seed.principal)
  await page.goto(`/browse/stock?placeId=${seed.origin}&asOf=${encodeURIComponent(receipt.effectiveAt)}`)
  await page.getByRole('button', { name: '预览导出' }).click()
  await expect(page.getByText('可导出范围', { exact: true })).toBeVisible()
  const cutoff = /\d{4}-\d{2}-\d{2} \d{2}:\d{2}(?::\d{2})?(?: UTC-0[45]:00)?（纽约时间）/
  const section = page.getByRole('region', { name: '导出' })
  const headingTime = section.locator('time')
  await expect.soft(headingTime).toHaveText(cutoff)
  await expect.soft(section.locator('dt').filter({ hasText: /^生效截止$/ }).locator('+ dd')).toHaveText(cutoff)
  await expect(headingTime).toHaveAttribute('datetime', receipt.effectiveAt)
  const preview = page.getByRole('table', { name: '导出明细首页' })
  await expect(preview.getByRole('columnheader', { name: '物品名称' })).toBeVisible()
  await page.getByLabel('文件格式').selectOption('csv')
  await page.getByRole('button', { name: '生成导出文件' }).click()
  await expect(page).toHaveURL(/\/exports\/[\da-f-]{36}$/)
  const id = page.url().split('/').at(-1)!
  await expect(page.getByRole('status')).toContainText('等待生成')
  await page.getByRole('link', { name: '返回导出任务' }).click()
  await expect(page).toHaveURL(/\/exports$/)
  await page.reload()
  await page.getByRole('link', { name: new RegExp(id.slice(0, 8)) }).click()
  await expect(page.getByRole('status')).toContainText('等待生成')
  await runExport(id)
  await expect(page.getByRole('status')).toContainText('可下载')
  const job = await wire<ExportJob>(page.request, `/exports/${id}`)
  for (const [name, digest] of [['下载导出文件', job.manifest?.digest], ['下载汇总 CSV', job.manifest?.summaryDigest]] as const) {
    const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('link', { name }).click()])
    const path = await download.path()
    const bytes = await readFile(path)
    expect(createHash('sha256').update(bytes).digest('hex')).toBe(digest)
    expect(bytes.toString('utf8')).toContain(name === '下载导出文件' ? '"物品名称"' : '"总计"')
  }
  await checkPage(page, 'export-ready.png')
})

test('restores a failed export after a new login and retries as a new job', async ({ page, baseURL }, info) => {
  test.skip(info.project.name === 'mobile', 'D-012 exempts exports from phone acceptance.')
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  const login = await signIn(page, seed.principal)
  const job = await wire<{ id: string }>(page.request, '/exports', {
    method: 'POST', origin, csrf: login.csrfToken, status: 202,
    data: { view: 'stock', query: { placeId: seed.origin }, format: 'pdf' },
  })
  const db = await connectFixtureDb()
  try {
    await db.query('DELETE FROM kufang.auth_session WHERE account_id = $1', [seed.principal.accountId])
  } finally {
    await db.end()
  }
  await runExport(job.id)
  await signIn(page, seed.principal)
  await page.goto(`/exports/${job.id}`)
  await expect(page.getByRole('status')).toHaveText('生成失败')
  await expect(page.getByRole('alert')).toContainText('发起导出的会话已失效')
  await page.getByRole('button', { name: '重新导出' }).click()
  await expect(page).not.toHaveURL(`${origin}/exports/${job.id}`)
  await expect(page).toHaveURL(/\/exports\/[\da-f-]{36}$/)
  const retry = page.url().split('/').at(-1)!
  expect(retry).not.toBe(job.id)
  expect((await wire<ExportJob>(page.request, `/exports/${retry}`)).retryOf).toBe(job.id)
  await runExport(retry)
  await expect(page.getByRole('status')).toContainText('可下载')
  await expect(page.getByRole('link', { name: '下载汇总 CSV' })).toHaveCount(0)
  await checkPage(page, 'export-retried.png')
})
