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
  const search = picker.getByRole('combobox', { name: '按名称或编码搜索物品' })
  const cancel = picker.getByRole('button', { name: '取消', exact: true })
  await search.fill(lampName)
  await expect(picker.getByRole('listbox').getByRole('option').first()).toBeVisible()
  await expect(cancel).toBeInViewport()
  const resultsBounds = await picker.getByRole('listbox').boundingBox()
  const cancelBounds = await cancel.boundingBox()
  expect(resultsBounds).not.toBeNull()
  expect(cancelBounds).not.toBeNull()
  expect(resultsBounds!.y + resultsBounds!.height).toBeLessThanOrEqual(cancelBounds!.y)
  const violations = await new AxeBuilder({ page }).analyze()
  expect(violations.violations.filter(issue => issue.impact === 'serious' || issue.impact === 'critical')).toEqual([])
  await cancel.click()
  await expect(picker).toHaveCount(0)
  await expect(trigger).toBeFocused()

  await trigger.click()
  const bowlCode = `SYN-BOWL-${seed.tag.toUpperCase()}`
  await search.fill(bowlCode)
  const bowl = page.getByRole('listbox').getByRole('option', { name: new RegExp(`${bowlName} · ${bowlCode}`) })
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
  await cancel.click()
  await expect(trigger).toBeVisible()
})

test('rechecks a staged stock selection before adding it to the native receipt editor', async ({ page, baseURL }) => {
  const { seed } = await seedScenario(fixtureOrigin(baseURL), false)
  await page.goto('/login')
  await page.getByLabel('账号').fill(seed.principal.login)
  await page.getByLabel('密码').fill(seed.principal.password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(/\/dashboard$/)
  await page.goto(`/browse/stock?profile=operator&placeId=${seed.origin}`)

  await page.getByRole('button', { name: '选择', exact: true }).click()
  await page.getByRole('checkbox', { name: `选择 ${lampName}`, exact: true }).click()
  const selection = page.locator('.browse-selection')
  await selection.getByRole('button', { name: '入库', exact: true }).click()
  const modal = page.getByRole('dialog', { name: '检查所选项目' })
  await expect(modal).toContainText('已核对 1 项')
  const authorization = page.waitForResponse(response => {
    const url = new URL(response.url())
    return url.pathname === '/api/v1/operator/picker' && url.searchParams.get('mode') === 'receipt'
      && url.searchParams.get('itemId') === seed.lamp
  })
  await modal.getByRole('button', { name: '继续填写' }).click()
  await expect(page).toHaveURL(/\/movements\/new\/receipt$/)
  expect((await authorization).status()).toBe(200)
  await expect(page.getByText('已检查 1 个所选来源')).toBeVisible()
  await page.getByRole('button', { name: '将所选来源加入草稿' }).click()
  await expect(page.getByRole('button', { name: lampName, exact: true })).toBeVisible()
  await expect(page.getByText('已检查 1 个所选来源')).toHaveCount(0)
  expect(page.url()).not.toContain(seed.lamp)
})
