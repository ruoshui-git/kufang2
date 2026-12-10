import { appendFileSync, readFileSync, writeFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { dirname, join } from 'node:path'

const require = createRequire(new URL('../../kufang/package.json', import.meta.url))
const { chromium } = require('@playwright/test')
const fromTest = createRequire(require.resolve('@playwright/test/package.json'))
const fromPlaywright = createRequire(fromTest.resolve('playwright/package.json'))
const browsers = join(dirname(fromPlaywright.resolve('playwright-core/package.json')), 'browsers.json')
const config = JSON.parse(readFileSync(process.argv[2], 'utf8'))
const output = config.output
const csv = join(output, 'samples.csv')
const columns = ['repeat', 'viewport', 'scenario', 'warmup', 'sample', 'dataMs', 'bodyMs', 'viewMs', 'thumbnailMs',
  'jsonBytes', 'thumbnailBytes', 'distinctImages', 'ready', 'pending', 'failed', 'imageRequests', 'cls', 'rowCount',
  'asOf', 'error']
writeFileSync(csv, columns.join(',') + '\n')
const viewports = [{ width: 1440, height: 900 }, { width: 390, height: 844 }]
const scenarios = [...Object.keys(config.queries), 'stock-search', 'stock-page-two']
const limits = { dataMs: [250, 600], viewMs: [650, 1400], thumbnailMs: [1000, 2000] }

function assert(condition, message) {
  if (!condition) throw new Error(message)
}

function append(sample) {
  appendFileSync(csv, columns.map(key => '"' + String(sample[key] ?? '').replaceAll('"', '""') + '"').join(',') + '\n')
}

function url(view) {
  return `${config.origin}/browse/${view}?` + new URLSearchParams({ profile: 'operator', limit: '50', ...config.queries[view] })
}

function readResponseFor(page, view, scenario) {
  return page.waitForResponse(response => {
    const target = new URL(response.url())
    if (![`/api/v1/browse/${view}`, `/browse/${view}`].includes(target.pathname) || target.searchParams.get('profile') !== 'operator') {
      return false
    }
    return scenario === 'stock-search' ? target.searchParams.has('q') : target.searchParams.has('cursor')
  })
}

async function payload(page, response) {
  assert(response?.ok(), `Browse returned HTTP ${response?.status()}`)
  const headers = response.headers()
  assert(headers['cache-control']?.includes('private') && headers['cache-control']?.includes('no-store'), 'Browse cache policy changed')
  if (headers['content-type']?.includes('application/json')) {
    const raw = await response.text()
    const body = JSON.parse(raw)
    return { data: body.props?.data ?? body.data, jsonBytes: Buffer.byteLength(raw) }
  }
  const embedded = await page.evaluate(html => {
    const document = new DOMParser().parseFromString(html, 'text/html')
    for (const node of document.querySelectorAll('[data-page]')) {
      const attribute = node.getAttribute('data-page')
      const raw = attribute?.startsWith('{') ? attribute : node.textContent?.trim()
      if (raw?.startsWith('{')) return raw
    }
    throw new Error('Expected initial Inertia page data')
  }, await response.text())
  return { data: JSON.parse(embedded).props.data, jsonBytes: Buffer.byteLength(embedded) }
}

function validate(view, scenario, data) {
  const [rows, expectedUnits] = config.expected[scenario === 'stock-search' ? scenario : view]
  assert(data.view === view && data.asOf === config.clock && data.query.profile === 'operator', `Unexpected applied query for ${view}`)
  assert(data.rows.length === 50 && data.totals.rowCount === String(rows), `Unexpected row counts for ${view}`)
  assert(JSON.stringify(data.rows.map(row => row.id)) === JSON.stringify(config.keys[scenario]), `Unexpected row IDs for ${scenario}`)
  const units = data.totals.byUnit
  assert(units.length === expectedUnits.length && expectedUnits.every(({ baseUnit, quantities }, index) =>
    units[index].baseUnit === baseUnit && Object.keys(units[index].quantities).length === Object.keys(quantities).length &&
    Object.entries(quantities).every(([key, value]) => units[index].quantities[key] === value)),
    `Unexpected unit totals for ${view}`)
  assert(data.rows.every(row => row.operator.thumbnail?.state === 'ready' &&
    /^\/api\/v1\/attachments\/[^/]+\/thumbnail$/.test(row.operator.thumbnail.url)), 'A fixture row lacks a native ready URL')
}

async function waitForRows(page, count, total) {
  const layout = page.viewportSize().width === 390 ? 'list' : 'table'
  await page.waitForFunction(({ count, total, clock, layout }) => {
    const current = document.querySelector('[data-m7-view-ready]')
    return current?.getAttribute('data-m7-as-of') === clock &&
      current?.getAttribute('data-m7-row-count') === String(total) &&
      current?.getAttribute('data-m7-layout') === layout &&
      document.querySelectorAll('[data-m7-result-row]').length === count
  }, { count, total, clock: config.clock, layout })
}

async function paint(page, thumbnail = false) {
  if (thumbnail) {
    await page.waitForFunction(() => {
      const markers = [...document.querySelectorAll('[data-m7-thumbnail]')].filter(element => {
        const box = element.getBoundingClientRect()
        return box.width > 0 && box.height > 0 && box.bottom > 0 && box.top < innerHeight && box.right > 0 && box.left < innerWidth
      })
      return markers.length > 0 && markers.every(marker => {
        const image = marker.matches('img') ? marker : marker.querySelector('img')
        return image?.complete && image.naturalWidth > 0
      })
    })
  }
  return page.evaluate(async thumbnail => {
    if (thumbnail) {
      const images = []
      for (const marker of document.querySelectorAll('[data-m7-thumbnail]')) {
        const box = marker.getBoundingClientRect()
        if (box.width <= 0 || box.height <= 0 || box.bottom <= 0 || box.top >= innerHeight || box.right <= 0 || box.left >= innerWidth) continue
        images.push(marker.matches('img') ? marker : marker.querySelector('img'))
      }
      await Promise.all(images.map(image => image.decode()))
    }
    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))
    return performance.now()
  }, thumbnail)
}

