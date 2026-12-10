import { randomUUID } from 'node:crypto'
import type { Page } from '@playwright/test'
import { connectFixtureDb, seedScenario, wire } from './fixtures.ts'
import type { LoginResult } from '../../resources/js/wire.ts'

export async function accessibilityFixture(origin: string) {
  const scenario = await seedScenario(origin, true)
  const { seed } = scenario
  const room = randomUUID()
  const db = await connectFixtureDb()
  try {
    await db.query(`INSERT INTO kufang.capability (account_id,name,mode)
      SELECT $1,name,'direct' FROM unnest($2::text[]) AS name`,
    [seed.principal.accountId, ['catalog_write', 'manage_people', 'manage_grants', 'manage_places', 'read', 'retire_place', 'correct', 'attach']])
    await db.query(`INSERT INTO kufang.capability SELECT $1,name,$2,'direct' FROM unnest($3::text[]) AS name`,
      [seed.principal.accountId, seed.temple, ['issue', 'damage', 'repair', 'adjust', 'commission']])
    await db.query("INSERT INTO kufang.capability VALUES ($1,'dispose',$2,'approval'),($3,'read',$2,'direct'),($3,'approve',$2,'direct')",
      [seed.principal.accountId, seed.temple, seed.outsider.accountId])
    await db.query(`INSERT INTO kufang.place (id,parent_id,room_id,code,label,kind,storable,phase)
      VALUES ($1,$2,$1,'A11Y-ROOM','合成待启用库房','room',true,'commissioning')`, [room, seed.temple])
  } finally {
    await db.end()
  }
  return { ...scenario, room, workflows: scenario.workflows! }
}

export async function signInForFixture(page: Page, origin: string, actor: { login: string; password: string }) {
  // API sign-in is setup, with the same browser-local CSRF state that the login form records.
  const login = await wire<LoginResult>(page.request, '/session', {
    method: 'POST', origin, data: { login: actor.login, password: actor.password },
  })
  await page.goto('/browse/stock?profile=operator')
  await page.evaluate(login => sessionStorage.setItem('kufang.csrf', JSON.stringify(login)), login)
  return login
}

export function fixturePost(page: Page, origin: string, csrf: string) {
  return <T>(path: string, data: object, status = 201) =>
    wire<T>(page.request, path, { method: 'POST', origin, csrf, data, status })
}
