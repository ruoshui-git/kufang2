import { test as base } from '@playwright/test'
import { browserEndpoints, type BrowserEndpoint } from './endpoints.ts'
import { setBrowserEndpoint } from './fixtures.ts'

export const test = base.extend<object, { browserEndpoint: BrowserEndpoint | undefined }>({
  // Playwright requires its fixture argument to be a destructuring pattern.
  // eslint-disable-next-line no-empty-pattern
  browserEndpoint: [async ({}, use, workerInfo) => {
    const endpoints = browserEndpoints()
    // A replacement Playwright worker keeps its slot even when its workerIndex changes.
    const endpoint = endpoints?.[workerInfo.parallelIndex]
    if (endpoints && !endpoint) throw new Error('No disposable endpoint for this worker slot.')
    setBrowserEndpoint(endpoint)
    await use(endpoint)
  }, { scope: 'worker', auto: true }],
  baseURL: async ({ baseURL, browserEndpoint }, use) => {
    await use(browserEndpoint?.baseURL ?? baseURL)
  },
})
