<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ApiError, api, errorMessage, handleAccessError, useCommand } from '../api'
import type { NotificationPreferences, PushConfiguration, PushDevice } from '../notifications'
import { enrollBrowserPush, pushAvailability, rememberBrowserDevice, removeLocalBrowserDevice } from '../pwa'
import type { Session } from '../wire'

const props = defineProps<{ session: Session }>()
const preferences = ref<NotificationPreferences>()
const configuration = ref<PushConfiguration>()
const devices = ref<PushDevice[]>([])
const availability = ref(pushAvailability())
const label = ref('')
const enrolling = ref(false)
const loadFailed = ref(false)
const status = ref('')
const { busy, error, showError, submit } = useCommand(() => props.session)
const blocked = computed(() => busy.value || enrolling.value)

const browserMessage = computed(() => {
  if (availability.value === 'home-screen') return '请先将库房添加到主屏幕，再从主屏幕打开并启用推送。'
  if (availability.value === 'unsupported') return '此浏览器无法启用设备推送。'
  if (availability.value === 'denied') return '浏览器已拒绝通知权限。可在浏览器设置中更改权限。'
  return ''
})

async function load() {
  loadFailed.value = false
  try {
    [preferences.value, configuration.value, { rows: devices.value }] = await Promise.all([
      api<NotificationPreferences>('/notifications/preferences'),
      api<PushConfiguration>('/push/config'),
      api<{ rows: PushDevice[] }>('/push/devices'),
    ])
  } catch (failure) {
    if (failure instanceof ApiError && handleAccessError(failure)) return
    loadFailed.value = true
  }
}
onMounted(load)

async function save() {
  if (!preferences.value) return
  status.value = ''
  const saved = await submit<NotificationPreferences>('/notifications/preferences', preferences.value, 'PUT')
  if (saved) {
    preferences.value = saved
    status.value = '通知偏好已保存。'
  }
}

async function enroll() {
  if (blocked.value || !configuration.value?.publicKey || !label.value.trim()) return
  enrolling.value = true
  status.value = ''
  try {
    const browser = await enrollBrowserPush(props.session.accountId, configuration.value.publicKey)
    if (!browser) {
      status.value = '浏览器未授予通知权限。'
      return
    }
    const device = await submit<PushDevice>('/push/devices', { ...browser, label: label.value.trim() })
    if (device) {
      rememberBrowserDevice(props.session.accountId, device.id)
      await load()
      label.value = ''
      status.value = '已启用此设备的推送。'
    }
  } catch {
    await showError(new ApiError(0, 'PUSH_UNAVAILABLE'))
  } finally {
    availability.value = pushAvailability()
    enrolling.value = false
  }
}

async function test(device: PushDevice) {
  status.value = ''
  if (await submit(`/push/devices/${device.id}/test`, {})) status.value = '测试通知已排队。'
}

async function remove(device: PushDevice) {
  status.value = ''
  if (await submit(`/push/devices/${device.id}`, {}, 'DELETE')) {
    device.enabled = false
    try {
      await removeLocalBrowserDevice(props.session.accountId, device.id)
      status.value = '已停用此设备的推送。'
    } catch {
      status.value = '已停用此设备的推送。浏览器订阅未能移除。'
    }
  }
}
</script>

<template>
  <section class="panel stack" aria-labelledby="notification-settings">
    <h2 id="notification-settings">通知设置</h2>
    <p v-if="status" role="status">{{ status }}</p>
    <p v-if="error" ref="errorSummary" class="error" role="alert" tabindex="-1">
      {{ error.code === 'PUSH_UNAVAILABLE' ? '无法启用浏览器推送，请重试。' : errorMessage(error) }}
    </p>
    <template v-if="preferences && configuration">
      <form class="stack" @submit.prevent="save">
        <label class="touch flex items-center gap-2">
          <input v-model="preferences.pushEvents" type="checkbox" :disabled="blocked">
          推送库存流动、更正和盘点通知
        </label>
        <label class="touch flex items-center gap-2">
          <input v-model="preferences.dailyExpiryDigest" type="checkbox" :disabled="blocked">
          每日效期提醒
        </label>
        <UButton class="touch w-fit" type="submit" :disabled="blocked">保存通知偏好</UButton>
      </form>
      <h3>设备推送</h3>
      <p v-if="!configuration.available">站点尚未配置设备推送。</p>
      <p v-else-if="browserMessage">{{ browserMessage }}</p>
      <form v-else class="stack" @submit.prevent="enroll">
        <div class="field">
          <label for="notification-device">设备名称</label>
          <input id="notification-device" v-model.trim="label" class="touch" required maxlength="120" :disabled="blocked">
        </div>
        <UButton class="touch w-fit" type="submit" :disabled="blocked">在此设备上启用推送</UButton>
      </form>
      <ul v-if="devices.length" class="stack">
        <li v-for="device in devices" :key="device.id" class="border-t py-2">
          <p class="break-words">{{ device.label }} · {{ device.enabled ? '已启用' : '已停用' }}</p>
          <div v-if="device.enabled" class="flex flex-wrap gap-2">
            <UButton class="touch" color="neutral" variant="outline" :disabled="blocked || !configuration.available"
              :aria-label="`向${device.label}发送测试通知`" @click="test(device)">发送测试</UButton>
            <UButton class="touch" color="neutral" variant="outline" :disabled="blocked"
              :aria-label="`移除${device.label}的推送`" @click="remove(device)">移除</UButton>
          </div>
        </li>
      </ul>
    </template>
    <template v-else-if="loadFailed">
      <p role="alert">无法读取通知设置。</p>
      <UButton class="touch w-fit" type="button" @click="load">重新读取通知设置</UButton>
    </template>
    <p v-else role="status">正在读取通知设置…</p>
  </section>
</template>
