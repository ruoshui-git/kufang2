import { api } from './api'
import { csrfToken } from './privacy'
import type { Session } from './wire'

export function installPwa() {
  const manifest = document.createElement('link')
  manifest.rel = 'manifest'
  manifest.href = '/manifest.webmanifest'
  document.head.append(manifest)

  const color = document.createElement('meta')
  color.name = 'theme-color'
  color.content = '#126154'
  document.head.append(color)

  const icon = document.createElement('link')
  icon.rel = 'apple-touch-icon'
  icon.href = '/icons/kufang-192.png'
  document.head.append(icon)

  if ('serviceWorker' in navigator && import.meta.env.PROD) {
    void navigator.serviceWorker.register('/sw.js').catch(() => {
      // The web application remains available when the browser disables workers.
    })
  }
}

type BrowserEnrollment = { accountId: string; publicKey: string; deviceId: string | null }

const enrollmentKey = 'kufang-browser-push'

function browserEnrollment(): BrowserEnrollment | null {
  try {
    return JSON.parse(localStorage.getItem(enrollmentKey) ?? 'null') as BrowserEnrollment | null
  } catch {
    return null
  }
}

export function pushAvailability(): 'home-screen' | 'unsupported' | 'denied' | 'available' {
  const appleMobile = /iPhone|iPad|iPod/.test(navigator.userAgent)
    || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)
  const installed = window.matchMedia('(display-mode: standalone)').matches
    || (navigator as Navigator & { standalone?: boolean }).standalone
  if (appleMobile && !installed) return 'home-screen'
  if (!window.isSecureContext || !('Notification' in window) || !('PushManager' in window) || !('serviceWorker' in navigator)) return 'unsupported'
  return Notification.permission === 'denied' ? 'denied' : 'available'
}

function applicationServerKey(publicKey: string): Uint8Array<ArrayBuffer> {
  const standard = publicKey.replace(/-/g, '+').replace(/_/g, '/')
  return Uint8Array.from(atob(standard), character => character.charCodeAt(0))
}

async function subscription() {
  if (!('serviceWorker' in navigator)) return null
  const registration = await navigator.serviceWorker.getRegistration('/')
  return registration?.pushManager ? await registration.pushManager.getSubscription() : null
}

export async function enrollBrowserPush(accountId: string, publicKey: string) {
  // Call permission before awaiting any network or service-worker work. iOS
  // requires activation from the enrollment button.
  if (pushAvailability() !== 'available' || await Notification.requestPermission() !== 'granted') return null
  const registration = await navigator.serviceWorker.getRegistration('/')
  if (!registration) throw new Error('Service worker unavailable')
  const ready = registration.active ? registration : await navigator.serviceWorker.ready
  let current = await ready.pushManager.getSubscription()
  const previous = browserEnrollment()
  if (current && (previous?.accountId !== accountId || previous.publicKey !== publicKey)) {
    if (!await current.unsubscribe()) throw new Error('Cannot clear browser subscription')
    current = null
  }
  if (!current) current = await ready.pushManager.subscribe({
    userVisibleOnly: true, applicationServerKey: applicationServerKey(publicKey),
  })
  localStorage.setItem(enrollmentKey, JSON.stringify({
    accountId, publicKey, deviceId: previous?.accountId === accountId && previous.publicKey === publicKey ? previous.deviceId : null,
  } satisfies BrowserEnrollment))
  const data = current.toJSON()
  if (!data.endpoint || !data.keys?.p256dh || !data.keys.auth) throw new Error('Incomplete subscription')
  return { endpoint: data.endpoint, keys: { p256dh: data.keys.p256dh, auth: data.keys.auth } }
}

export function rememberBrowserDevice(accountId: string, deviceId: string) {
  const current = browserEnrollment()
  if (current?.accountId === accountId) localStorage.setItem(enrollmentKey, JSON.stringify({ ...current, deviceId }))
}

async function clearBrowserSubscription() {
  const enrolled = await subscription()
  if (enrolled && !await enrolled.unsubscribe() && await subscription()) {
    throw new Error('Cannot clear browser subscription')
  }
  localStorage.removeItem(enrollmentKey)
}

export async function removeLocalBrowserDevice(accountId: string, deviceId: string) {
  const current = browserEnrollment()
  if (current?.accountId === accountId && current.deviceId === deviceId) await clearBrowserSubscription()
}

export async function removeBrowserPush(session: Session) {
  const current = browserEnrollment()
  const csrf = csrfToken(session)
  const retire = async () => {
    if (!csrf || current?.accountId !== session.accountId || !current.deviceId) return
    const controller = new AbortController()
    const timeout = window.setTimeout(() => controller.abort(), 2000)
    try {
      await api(`/push/devices/${current.deviceId}`, {
        method: 'DELETE', body: '{}', csrf, key: crypto.randomUUID(), signal: controller.signal,
      })
    } finally {
      window.clearTimeout(timeout)
    }
  }
  await Promise.allSettled([clearBrowserSubscription(), retire()])
}

export async function removeOtherBrowserPush(accountId: string) {
  const previous = browserEnrollment()
  if (!previous || previous.accountId === accountId) return
  try {
    const enrolled = await subscription()
    if (browserEnrollment()?.accountId !== previous.accountId) return
    if (!enrolled || await enrolled.unsubscribe()) localStorage.removeItem(enrollmentKey)
  } catch {
    // The enrollment flow retries cleanup before another account subscribes.
  }
}