async function networkObservation(context, page) {
  const cdp = await context.newCDPSession(page)
  await cdp.send('Network.enable')
  await cdp.send('Network.setCacheDisabled', { cacheDisabled: true })
  const requests = new Map()
  const errors = []
  page.on('pageerror', error => errors.push(error.message))
  cdp.on('Network.requestWillBeSent', ({ requestId, request, type }) => {
    if (type === 'Image' && request.url.startsWith(config.origin + '/api/v1/attachments/')) {
      requests.set(requestId, { url: request.url, size: 0, status: null })
    }
    if (type === 'Fetch' || type === 'XHR') {
      const pathname = new URL(request.url).pathname
      if (/^\/api\/v1\/(?:(?:catalog|operator)\/)?items\/[^/]+(?:\/media)?$/.test(pathname) || pathname === '/api/v1/operator/items') {
        errors.push('Per-item JSON or media lookup observed.')
      }
    }
  })
  cdp.on('Network.responseReceived', ({ requestId, response }) => {
    const request = requests.get(requestId)
    if (request) {
      request.status = response.status
      request.size = response.encodedDataLength ?? 0
    }
  })
  cdp.on('Network.dataReceived', ({ requestId, encodedDataLength }) => {
    const request = requests.get(requestId)
    if (request) request.size += encodedDataLength
  })
  cdp.on('Network.loadingFinished', ({ requestId, encodedDataLength }) => {
    const request = requests.get(requestId)
    if (request) request.size = encodedDataLength
  })
  return { requests, errors }
}

