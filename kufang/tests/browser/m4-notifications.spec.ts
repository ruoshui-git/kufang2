import { createECDH, randomBytes, randomUUID } from 'node:crypto'
import AxeBuilder from '@axe-core/playwright'
import { expect } from '@playwright/test'
import { test } from './worker-fixture.ts'
import type { LoginResult } from '../../resources/js/wire.ts'
import { connectFixtureDb, fixtureOrigin, runFixtureWorker, seedScenario, synthetic } from './fixtures.ts'

test.skip(synthetic, 'The inbox exercises native outbox fan-out and live access checks.')

for (const scenario of ['fresh enrolled', 'same tab enrolled', 'fresh without enrollment']) {
  const freshTab = scenario !== 'same tab enrolled'
  const enrolled = scenario !== 'fresh without enrollment'
  test(`logout revokes the old session and preserves other devices (${scenario})`, async ({ page, context, baseURL }) => {
    const { seed } = await seedScenario(fixtureOrigin(baseURL), false)
    let device = randomUUID()
    const secondDevice = randomUUID()
    const db = await connectFixtureDb()
    try {
      for (const id of enrolled ? [secondDevice] : []) {
        await db.query(`INSERT INTO kufang.push_device
          (id, account_id, label, endpoint_hash, keys_hash, endpoint, public_key, auth_secret)
          VALUES ($1,$2,'合成设备',$3,$3,$4,'synthetic-public','synthetic-auth')`,
        [id, seed.principal.accountId, randomBytes(32).toString('hex'), `https://push.kufang.test/push/${id}`])
      }
      await context.addInitScript(() => {
        ServiceWorkerContainer.prototype.getRegistration = async () => ({
          pushManager: { getSubscription: async () => localStorage.getItem('synthetic-enrolled') ? {
            unsubscribe: async () => {
              localStorage.setItem('synthetic-unsubscribe-attempted', 'yes')
              throw new Error('Synthetic unsubscribe failure')
            },
          } : null },
        }) as ServiceWorkerRegistration
      })

      await page.goto('/login')
      await page.getByLabel('账号').fill(seed.principal.login)
      await page.getByLabel('密码').fill(seed.principal.password)
      await page.getByRole('button', { name: '登录', exact: true }).click()
      await expect(page).toHaveURL(/\/dashboard$/)
      if (enrolled) {
        const receiver = createECDH('prime256v1')
        receiver.generateKeys()
        const session = await page.evaluate(() => JSON.parse(sessionStorage.getItem('kufang.csrf') ?? 'null') as LoginResult)
        const response = await page.request.post('/api/v1/push/devices', {
          headers: { 'X-CSRF-Token': session.csrfToken, 'Idempotency-Key': randomUUID() },
          data: {
            label: '合成设备',
            endpoint: `https://push.kufang.test/push/${device}`,
            keys: { p256dh: receiver.getPublicKey().toString('base64url'), auth: randomBytes(16).toString('base64url') },
          },
        })
        expect(response.status()).toBe(201)
        device = (await response.json()).data.id
        expect((await context.cookies()).find(cookie => cookie.name === 'kufang_push_enrollment'))
          .toMatchObject({ secure: true, httpOnly: true, sameSite: 'Lax' })
        await page.evaluate(enrollment => {
          localStorage.setItem('kufang-browser-push', JSON.stringify(enrollment))
          localStorage.setItem('synthetic-enrolled', 'yes')
        }, { accountId: seed.principal.accountId, publicKey: 'synthetic', deviceId: device })
      }

      const signingOut = freshTab ? await context.newPage() : page
      if (freshTab) await signingOut.goto('/browse/stock?profile=operator')
      expect(await signingOut.evaluate(() => Boolean(sessionStorage.getItem('kufang.csrf')))).toBe(!freshTab)
      const oldCookie = (await context.cookies()).find(cookie => cookie.name === 'kufang_session')
      expect(oldCookie?.value).toBeTruthy()
      await signingOut.getByRole('button', { name: '账户菜单' }).click()
      await signingOut.getByRole('menuitem', { name: '退出登录' }).click()
      await expect(signingOut).toHaveURL(/\/login$/)
      const stale = await signingOut.request.get('/api/v1/push/devices', {
        headers: { Cookie: `kufang_session=${oldCookie?.value}` },
      })
      expect(stale.status()).toBe(401)
      expect((await context.cookies()).find(cookie => cookie.name === 'kufang_session')).toBeUndefined()
      expect(await signingOut.evaluate(() => localStorage.getItem('synthetic-unsubscribe-attempted')))
        .toBe(enrolled ? 'yes' : null)
      if (enrolled) {
        expect((await db.query<{ enabled: boolean }>('SELECT enabled FROM kufang.push_device WHERE id = $1', [device])).rows)
          .toEqual([{ enabled: false }])
        expect((await db.query<{ enabled: boolean }>('SELECT enabled FROM kufang.push_device WHERE id = $1', [secondDevice])).rows)
          .toEqual([{ enabled: true }])
      }
    } finally {
      await db.end()
    }
  })
}

