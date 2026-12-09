import { router } from '@inertiajs/vue3'
import { clearStockPositions, collectStockTraversal, noteStockTraversal } from './components/browse/stockPosition'
import { clearDraftRecovery, recoveryAccountKey, setDraftRecoveryAccount } from './draftRecovery'
import { removeBrowserPush } from './pwa'
import type { LoginResult, Session } from './wire'

const csrfKey = 'kufang.csrf'
const deniedKey = 'kufang.access-denied'
let leaving = false
let currentSession: Session | null = null

export function rememberLogin(login: LoginResult) {
  sessionStorage.setItem(csrfKey, JSON.stringify(login))
}

export function forgetLogin() {
  sessionStorage.removeItem(csrfKey)
  sessionStorage.removeItem(deniedKey)
  clearStockPositions()
  clearDraftRecovery()
}

export function takeAccessDenial() {
  const denied = sessionStorage.getItem(deniedKey) === 'yes'
  sessionStorage.removeItem(deniedKey)
  return denied
}

function sameSession(first: Session | null, second: Session | null) {
  return first?.accountId === second?.accountId && first?.expiresAt === second?.expiresAt
}

export function csrfToken(session: Session) {
  try {
    const login: LoginResult | null = JSON.parse(sessionStorage.getItem(csrfKey) ?? 'null')
    if (login && sameSession(login, session)) return login.csrfToken
  } catch {
    forgetLogin()
  }
  return null
}

function removeInitialProps() {
  document.querySelector('script[type="application/json"][data-page="app"]')?.remove()
  document.getElementById('app')?.removeAttribute('data-page')
}

function conceal() {
  const root = document.getElementById('app')
  if (root) {
    root.hidden = true
    root.replaceChildren()
  }
  removeInitialProps()
  router.clearHistory()
}

export function takeInitialPage(page: { props: object; encryptHistory?: boolean }) {
  currentSession = 'session' in page.props ? page.props.session as Session | null : null
  setDraftRecoveryAccount(currentSession?.accountId ?? null)
  page.encryptHistory = true
  removeInitialProps()
}

export function refreshScope(accessDenied = false, restoreBrowse = false) {
  if (leaving) return
  leaving = true
  if (accessDenied) sessionStorage.setItem(deniedKey, 'yes')
  if (restoreBrowse) noteStockTraversal()
  else clearStockPositions()
  conceal()
  window.location.reload()
}

export function requireLogin(cleanup?: Promise<void>) {
  if (leaving) return
  leaving = true
  forgetLogin()
  conceal()
  void (cleanup ?? removeBrowserPush()).then(() => window.location.replace('/login'))
}

export function installNavigationGuards() {
  window.addEventListener('storage', event => {
    if (event.key === recoveryAccountKey && currentSession && event.newValue !== currentSession.accountId) {
      refreshScope()
    }
  })
  // A new document from a traversal already has reauthorized props.
  const navigation = performance.getEntriesByType('navigation')[0] as PerformanceNavigationTiming | undefined
  collectStockTraversal(navigation?.type === 'back_forward')
  if (navigation?.type === 'back_forward') window.history.replaceState(null, '')

  // The capture handler runs before Inertia can restore an earlier page from history.
  window.addEventListener('popstate', event => {
    event.stopImmediatePropagation()
    refreshScope(false, true)
  }, { capture: true })
  window.addEventListener('pagehide', () => {
    leaving = true
    conceal()
  })
  window.addEventListener('pageshow', event => {
    if (event.persisted) {
      noteStockTraversal()
      window.location.reload()
    }
  })

  router.on('beforeUpdate', event => {
    const page = event.detail.page
    page.encryptHistory = true
    const session = (page.props.session ?? null) as Session | null
    if (!sameSession(currentSession, session)) {
      forgetLogin()
      // The response only contains partial props. Fetch a whole authorized document.
      if (session) {
        leaving = true
        conceal()
        window.location.replace(page.url)
      } else {
        requireLogin()
      }
    }
  })

  router.on('httpException', event => {
    const status = event.detail.response.status
    if (status === 401) {
      event.preventDefault()
      requireLogin()
    } else if (status === 403 || status === 404) {
      event.preventDefault()
      refreshScope(status === 403)
    }
  })
}
