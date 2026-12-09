import { resolve } from 'node:path'
import { defineConfig, devices } from '@playwright/test'
import { browserEndpoints } from './tests/browser/endpoints.ts'

const synthetic = process.env.BROWSER_SYNTHETIC === '1'
const url = new URL(process.env.BASE_URL ?? (synthetic ? 'http://127.0.0.1:8311' : 'http://127.0.0.1:8340'))
if (!['http:', 'https:'].includes(url.protocol)
    || !['127.0.0.1', 'localhost', '[::1]'].includes(url.hostname)
    || url.href !== `${url.origin}/`) {
  throw new Error('BASE_URL must be the origin of a disposable loopback HTTP(S) service.')
}
if (synthetic && url.origin !== 'http://127.0.0.1:8311') {
  throw new Error('The synthetic service binds only to 127.0.0.1:8311.')
}
const reports = resolve(process.env.BROWSER_REPORT_DIR ?? 'playwright-report')
const endpoints = browserEndpoints()
if (synthetic && endpoints) throw new Error('Worker endpoints require the native disposable app.')

export default defineConfig({
  testDir: 'tests/browser',
  timeout: 90_000,
  expect: { timeout: 8_000 },
  workers: endpoints?.length ?? 1,
  retries: 0,
  outputDir: resolve(reports, 'artifacts'),
  reporter: [
    ['list'],
    ['json', { outputFile: resolve(reports, 'results.json') }],
  ],
  webServer: synthetic ? {
    command: 'node tests/browser/synthetic-server.ts',
    url: `${url.origin}/__fixture/ready`,
    reuseExistingServer: false,
  } : undefined,
  use: {
    baseURL: url.origin,
    trace: 'on',
    screenshot: 'only-on-failure',
    actionTimeout: 8_000,
    navigationTimeout: 10_000,
    launchOptions: { ignoreDefaultArgs: ['--disable-back-forward-cache'] },
  },
  projects: [
    { name: 'desktop', use: { ...devices['Desktop Chrome'], viewport: { width: 1440, height: 900 } } },
    { name: 'mobile', use: { ...devices['Pixel 7'], viewport: { width: 390, height: 844 } } },
  ],
})
