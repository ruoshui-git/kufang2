<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { nextTick, ref } from 'vue'
import Shell from '../OperatorShell.vue'
import FieldInput from '../components/FieldInput.vue'
import { ApiError, api, errorMessage } from '../api'
import { csrfToken, forgetLogin, rememberLogin } from '../privacy'
import { destinations } from '../operatorRoutes'
import type { LoginResult, Session } from '../wire'

const { session } = defineProps<{ session: Session | null; data: null }>()
const login = ref('')
const password = ref('')
const busy = ref(false)
const error = ref<ApiError>()
const errorSummary = ref<HTMLElement>()
const canContinue = session && csrfToken(session)
if (!canContinue) forgetLogin()

async function signIn() {
  if (busy.value) return
  busy.value = true
  error.value = undefined
  try {
    const data = await api<LoginResult>('/session', {
      method: 'POST',
      body: JSON.stringify({ login: login.value, password: password.value }),
    })
    rememberLogin(data)
    window.location.replace(destinations.home.href)
  } catch (failure) {
    error.value = failure instanceof ApiError ? failure : new ApiError(0, 'NETWORK')
    await nextTick()
    errorSummary.value?.focus()
  } finally {
    password.value = ''
    busy.value = false
  }
}
</script>

<template>
  <Head title="登录" />
  <Shell :session="canContinue ? session : null">
    <section class="login-panel panel stack">
      <h1>登录库房</h1>
      <UButton v-if="canContinue" class="touch justify-center" :to="destinations.home.href" external>进入库房</UButton>
      <form v-else class="stack" aria-label="登录" @submit.prevent="signIn">
        <p v-if="error" ref="errorSummary" class="error" tabindex="-1" role="alert">
          {{ errorMessage(error, { '/login': '账号', '/password': '密码' }) }}
        </p>
        <FieldInput id="username" v-model="login" label="账号" name="username" autocomplete="username"
          autocapitalize="none" spellcheck="false" :disabled="busy" required />
        <FieldInput id="password" v-model="password" label="密码" name="password" type="password"
          autocomplete="current-password" :disabled="busy" required />
        <UButton class="touch mt-2 justify-center" type="submit" :disabled="busy">
          {{ busy ? '正在登录…' : '登录' }}
        </UButton>
      </form>
    </section>
  </Shell>
</template>
