<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { ApiError, api } from '../../api'
import { requireLogin } from '../../privacy'
import type { PageRows } from '../../wire'

type Place = { id: string; label: string; codePath: string }
const model = defineModel<string | null>({ required: true })
const places = ref<Place[]>([])
const failed = ref(false)
const loading = ref(true)

onMounted(async () => {
  try {
    let cursor: string | null = null
    do {
      const suffix = cursor ? `&cursor=${encodeURIComponent(cursor)}` : ''
      const page: PageRows<Place> = await api(`/places?includeRetired=true&limit=200${suffix}`)
      places.value.push(...page.rows)
      cursor = page.nextCursor
    } while (cursor)
  } catch (error) {
    places.value = []
    if (error instanceof ApiError && error.status === 401) requireLogin()
    failed.value = true
  } finally {
    loading.value = false
  }
})
</script>

<template>
  <label class="field">
    <span>库位范围</span>
    <select v-if="!failed" v-model="model" class="touch" :disabled="loading">
      <option :value="null">所有可查看库位</option>
      <option v-if="model && !places.some(place => place.id === model)" :value="model">当前选择</option>
      <option v-for="place in places" :key="place.id" :value="place.id">{{ place.label }} · {{ place.codePath }}</option>
    </select>
    <input v-else :value="model ?? ''" class="touch" placeholder="库位标识"
      @input="model = ($event.target as HTMLInputElement).value || null">
  </label>
</template>
