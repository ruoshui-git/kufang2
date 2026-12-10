<script setup lang="ts">
import { computed, ref } from 'vue'
import FieldInput from './FieldInput.vue'
import { errorMessage, useCommand } from '../api'
import type { ActivityType, Session } from '../wire'

const props = defineProps<{ session: Session; types: ActivityType[] }>()
const { busy, error, submit } = useCommand(() => props.session)
const selected = ref('')
const row = computed(() => props.types.find(type => type.id === selected.value))
const label = ref('')
const position = ref('0')
const active = ref(true)
let id: string = crypto.randomUUID()
function choose() {
  id = row.value?.id ?? crypto.randomUUID()
  label.value = row.value?.label ?? ''
  position.value = String(row.value?.position ?? 0)
  active.value = row.value?.active ?? true
}
async function save() {
  const fields = { label: label.value, position: Number(position.value), active: active.value }
  const result = row.value
    ? await submit(`/activities/types/${id}`, { ...fields, expectedVersion: row.value.version }, 'PUT')
    : await submit('/activities/types', { id, ...fields })
  if (result) location.reload()
}
async function remove() {
  if (!row.value || !window.confirm(`删除活动类型“${row.value.label}”？`)) return
  const result = await submit(`/activities/types/${id}`, { expectedVersion: row.value.version }, 'DELETE')
  if (result) location.reload()
}
</script>

<template>
  <UCollapsible class="grid gap-2">
    <UButton color="neutral" variant="outline" trailing-icon="i-lucide-chevron-down" class="group touch w-fit"
      :ui="{ trailingIcon: 'group-aria-expanded:rotate-180' }">活动类型</UButton>
    <template #content>
      <UCard>
        <form class="stack" aria-label="维护活动类型" @submit.prevent="save">
          <fieldset class="stack" :disabled="busy">
            <div class="fields">
              <div class="field">
                <label for="activity-type-choice">维护记录</label>
                <select id="activity-type-choice" v-model="selected" class="touch" @change="choose">
                  <option value="">新建类型</option>
                  <option v-for="type in types" :key="type.id" :value="type.id">{{ type.label }}</option>
                </select>
              </div>
              <FieldInput id="activity-type-name" v-model="label" label="类型名称" required />
              <FieldInput id="activity-type-position" v-model="position" label="排序位置" type="number" min="0" max="2147483647" required />
            </div>
            <label class="place-choice touch"><input v-model="active" type="checkbox" /> 启用类型</label>
            <p v-if="error" ref="errorSummary" tabindex="-1" class="error" role="alert">{{ errorMessage(error) }}</p>
            <div class="actions">
              <UButton class="touch" type="submit">保存类型</UButton>
              <UButton v-if="row" class="touch" type="button" color="error" variant="outline" @click="remove">删除类型</UButton>
            </div>
          </fieldset>
        </form>
      </UCard>
    </template>
  </UCollapsible>
</template>
