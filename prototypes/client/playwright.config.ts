import { resolve } from 'node:path'
import { defineConfig, devices } from '@playwright/test'

const url = new URL(process.env.P3B_BROWSER_URL ?? 'http://127.0.0.1:8350')
if (!['http:', 'https:'].includes(url.protocol)
    || !['127.0.0.1', 'localhost', '[::1]'].includes(url.hostname)
    || url.href !== `${url.origin}/`) {
  throw new Error('P3B_BROWSER_URL must be the origin of a disposable loopback HTTP(S) service.')
}
const reportDir = resolve(process.env.P3B_BROWSER_REPORT_DIR ?? 'playwright-report')

export default defineConfig({
  testDir: 'tests',
  timeout: 90_000,
  expect: { timeout: 8_000 },
  workers: 1,
  retries: 0,
  outputDir: resolve(reportDir, 'artifacts'),
  reporter: [
    ['list'],
    ['json', { outputFile: resolve(reportDir, 'results.json') }],
  ],
  use: {
    baseURL: url.origin,
    actionTimeout: 8_000,
    navigationTimeout: 10_000,
    trace: 'on',
    launchOptions: { ignoreDefaultArgs: ['--disable-back-forward-cache'] },
  },
  projects: [
    { name: 'desktop', use: { ...devices['Desktop Chrome'] } },
    { name: 'mobile', use: { ...devices['Pixel 7'], viewport: { width: 360, height: 800 } } },
  ],
})