async function measure(context, page, scenario, result) {
  const view = scenario.startsWith('stock') ? 'stock' : scenario
  const [initialTotal] = config.expected[view]
  const [total] = config.expected[scenario === 'stock-search' ? scenario : view]
  const net = await networkObservation(context, page)
  let response = await page.goto(url(view), { waitUntil: 'commit' })
  await waitForRows(page, 50, initialTotal)
  let t0 = 0
  let loaded = 50
  let warmImages = new Set()
  if (scenario !== view) {
    await paint(page, true)
    warmImages = new Set([...net.requests.values()].filter(request => request.size > 0).map(request => request.url))
    net.requests.clear()
    const pending = readResponseFor(page, view, scenario)
    await page.evaluate(() => { window.m7Action = null })
    if (scenario === 'stock-search') {
      await page.locator('[data-m7-search]:is(input, textarea, [contenteditable=true]), [data-m7-search] input').fill(config.search)
      response = await pending
    } else {
      await page.locator('[data-m7-load-more]').click()
      response = await pending
      loaded = 100
    }
    t0 = await page.evaluate(() => window.m7Action)
    assert(Number.isFinite(t0), 'Missing search or page-two action timestamp')
    await waitForRows(page, loaded, total)
    if (loaded === 100) await page.locator('[data-m7-result-row]').nth(50).scrollIntoViewIfNeeded()
  }
  const viewReady = await paint(page)
  const thumbnailReady = await paint(page, true)
  const { data, jsonBytes } = await payload(page, response)
  validate(view, scenario, data)
  const entry = await page.evaluate(({ url, initial }) => {
    const entries = initial ? performance.getEntriesByType('navigation') : performance.getEntriesByName(url, 'resource')
    const latest = entries.at(-1)
    return latest && [latest.requestStart, latest.responseStart, latest.responseEnd]
  }, { url: response.url(), initial: scenario === view })
  assert(entry && entry[2] > 0, 'Missing Resource Timing for browse')
  const sizes = [...net.requests.values()]
  const allowed = new Set(sizes.map(request => request.url))
  const images = data.rows.map(row => row.operator.thumbnail)
  const ready = new Set(images.filter(image => image.state === 'ready').map(image => image.url)).size
  const visibility = await page.evaluate(({ start, end }) => {
    const aboveBand = [...document.querySelectorAll('[data-m7-thumbnail]')].flatMap(marker => {
      const rect = marker.getBoundingClientRect()
      const image = marker.matches('img') ? marker : marker.querySelector('img')
      return image?.currentSrc && (rect.bottom < -300 || rect.top > innerHeight + 300) ? [image.currentSrc] : []
    })
    let cls = 0
    let sessionScore = 0
    let firstShift = -Infinity
    let priorShift = -Infinity
    for (const shift of window.m7Shifts) {
      if (shift.time < start || shift.time > end) continue
      if (shift.time - priorShift >= 1000 || shift.time - firstShift >= 5000) {
        sessionScore = 0
        firstShift = shift.time
      }
      sessionScore += shift.value
      priorShift = shift.time
      cls = Math.max(cls, sessionScore)
    }
    return { aboveBand, cls }
  }, { start: t0, end: thumbnailReady })
  Object.assign(result, {
    dataMs: entry[2] - entry[0], bodyMs: entry[2] - entry[1], viewMs: viewReady - t0, thumbnailMs: thumbnailReady - t0,
    jsonBytes, thumbnailBytes: sizes.reduce((sum, request) => sum + request.size, 0),
    distinctImages: allowed.size, ready, pending: images.filter(image => image.state === 'pending').length,
    failed: images.filter(image => image.state === 'failed').length, imageRequests: sizes.length, cls: visibility.cls,
    rowCount: data.totals.rowCount, asOf: data.asOf,
  })
  const failures = [...net.errors]
  if ((sizes.length === 0 && (scenario !== 'stock-search' || warmImages.size === 0)) || sizes.some(request => (request.status !== null && (request.status !== 200 || request.size === 0))
      || !new URL(request.url).pathname.endsWith('/thumbnail'))) failures.push('Unexpected thumbnail status, variant or bytes.')
  if (sizes.length !== allowed.size) failures.push('Duplicate thumbnail requests.')
  if (scenario === view && visibility.aboveBand.some(source => allowed.has(source))) failures.push('Thumbnail beyond the preload band.')
  if (result.thumbnailBytes > 384 * 1024 || result.jsonBytes > 160 * 1024) failures.push('Resource size ceiling exceeded.')
  if (result.cls > 0.05) failures.push('CLS ceiling exceeded.')
  return failures
}

function quantile(values, fraction) {
  return values.length ? values.slice().sort((a, b) => a - b)[Math.ceil(fraction * values.length) - 1] : null
}

function median(values) {
  const sorted = values.slice().sort((a, b) => a - b)
  const center = Math.floor(sorted.length / 2)
  return sorted.length % 2 ? sorted[center] : (sorted[center - 1] + sorted[center]) / 2
}

