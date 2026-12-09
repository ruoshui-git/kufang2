<script setup lang="ts">
import { ref } from 'vue'

defineProps<{ id: string; label: string; disabled?: boolean; required?: boolean; invalid?: boolean }>()
const value = defineModel<string>({ required: true })
const open = ref(false)
function select(date: unknown) {
  if (!date || typeof date !== 'object' || !('calendar' in date)) return
  value.value = date.toString()
  open.value = false
}
</script>

<template>
  <UFormField :label="label" :required="required">
    <UInput :id="id" v-model="value" :required="required" :disabled="disabled" :aria-invalid="invalid || undefined"
      placeholder="YYYY-MM-DD" autocomplete="off" class="w-full" :ui="{ base: 'touch text-base' }">
      <template #trailing>
        <UPopover v-model:open="open" :ui="{ content: 'z-[calc(var(--layer-overlay)+1)]' }">
          <UButton type="button" icon="i-lucide-calendar-days" color="neutral" variant="ghost" class="touch"
            :aria-label="'选择' + label" :disabled="disabled" />
          <template #content>
            <UCalendar locale="zh-CN" class="p-2" @update:model-value="select" />
          </template>
        </UPopover>
      </template>
    </UInput>
  </UFormField>
</template>
