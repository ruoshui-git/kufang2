import { router } from '@inertiajs/vue3'
import type { LoginResult, Session } from './wire'

const csrfKey = 'kufang.p3b.csrf'
let leaving = false

export function rememberLogin(login: LoginResult) {
  sessionStorage.setItem(csrfKey, JSON.stringify(login))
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

export function refreshScope() {
  if (leaving) return
  leaving = true
  conceal()
  window.location.reload()
}

export function requireLogin() {
  if (leaving) return
  leaving = true
  sessionStorage.removeItem(csrfKey)
  conceal()
  window.location.replace('/login')
}

export function installNavigationGuards() {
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