test('another reader can manage an inbox and loses the notice when its source is revoked', async ({ page, baseURL }) => {
  const { seed, receipt } = await seedScenario(fixtureOrigin(baseURL), false)
  const receiver = createECDH('prime256v1')
  receiver.generateKeys()
  await page.addInitScript(payload => {
    const enrolled = 'm4-synthetic-browser-subscription'
    const subscription: PushSubscription = {
      endpoint: payload.endpoint, expirationTime: null, options: { userVisibleOnly: true, applicationServerKey: null },
      getKey: () => null, toJSON: () => payload,
      unsubscribe: async () => {
        sessionStorage.removeItem(enrolled)
        return true
      },
    }
    Object.defineProperty(Notification, 'permission', { get: () => 'granted' })
    Object.defineProperty(Notification, 'requestPermission', { value: async () => 'granted' })
    PushManager.prototype.getSubscription = async () => sessionStorage.getItem(enrolled) ? subscription : null
    PushManager.prototype.subscribe = async () => {
      sessionStorage.setItem(enrolled, 'yes')
      return subscription
    }
  }, {
    endpoint: `https://push.kufang.test/push/browser-${seed.tag}`,
    keys: { p256dh: receiver.getPublicKey().toString('base64url'), auth: randomBytes(16).toString('base64url') },
  })
  const db = await connectFixtureDb()
  try {
    await db.query("INSERT INTO kufang.capability VALUES ($1,'read',$2,'direct')", [seed.outsider.accountId, seed.temple])
    const jobs = await db.query<{ id: string }>(
      "SELECT id::text FROM kufang.outbox WHERE topic = 'notification_fanout' AND effect_key = $1",
      [`event:${receipt.eventId}`],
    )
    expect(jobs.rows).toHaveLength(1)
    await runFixtureWorker(jobs.rows[0].id)

    await page.goto('/inbox')
    await expect(page).toHaveURL(/\/login$/)
    await page.getByLabel('账号').fill(seed.outsider.login)
    await page.getByLabel('密码').fill(seed.outsider.password)
    await page.getByRole('button', { name: '登录', exact: true }).click()
    await expect(page).toHaveURL(/\/dashboard$/)
    await expect(page.getByRole('button', { name: '账户菜单' })).toContainText(seed.outsider.login)
    await page.getByRole('group', { name: '快捷入口' }).getByRole('button', { name: '收件箱' }).click()
    const recent = page.getByRole('region', { name: '最近通知' })
    await expect(recent.getByText('未读通知 1 条')).toBeVisible()
    await recent.getByRole('link', { name: '查看全部' }).click()
    await expect(page.getByRole('heading', { name: '收件箱' })).toBeVisible()
    const notice = page.getByRole('link', { name: '库存流动已过账' })
    await expect(notice).toBeVisible()
    await expect(page.getByText('未读通知 1 条')).toBeVisible()

    const events = page.getByRole('checkbox', { name: '推送库存流动、更正和盘点通知' })
    const digest = page.getByRole('checkbox', { name: '每日效期提醒' })
    await expect(events).not.toBeChecked()
    await expect(digest).not.toBeChecked()
    await digest.check()
    await page.getByRole('button', { name: '保存通知偏好' }).click()
    await expect(page.getByRole('status').filter({ hasText: '通知偏好已保存。' })).toBeVisible()
    await page.reload()
    await expect(digest).toBeChecked()
    await expect(events).not.toBeChecked()

    const deviceLabel = '合成浏览器'
    await page.getByLabel('设备名称').fill(deviceLabel)
    await page.getByRole('button', { name: '在此设备上启用推送' }).click()
    await expect(page.getByText(`${deviceLabel} · 已启用`)).toBeVisible()
    await page.getByRole('button', { name: `向${deviceLabel}发送测试通知` }).click()
    await expect(page.getByRole('status').filter({ hasText: '测试通知已排队。' })).toBeVisible()

    const accessibility = await new AxeBuilder({ page }).analyze()
    expect(accessibility.violations.filter(issue => issue.impact === 'serious' || issue.impact === 'critical')).toEqual([])
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
    const path = test.info().outputPath('inbox.png')
    await page.screenshot({ path, fullPage: true })
    await test.info().attach('inbox', { path, contentType: 'image/png' })

    await page.getByRole('button', { name: `移除${deviceLabel}的推送` }).click()
    await expect(page.getByText(`${deviceLabel} · 已停用`)).toBeVisible()
    await expect.poll(() => page.evaluate(() => sessionStorage.getItem('m4-synthetic-browser-subscription'))).toBeNull()

    await page.getByRole('link', { name: '只看未读' }).click()
    await page.getByRole('button', { name: '标记为已读' }).click()
    await expect(page.getByText('未读通知 0 条')).toBeVisible()
    await expect(page.getByText('没有未读通知。')).toBeVisible()
    await expect(page.getByRole('heading', { name: '收件箱' })).toBeFocused()

    await page.getByRole('link', { name: '全部通知' }).click()
    await notice.click()
    await expect(page).toHaveURL(new RegExp(`/events/${receipt.eventId}$`))
    await db.query("DELETE FROM kufang.capability WHERE account_id = $1 AND name = 'read'", [seed.outsider.accountId])
    await page.goBack()
    await expect(page).toHaveURL(/\/inbox$/)
    await expect(page.getByText('暂无通知。')).toBeVisible()
    await expect(notice).toHaveCount(0)
    await expect(page.getByText('未读通知 0 条')).toBeVisible()
  } finally {
    await db.end()
  }
})
