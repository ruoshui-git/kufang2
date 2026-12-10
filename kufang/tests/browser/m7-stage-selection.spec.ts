import { expect } from '@playwright/test'
import { connectFixtureDb, fixtureOrigin, lampName, seedScenario, synthetic, wire } from './fixtures.ts'
import { test } from './worker-fixture.ts'
import type { LoginResult, Posted } from '../../resources/js/wire.ts'

test.skip(synthetic, 'The damaged-arrival boundary uses native posting and selection preflight.')

test('M7IR-15 asks the operator to narrow selections above 100 damage arrivals', async ({ page, baseURL }) => {
  const origin = fixtureOrigin(baseURL)
  const { seed } = await seedScenario(origin, false)
  const db = await connectFixtureDb()
  try {
    await db.query(
      "INSERT INTO kufang.capability SELECT $1, name, $2, 'direct' FROM unnest(ARRAY['damage','repair']::text[]) AS name",
      [seed.principal.accountId, seed.temple],
    )
  } finally {
    await db.end()
  }
  const { csrfToken } = await wire<LoginResult>(page.request, '/session', {
    method: 'POST', origin, data: { login: seed.principal.login, password: seed.principal.password },
  })
  const command = { method: 'POST' as const, origin, csrf: csrfToken, status: 201 }
  const line = (qty: string) => ({
    itemId: seed.lamp, entryUnit: 'ea', qty, allocations: [{ lotId: null, unitId: null, qty }],
  })
  await wire<Posted>(page.request, '/receipts', {
    ...command, data: { lines: [{ ...line('200'), to: seed.origin }] },
  })
  const damaged = { ...line('1'), from: seed.origin, to: seed.origin }
  const postDamage = (count: number) => wire<Posted>(page.request, '/damage', {
    ...command, data: { lines: Array.from({ length: count }, () => damaged) },
  })
  const url = `/browse/damage?profile=operator&locationDetail=true&placeId=${seed.origin}&itemId=${seed.lamp}`
  const selection = page.locator('.browse-selection')
  const selectedItem = page.getByRole('checkbox', { name: `选择 ${lampName}`, exact: true })
  const dialog = page.getByRole('dialog', { name: '检查所选项目' })
  const continueButton = dialog.getByRole('button', { name: '继续填写', exact: true })
  const returnButton = dialog.getByRole('button', { name: '返回', exact: true })
  const selectDamage = async () => {
    await page.goto(url)
    await page.getByRole('button', { name: '选择', exact: true }).click()
    await selectedItem.check()
    await selection.getByRole('button', { name: '修复', exact: true }).click()
    await expect(dialog).toBeVisible()
  }

  await postDamage(100)
  await selectDamage()
  await expect(dialog).toContainText('已核对 1 项，共 100 条可用明细')
  await expect(continueButton).toBeEnabled()
  await returnButton.click()
  await expect(dialog).toHaveCount(0)

  for (const [additional, total] of [[1, 101], [99, 200]] as const) {
    await postDamage(additional)
    await selectDamage()
    const selectedUrl = page.url()
    await expect(dialog).toContainText(`已核对 1 项，共 ${total} 条可用明细`)
    await expect(continueButton).toBeDisabled()
    await expect(dialog.getByRole('status')).toHaveText('每次可处理 100 条损坏来源。请返回并缩小选择范围。')
    await returnButton.click()
    await expect(dialog).toHaveCount(0)
    await expect(page).toHaveURL(selectedUrl)
    await expect(selectedItem).toBeChecked()
    await expect(selection.getByRole('status')).toHaveText('已选择 1 项')
  }
})
