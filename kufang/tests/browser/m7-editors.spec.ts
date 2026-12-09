import AxeBuilder from '@axe-core/playwright'
import { expect } from '@playwright/test'
import { bowlName, connectFixtureDb, fixtureOrigin, lampName, seedScenario, synthetic } from './fixtures.ts'
import { test } from './worker-fixture.ts'

test.skip(synthetic, 'Uses the native PostgreSQL editor fixtures.')

test('cancel the receipt picker, then deny a previously visible choice after a grant change', async ({ page, baseURL }) => {
  const { seed, draft } = await seedScenario(fixtureOrigin(baseURL), false)
  await page.goto('/login')
  await page.getByLabel('账号').fill(seed.principal.login)
  await page.getByLabel('密码').fill(seed.principal.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/dashboard$/)
  await page.goto(`/drafts/${draft.id}`)

  const trigger = page.getByRole('button', { name: lampName, exact: true })
  const picker = page.getByRole('dialog', { name: '选择入库物品' })
  await trigger.click()
  await expect(picker).toBeVisible()
  const violations = await new AxeBuilder({ page }).analyze()
  expect(violations.violations.filter(issue => issue.impact === 'serious' || issue.impact === 'critical')).toEqual([])
  await picker.getByRole('button', { name: '取消', exact: true }).click()
  await expect(picker).toHaveCount(0)
  await expect(trigger).toBeFocused()

  await trigger.click()
  await picker.getByRole('combobox', { name: '按名称或编码搜索物品' }).fill(bowlName)
  const bowl = page.getByRole('listbox').getByRole('option', { name: new RegExp(bowlName) })
  await expect(bowl).toBeVisible()

  const db = await connectFixtureDb()
  try {
    await db.query('DELETE FROM kufang.capability WHERE account_id = $1 AND name = $2', [seed.principal.accountId, 'receipt'])
    await db.query('UPDATE kufang.account SET auth_rev = auth_rev + 1 WHERE id = $1', [seed.principal.accountId])
  } finally {
    await db.end()
  }
  await bowl.click()
  await expect(picker.getByText('当前账号无权办理此作业。请重新选择。')).toBeVisible()
  await picker.getByRole('button', { name: '取消', exact: true }).click()
  await expect(trigger).toBeVisible()
})
