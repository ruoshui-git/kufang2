<script setup lang="ts">
import { nextTick, ref } from 'vue'
import { ApiError, api } from './api'
import { csrfToken, requireLogin, takeAccessDenial } from './privacy'
import type { Session } from './wire'

const { session } = defineProps<{ session: Session | null }>()
const busy = ref(false)
const logoutError = ref<HTMLElement>()
const failed = ref(false)
const accessDenied = takeAccessDenial()

function focusContent() {
  document.getElementById('main')?.focus()
}

async function signOut() {
  if (!session || busy.value) return
  const csrf = csrfToken(session)
  if (!csrf) {
    requireLogin()
    return
  }
  busy.value = true
  failed.value = false
  try {
    await api('/session', { method: 'DELETE', csrf })
    requireLogin()
  } catch (error) {
    if (error instanceof ApiError && (error.status === 401 || error.code === 'CSRF')) {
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
  <a class="skip" href="#main" @click.prevent="focusContent">Skip to content</a>
  <header v-if="session">
    <nav aria-label="Main navigation">
      <a href="/holdings">Holdings</a>
      <button type="button" :disabled="busy" @click="signOut">
        {{ busy ? 'Signing out…' : 'Sign out' }}
      </button>
    </nav>
    <p v-if="failed" ref="logoutError" tabindex="-1" role="alert">
      Sign-out could not be confirmed. Try again.
    </p>
  </header>
  <main id="main" tabindex="-1">
    <p v-if="accessDenied" role="alert">Your account does not have permission for this action.</p>
    <slot />
  </main>
</template>
