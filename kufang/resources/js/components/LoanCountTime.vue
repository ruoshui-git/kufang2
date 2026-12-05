<script setup lang="ts">
import { computed, useId } from 'vue'
import FieldInput from './FieldInput.vue'
import { localInstants } from '../movement'
import { siteZone } from '../locale'

defineProps<{ label: string; hint: string }>()
const civil = defineModel<string>('civil', { required: true })
const offset = defineModel<string>('offset', { required: true })
const id = useId()
const choices = computed(() => civil.value ? localInstants(civil.value) : [])
</script>

<template>
  <div class="stack">
    <FieldInput :id="id" v-model="civil" :label="label" type="datetime-local" step="1" @update:model-value="offset = ''" />
    <p class="muted">{{ siteZone }} · {{ hint }}</p>
    <div v-if="choices.length > 1" class="field">
      <label :for="`${id}-offset`">选择对应的 UTC 时间</label>
      <select :id="`${id}-offset`" v-model="offset" class="touch">
        <option value="">选择时间</option>
        <option v-for="choice in choices" :key="choice" :value="choice">{{ choice }}</option>
      </select>
    </div>
    <p v-if="civil && !choices.length" class="error" role="status">此本地时间不存在，请重新选择。</p>
  </div>
</template>
