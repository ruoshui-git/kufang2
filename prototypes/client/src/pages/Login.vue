<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { nextTick, ref } from 'vue'
import Shell from '../Shell.vue'
import { ApiError, api, errorMessage } from '../api'
import { forgetLogin, rememberLogin } from '../privacy'
import type { LoginResult } from '../wire'

const login = ref('')
const password = ref('')
const busy = ref(false)
const error = ref<ApiError>()
const errorSummary = ref<HTMLElement>()

forgetLogin()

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
    window.location.replace('/holdings')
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
  <Head title="Sign in" />
  <Shell :session="null">
    <h1>Sign in to Kufang</h1>
    <p v-if="error" ref="errorSummary" tabindex="-1" role="alert">
      {{ errorMessage(error, { '/login': 'Username', '/password': 'Password' }) }}
    </p>
    <form @submit.prevent="signIn">
      <div>
        <label for="username">Username</label>
        <input id="username" v-model="login" name="username" autocomplete="username"
          :disabled="busy" required />
      </div>
      <div>
        <label for="password">Password</label>
        <input id="password" v-model="password" name="password" type="password"
          autocomplete="current-password" :disabled="busy" required />
      </div>
      <button type="submit" :disabled="busy">{{ busy ? 'Signing in…' : 'Sign in' }}</button>
    </form>
  </Shell>
</template>
