import { expect } from '@playwright/test'
import { chooseMenuOption, fixtureOrigin, lampName, seedScenario, synthetic, wire } from './fixtures.ts'
import { test } from './worker-fixture.ts'
import type { Draft, LoginResult } from '../../resources/js/wire.ts'

test.skip(synthetic, 'Uses native drafts and the operator receipt picker.')

for (const overlay of ['empty receipt picker', 'phone summary drawer'] as const) {
  test(`M7IR-R07 first autosave keeps the ${overlay} open`, async ({ page, baseURL, isMobile }) => {
    if (overlay === 'phone summary drawer' && !isMobile) {
      await page.setViewportSize({ width: 390, height: 844 })
    }
    const origin = fixtureOrigin(baseURL)
    const { seed } = await seedScenario(origin, false)
    const session = await wire<LoginResult>(page.request, '/session', {
      method: 'POST', origin, data: { login: seed.principal.login, password: seed.principal.password },
    })
    await page.addInitScript(login => sessionStorage.setItem('kufang.csrf', JSON.stringify(login)), session)
    await page.addInitScript(() => {
      const send = window.fetch
      window.fetch = (input, init) => {
        if (input === '/api/v1/drafts' && init?.method === 'POST') document.documentElement.dataset.autosaveStarted = 'true'
        return send(input, init)
      }
    })
    await page.clock.install()
    await page.goto('/movements/new/receipt')
    await chooseMenuOption(page, page.getByRole('button', { name: '默认目标库位' }), /合成起始库位/)
    const picker = page.getByRole('dialog', { name: '选择入库物品' })
    const itemTrigger = page.getByRole('button', { name: lampName, exact: true })
    const add = page.getByRole('button', { name: '添加物品', exact: true })
    if (!await page.getByRole('button', { name: '选择物品', exact: true }).count()) await add.click()
    await page.getByRole('button', { name: '选择物品', exact: true }).click()
    await picker.getByRole('combobox', { name: '按名称或编码搜索物品' }).fill(`SYN-LAMP-${seed.tag.toUpperCase()}`)
    const candidate = picker.getByRole('option', { name: new RegExp(lampName) })
    await expect(candidate).toBeVisible()
    await page.clock.pauseAt(await page.evaluate(() => Date.now() + 100))
    await candidate.click()
    await expect(itemTrigger).toBeVisible()
    await page.getByLabel('数量', { exact: true }).fill('2')
    await expect(page.getByRole('button', { name: '保存草稿', exact: true })).toBeEnabled()

    const dialog = overlay === 'empty receipt picker' ? picker : page.getByRole('dialog', { name: '操作摘要' })
    await (overlay === 'empty receipt picker' ? itemTrigger : page.getByTestId('editor-summary-trigger')).click()
    await expect(dialog).toBeVisible()
    let release!: () => void
    const held = new Promise<void>(resolve => { release = resolve })
    await page.route('**/api/v1/drafts', async route => {
      await held
      await route.continue()
    }, { times: 1 })
    try {
      await page.clock.runFor(1500)
      expect(await page.locator('html').getAttribute('data-autosave-started'),
        'first autosave waits for the open editor overlay').toBeNull()
      await expect(dialog).toBeVisible()
      const persisted = page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1/drafts'
        && response.request().method() === 'POST')
      await dialog.getByRole('button', { name: overlay === 'empty receipt picker' ? '取消' : '关闭', exact: true }).last().click()
      release()
      await page.clock.resume()
      expect((await persisted).status()).toBe(201)
    } finally {
      release()
    }
    await expect(page).toHaveURL(/\/drafts\/[a-f0-9-]+$/)
    const draft = await wire<Draft>(page.request, new URL(page.url()).pathname)
    expect(draft.input).toMatchObject({ lines: [{ itemId: seed.lamp, qty: '2', to: seed.origin }] })
  })
}