const browser = await chromium.launch({ headless: true })
const browserSummary = {
  version: browser.version(),
  playwright: require('@playwright/test/package.json').version,
  browserRevision: JSON.parse(readFileSync(browsers, 'utf8'))
    .browsers.find(browser => browser.name === 'chromium')?.revision,
  runs: [], summary: [], outliers: [], failures: [],
}
try {
  for (let repeat = 1; repeat <= config.repeats; repeat++) {
    for (const viewport of viewports) {
      const name = `${viewport.width}x${viewport.height}`
      for (const scenario of scenarios) {
        const timings = []
        for (let index = -config.warmups; index < config.samples; index++) {
          const result = { repeat, viewport: name, scenario, warmup: index < 0, sample: index < 0 ? index : index + 1 }
          const context = await browser.newContext({
            viewport, deviceScaleFactor: 1, reducedMotion: 'reduce', serviceWorkers: 'block',
            extraHTTPHeaders: { 'X-P3A-Clock': config.clock },
            storageState: { cookies: [{ name: 'kufang_session', value: config.cookie,
              domain: '127.0.0.1', path: '/', expires: -1, httpOnly: true, secure: true, sameSite: 'Lax' }], origins: [] },
          })
          let timeout
          try {
            await context.addInitScript(() => {
              window.m7Shifts = []
              window.m7Action = null
              for (const [type, selector] of [['input', '[data-m7-search]'], ['click', '[data-m7-load-more]']]) {
                document.addEventListener(type, event => {
                  if (event.target.closest?.(selector)) window.m7Action = event.timeStamp
                }, true)
              }
              new PerformanceObserver(list => {
                for (const entry of list.getEntries()) {
                  if (!entry.hadRecentInput) window.m7Shifts.push({ time: entry.startTime, value: entry.value })
                }
              }).observe({ type: 'layout-shift', buffered: true })
            })
            const page = await context.newPage()
            const failure = await Promise.race([
              measure(context, page, scenario, result),
              new Promise((_, reject) => { timeout = setTimeout(() => reject(new Error('10 s sample timeout')), 10_000) }),
            ])
            if (failure.length) throw new Error(failure.join(' '))
          } catch (error) {
            result.error = error.message
            browserSummary.failures.push({ repeat, viewport: name, scenario, sample: result.sample, error: result.error })
          } finally {
            clearTimeout(timeout)
            await context.close()
            append(result)
          }
          if (!result.warmup) {
            if (!result.error) timings.push(result)
            for (const [metric, [, threshold]] of Object.entries(limits)) {
              if (result[metric] > threshold) browserSummary.outliers.push({
                repeat, viewport: name, scenario, sample: result.sample, metric, value: result[metric], threshold,
              })
            }
          }
          if (repeat === 1 && name === '1440x900' && scenario === 'stock' && index === -config.warmups && !result.asOf) {
            throw new Error('Initial browser check failed. Verify integrated OperatorBrowse routes and benchmark markers.')
          }
        }
        const metrics = Object.fromEntries([...Object.keys(limits), 'bodyMs', 'jsonBytes', 'thumbnailBytes', 'cls'].map(metric => {
          const values = timings.map(row => row[metric])
          return [metric, { p50: quantile(values, 0.50), p95: quantile(values, 0.95) }]
        }))
        browserSummary.runs.push({ repeat, viewport: name, scenario, validSamples: timings.length, metrics })
      }
    }
  }
  for (const viewport of viewports) {
    const name = `${viewport.width}x${viewport.height}`
    for (const scenario of scenarios) {
      const runs = browserSummary.runs.filter(run => run.viewport === name && run.scenario === scenario)
      const metrics = {}
      for (const metric of [...Object.keys(limits), 'bodyMs', 'jsonBytes', 'thumbnailBytes', 'cls']) {
        const budget = limits[metric]
        const distribution = runs.filter(run => run.validSamples === config.samples).map(run => run.metrics[metric])
        if (distribution.length !== config.repeats) continue
        const p50 = median(distribution.map(run => run.p50))
        const p95 = median(distribution.map(run => run.p95))
        metrics[metric] = { p50, p95, budget }
        if (budget && (p50 > budget[0] || p95 > budget[1])) {
          browserSummary.failures.push({ viewport: name, scenario, metric, p50, p95, budget })
        }
      }
      browserSummary.summary.push({ viewport: name, scenario, metrics })
    }
  }
} catch (error) {
  browserSummary.failures.push({ error: error.message })
} finally {
  await browser.close()
  writeFileSync(join(output, 'browser.json'), JSON.stringify(browserSummary, null, 2) + '\n')
}
process.exitCode = browserSummary.failures.length ? 1 : 0
