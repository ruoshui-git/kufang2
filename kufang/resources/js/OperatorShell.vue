<script setup lang="ts">
import { nextTick, onMounted, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { ApiError, api } from './api'
import { csrfToken, refreshScope, requireLogin, takeAccessDenial } from './privacy'
import { currentBrowserPushDevice, removeOtherBrowserPush } from './pwa'
import type { LoginResult, Session } from './wire'

const { session } = defineProps<{ session: Session | null }>()
const page = usePage<{
  adminSections?: string[]
  displayPreferences?: { density: 'comfortable' | 'compact'; textSize: 'normal' | 'large' }
}>()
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
  <header v-if="session" class="site-header">
    <div class="bar">
      <span class="brand">库房</span>
      <nav aria-label="主导航" class="flex flex-wrap">
        <a class="text-link touch px-2" href="/dashboard">首页</a>
        <a class="text-link touch px-2" href="/holdings">库存</a>
        <a class="text-link touch px-2" href="/operations">作业</a>
        <a class="text-link touch px-2" href="/saved-views">保存的视图</a>
        <a class="text-link touch px-2" href="/inbox">收件箱</a>
        <a v-if="page.props.adminSections?.length" class="text-link touch px-2" href="/admin">管理</a>
      </nav>
      <UButton class="touch" color="neutral" variant="outline" type="button" :disabled="busy" @click="signOut">
        {{ busy ? '正在退出…' : '退出登录' }}
      </UButton>
    </div>
    <p v-if="failed" ref="logoutError" class="bar error" tabindex="-1" role="alert">
      无法确认是否已退出，请重试。
    </p>
  </header>
  <main id="main" class="content" tabindex="-1"
    :data-density="page.props.displayPreferences?.density" :data-text-size="page.props.displayPreferences?.textSize">
    <p v-if="accessDenied" class="error" role="alert">当前账号无权执行此操作。</p>
    <slot />
  </main>
</template>
