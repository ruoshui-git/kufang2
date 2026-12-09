<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watchEffect } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { useMediaQuery, useResizeObserver } from '@vueuse/core'
import { ApiError, api } from './api'
import { csrfToken, refreshScope, requireLogin, takeAccessDenial } from './privacy'
import { currentBrowserPushDevice, removeOtherBrowserPush } from './pwa'
import { destinations, moreLinks, routeContext, routePathname, stockLinks } from './operatorRoutes'
import type { DisplayPreference, LoginResult, Session } from './wire'

const { session } = defineProps<{ session: Session | null }>()
const page = usePage<{
  displayPreferences?: DisplayPreference
  uiEnvironment?: 'development' | 'sample' | 'staging' | null
}>()
const context = computed(() => routeContext(page.url))
const desktop = useMediaQuery('(min-width: 1024px)')
const header = ref<HTMLElement>()
const nav = ref<HTMLElement>()
const environmentLabels = { development: '开发', sample: '演示', staging: '预发布' }
const environment = computed(() => page.props.uiEnvironment ?? null)
const parent = computed(() => destinations[context.value.destination])
const breadcrumbs = computed(() => context.value.pathname === routePathname(parent.value.href) || context.value.pathname.startsWith('/admin')
  ? []
  : [{ label: parent.value.label, to: parent.value.href, external: true }])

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
        <span class="brand">库房</span>
        <UBadge v-if="environment" class="environment-badge" :data-environment="environment" :label="environmentLabels[environment]" />
      </div>
      <nav v-if="session && (desktop || !context.editor)" ref="nav" aria-label="主导航" class="operator-nav">
        <div v-for="(destination, key) in destinations" :key="key" class="operator-destination">
          <UButton :to="destination.href" external color="neutral" variant="ghost"
            class="operator-link" :aria-current="key === context.destination ? 'page' : undefined">
            {{ destination.label }}
          </UButton>
          <UDropdownMenu v-if="desktop && key === 'stock'" :items="stockLinks">
            <UButton color="neutral" variant="ghost" icon="i-lucide-chevron-down"
              aria-label="展开库存导航" class="operator-link operator-disclosure" />
          </UDropdownMenu>
        </div>
      </nav>
      <div v-if="session" class="operator-shortcuts" role="group" aria-label="快捷入口">
        <UTooltip :text="moreLinks.inbox.label">
          <UButton :to="moreLinks.inbox.href" external color="neutral" variant="ghost" icon="i-lucide-bell"
            :aria-label="moreLinks.inbox.label" class="touch operator-link" />
        </UTooltip>
        <UTooltip :text="moreLinks.exports.label">
          <UButton :to="moreLinks.exports.href" external color="neutral" variant="ghost" icon="i-lucide-list-checks"
            :aria-label="moreLinks.exports.label" class="touch operator-link" />
        </UTooltip>
        <UTooltip :text="moreLinks.display.label">
          <UButton :to="moreLinks.display.href" external color="neutral" variant="ghost" icon="i-lucide-settings-2"
            :aria-label="moreLinks.display.label" class="touch operator-link" />
        </UTooltip>
        <UButton class="touch operator-link" color="neutral" variant="ghost" type="button" :disabled="busy" @click="signOut">
          {{ busy ? '正在退出…' : '退出登录' }}
        </UButton>
      </div>
    </div>
    <p v-if="failed" ref="logoutError" class="bar error" tabindex="-1" role="alert">
      无法确认是否已退出，请重试。
    </p>
  </header>
  <main id="main" class="content" tabindex="-1">
    <nav v-if="session && !desktop && context.destination === 'stock'" aria-label="库存导航" class="actions">
      <UButton v-for="link in stockLinks" :key="link.to" :to="link.to" external class="touch"
        color="neutral" variant="ghost" :aria-current="routePathname(link.to) === context.pathname ? 'page' : undefined">{{ link.label }}</UButton>
    </nav>
    <UBreadcrumb v-if="session && breadcrumbs.length && (desktop || context.destination !== 'stock')" aria-label="当前位置" :items="breadcrumbs" />
    <p v-if="accessDenied" class="error" role="alert">当前账号无权执行此操作。</p>
    <slot />
  </main>
</template>
