import { randomUUID } from 'node:crypto'
import AxeBuilder from '@axe-core/playwright'
import { expect } from '@playwright/test'
import type { Draft, LoginResult } from '../../resources/js/wire.ts'
import { bowlName, fixtureOrigin, lampName, seedScenario, synthetic, wire } from './fixtures.ts'
import { test } from './worker-fixture.ts'

test.skip(synthetic, 'The draft list exercise uses native draft commands.')

test('filter owner drafts, continue the native draft and keep browser recovery separate', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  await page.goto('/login')
  await page.getByLabel('账号').fill(seed.principal.login)
  await page.getByLabel('密码').fill(seed.principal.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/dashboard$/)

  const { csrfToken } = await page.evaluate(() => JSON.parse(sessionStorage.getItem('kufang.csrf') ?? 'null') as LoginResult)
  const id = randomUUID()
  const draft = await wire<Draft>(page.request, '/drafts', { method: 'POST', csrf: csrfToken, origin, status: 201,
    data: { id, kind: 'receipt', input: { lines: [seed.lamp, seed.bowl].map(itemId => ({
      itemId, to: seed.destination, entryUnit: 'ea', qty: '1',
      allocations: [{ lotId: null, unitId: null, qty: '1' }],
    })) } },
  })
  await page.evaluate(({ account, draft }) => {
    localStorage.setItem(`kufang.draft.${account}.receipt.${draft.id}`, JSON.stringify({
      id: draft.id, input: draft.input, baseVersion: draft.version,
    }))
  }, { account: seed.principal.accountId, draft })

  await page.goto('/drafts')
  const results = page.getByRole('list', { name: '服务器草稿' })
  const local = page.getByRole('region', { name: '此浏览器中的恢复草稿' })
  await expect(results).toContainText(lampName)
  await expect(results).toContainText('另 1 种物品')
  await expect(results).toContainText('DESTINATION')
  await expect(local.getByRole('link', { name: '打开恢复草稿' })).toHaveAttribute('href', `/drafts/${id}`)
  await expect(local).not.toContainText(lampName)

  const search = page.getByRole('searchbox', { name: '搜索草稿' })
  await search.fill('无匹配')
  await page.getByRole('button', { name: '应用' }).click()
  await expect(results).toHaveCount(0)
  await expect(local).toBeVisible()
  await search.fill(bowlName)
  await search.press('Enter')
  await expect(results.getByRole('link', { name: lampName })).toHaveAttribute('href', `/drafts/${id}`)
  const accessibility = await new AxeBuilder({ page }).analyze()
  expect(accessibility.violations.filter(issue => issue.impact === 'serious' || issue.impact === 'critical')).toEqual([])
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  await results.getByRole('link', { name: '继续编辑' }).click()
  await expect(page).toHaveURL(new RegExp(`/drafts/${id}$`))
})
