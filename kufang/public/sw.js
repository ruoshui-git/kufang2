const shellCache = 'kufang-public-shell-v1'
const publicAssets = new Set(['/manifest.webmanifest', '/icons/kufang-192.png', '/icons/kufang-512.png'])

self.addEventListener('install', event => {
  event.waitUntil(caches.open(shellCache).then(async cache => {
    for (const path of publicAssets) {
      const request = new Request(new URL(path, self.location.origin), {
        credentials: 'omit', cache: 'reload', redirect: 'error',
      })
      const response = await fetch(request)
      const mediaType = path.endsWith('.png') ? 'image/png' : 'application/manifest+json'
      if (response.ok && response.headers.get('Content-Type')?.includes(mediaType)
          && !/\b(?:private|no-store)\b/i.test(response.headers.get('Cache-Control') ?? '')) {
        await cache.put(request, response)
      }
    }
    await self.skipWaiting()
  }))
})

self.addEventListener('activate', event => {
  event.waitUntil(caches.keys().then(async keys => {
    await Promise.all(keys.filter(key => key.startsWith('kufang-public-shell-') && key !== shellCache)
      .map(key => caches.delete(key)))
    await self.clients.claim()
  }))
})

self.addEventListener('fetch', event => {
  const { request } = event
  const url = new URL(request.url)
  if (request.method !== 'GET' || request.mode === 'navigate' || request.headers.has('X-Inertia')
      || url.origin !== self.location.origin || url.search || !publicAssets.has(url.pathname)) return
  event.respondWith(caches.open(shellCache).then(async cache => (await cache.match(request)) ?? fetch(request)))
})
