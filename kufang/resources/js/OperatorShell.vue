<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watchEffect } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { useMediaQuery, useResizeObserver } from '@vueuse/core'
import { ApiError, api } from './api'
import InboxBell from './components/InboxBell.vue'
import { csrfToken, refreshScope, requireLogin, takeAccessDenial } from './privacy'
import { currentBrowserPushDevice, removeOtherBrowserPush } from './pwa'
import { destinations, moreLinks, routeContext, routePathname, stockLinks } from './operatorRoutes'
import type { DisplayPreference, LoginResult, Session } from './wire'

const { session, inboxUnreadCount } = defineProps<{ session: Session | null; inboxUnreadCount?: number }>()
const page = usePage<{
  displayPreferences?: DisplayPreference
  accountLabel?: string | null
  uiEnvironment?: 'development' | 'sample' | 'staging' | null
}>()
const context = computed(() => routeContext(page.url))
const desktop = useMediaQuery('(min-width: 1024px)')
const header = ref<HTMLElement>()
const nav = ref<HTMLElement>()
const environmentLabels = { development: '开发', sample: '演示', staging: '预发布' }
const environment = computed(() => page.props.uiEnvironment ?? null)
const parent = computed(() => destinations[context.value.destination])
const breadcrumbs = computed(() => context.value.destination === 'home' || context.value.pathname.startsWith('/admin') ? []
  : [
      { label: '库房', to: destinations.home.href, external: true },
      { label: parent.value.label, to: parent.value.href, external: true },
      ...stockLinks.filter(link => link.to !== parent.value.href && routePathname(link.to) === context.value.pathname),
    ])

function measureChrome() {
  const style = document.documentElement.style
  style.setProperty('--operator-header-height', `${header.value?.getBoundingClientRect().height ?? 0}px`)
  style.setProperty('--operator-bottom-height', `${desktop.value ? 0 : nav.value?.getBoundingClientRect().height ?? 0}px`)
}

useResizeObserver([header, nav], measureChrome)
watchEffect(() => {
  document.documentElement.dataset.density = page.props.displayPreferences?.displayDensity ?? 'balanced'
  document.documentElement.dataset.textSize = page.props.displayPreferences?.textSize ?? 'normal'
  measureChrome()
}, { flush: 'post' })
onBeforeUnmount(() => {
  const style = document.documentElement.style
  style.removeProperty('--operator-header-height')
  style.removeProperty('--operator-bottom-height')
})

const busy = ref(false)
const logoutError = ref<HTMLElement>()
const failed = ref(false)
const accessDenied = takeAccessDenial()
const accountMenu = computed(() => [
  [{ label: moreLinks.display.label, to: moreLinks.display.href, external: true, icon: 'i-lucide-settings-2' }],
  [{ label: '退出登录', icon: 'i-lucide-log-out', disabled: busy.value, onSelect: () => void signOut() }],
])

onMounted(() => {
  if (session) void removeOtherBrowserPush(session.accountId)
})

function focusContent() {
  document.getElementById('main')?.focus()
}

async function signOut() {
  if (!session || busy.value) return
  const pushDevice = currentBrowserPushDevice(session.accountId)
  const revoke = (csrf: string) => api('/session', { method: 'DELETE', csrf, pushDevice })
  busy.value = true
  failed.value = false
  try {
    const csrf = csrfToken(session)
    if (csrf) {
      try {
        await revoke(csrf)
        requireLogin()
        return
      } catch (error) {
        if (!(error instanceof ApiError) || error.code !== 'CSRF') throw error
      }
    }
    const recovery = await api<LoginResult>('/session/logout-token', { method: 'POST', body: '{}' })
    if (recovery.accountId !== session.accountId || recovery.expiresAt !== session.expiresAt) {
      refreshScope()
      return
    }
    await revoke(recovery.csrfToken)
    requireLogin()
  } catch (error) {
    if (error instanceof ApiError && error.status === 401) {
      requireLogin()
      return
    }
    failed.value = true
    await nextTick()
    logoutError.value?.focus()
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <a class="skip" href="#main" @click.prevent="focusContent">跳到主要内容</a>
  <header v-if="session || environment" ref="header" class="site-header">
    <div class="bar">
      <div class="operator-brand">
        <span class="operator-brand-mark"><UIcon name="i-lucide-package" aria-hidden="true" /></span>
        <span class="brand">库房</span>
        <UBadge v-if="environment" class="environment-badge" :data-environment="environment" :label="environmentLabels[environment]" />
      </div>
      <nav v-if="session && (desktop || !context.editor)" ref="nav" aria-label="主导航" class="operator-nav">
        <div v-for="(destination, key) in destinations" :key="key" class="operator-destination" :data-active="key === context.destination">
          <UButton :to="destination.href" external color="neutral" variant="ghost" :icon="destination.icon"
            class="operator-link" :aria-current="key === context.destination ? 'page' : undefined">
            {{ destination.label }}
          </UButton>
          <UDropdownMenu v-if="desktop && key === 'stock'" :items="stockLinks" :content="{ align: 'start' }" :external-icon="false"
            :ui="{ content: 'z-[var(--layer-menu)]' }">
            <UButton color="neutral" variant="ghost" icon="i-lucide-chevron-down"
              aria-label="展开库存导航" class="operator-link operator-disclosure" />
          </UDropdownMenu>
        </div>
      </nav>
      <div v-if="session" class="operator-shortcuts" role="group" aria-label="快捷入口">
        <InboxBell :unread-count="inboxUnreadCount" />
        <UTooltip :text="moreLinks.exports.label">
          <UButton :to="moreLinks.exports.href" external color="neutral" variant="ghost" icon="i-lucide-list-checks"
            :aria-label="moreLinks.exports.label" class="touch operator-link" />
        </UTooltip>
        <UDropdownMenu :items="accountMenu" :external-icon="false" :content="{ align: 'end' }" :ui="{ content: 'z-[var(--layer-menu)]' }">
          <UButton class="touch operator-account" color="neutral" variant="outline" type="button" :loading="busy" aria-label="账户菜单">
            <UAvatar icon="i-lucide-user-round" size="xs" />
            <span v-if="page.props.accountLabel" class="operator-account-label" :title="page.props.accountLabel">{{ page.props.accountLabel }}</span>
            <UIcon name="i-lucide-chevron-down" aria-hidden="true" />
          </UButton>
        </UDropdownMenu>
      </div>
    </div>
    <p v-if="failed" ref="logoutError" class="bar error" tabindex="-1" role="alert">
      无法确认是否已退出，请重试。
    </p>
  </header>
  <main id="main" class="content" :class="{ 'operator-fluid': context.destination === 'stock' }" tabindex="-1">
    <nav v-if="session && !desktop && context.destination === 'stock'" aria-label="库存导航" class="operator-subnav">
      <UButton v-for="link in stockLinks" :key="link.to" :to="link.to" external class="touch"
        color="neutral" variant="ghost" :aria-label="link.label"
        :aria-current="routePathname(link.to) === context.pathname ? 'page' : undefined">{{ link.shortLabel }}</UButton>
    </nav>
    <UBreadcrumb v-if="session && breadcrumbs.length && (desktop || context.destination !== 'stock')" aria-label="当前位置" :items="breadcrumbs" />
    <p v-if="accessDenied" class="error" role="alert">当前账号无权执行此操作。</p>
    <slot />
  </main>
</template>
