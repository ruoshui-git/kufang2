import { router } from '@inertiajs/vue3'
import type { LoginResult, Session } from './wire'

const csrfKey = 'kufang.p3b.csrf'
const deniedKey = 'kufang.p3b.access-denied'
let leaving = false

export function rememberLogin(login: LoginResult) {
  sessionStorage.setItem(csrfKey, JSON.stringify(login))
}

export function forgetLogin() {
  sessionStorage.removeItem(csrfKey)
  sessionStorage.removeItem(deniedKey)
}

export function takeAccessDenial() {
  const denied = sessionStorage.getItem(deniedKey) === 'yes'
  sessionStorage.removeItem(deniedKey)
  return denied
}

export function csrfToken(session: Session) {
  try {
    const login: LoginResult | null = JSON.parse(sessionStorage.getItem(csrfKey) ?? 'null')
    if (login?.accountId === session.accountId && login.expiresAt === session.expiresAt) {
      return login.csrfToken
    }
  } catch {
    sessionStorage.removeItem(csrfKey)
  }
  return null
}

function conceal() {
  // Synchronous so cached DOM is already concealed when the browser leaves the document.
  const root = document.getElementById('app')
  if (root) {
    root.hidden = true
    root.replaceChildren()
    root.removeAttribute('data-page')
  }
  router.clearHistory()
}

export function refreshScope(accessDenied = false) {
  if (leaving) return
  leaving = true
  if (accessDenied) sessionStorage.setItem(deniedKey, 'yes')
  conceal()
  window.location.reload()
}

export function requireLogin() {
  if (leaving) return
  leaving = true
  forgetLogin()
  conceal()
  window.location.replace('/login')
}

export function installNavigationGuards() {
  // A newly fetched document already contains fresh props. Avoid Inertia's initial
  // back/forward restoration from that history entry.
  const navigation = performance.getEntriesByType('navigation')[0] as PerformanceNavigationTiming | undefined
  if (navigation?.type === 'back_forward') window.history.replaceState(null, '')

  // Register before Inertia installs its own popstate handler and restores page props.
  window.addEventListener('popstate', event => {
    event.stopImmediatePropagation()
    refreshScope()
  }, { capture: true })
  window.addEventListener('pagehide', conceal)
  window.addEventListener('pageshow', event => {
    if (event.persisted) {
      window.location.reload()
    }
  })

  router.on('beforeUpdate', event => {
    event.detail.page.encryptHistory = true
  })

  router.on('invalid', event => {
    const status = event.detail.response.status
    if (status === 401) {
      event.preventDefault()
      requireLogin()
    } else if (status === 403 || status === 404) {
      event.preventDefault()
      refreshScope()
    }
  })
}
