<script setup lang="ts">
import { computed } from 'vue'
import EditorDate from './EditorDate.vue'
import EditorText from './EditorText.vue'
import type { EditorAsync } from '../../editorAsync'
import { siteCivil } from '../../locale'

defineProps<{ id: string; disabled?: boolean; invalid?: boolean; label?: string; automaticLabel?: string; editor?: EditorAsync }>()
const civil = defineModel<string>({ required: true })
const day = computed({
  get: () => civil.value.split('T')[0] ?? '',
  set: value => { civil.value = value + 'T' + time.value },
})
const time = computed({
  get: () => civil.value.split('T')[1] ?? '',
  set: value => { civil.value = day.value + 'T' + value },
})
function toggle() {
  civil.value = civil.value ? '' : siteCivil(new Date().toISOString())
}
</script>

<template>
  <section class="stack border-b border-[var(--separator)] pb-3" :aria-label="label ?? '生效时间'">
    <div class="actions">
      <span class="muted">{{ civil ? (label ?? '生效时间') + '（纽约时间）' : automaticLabel ?? '确认时自动记录当前时间。' }}</span>
      <UButton type="button" color="primary" variant="ghost" class="touch" :disabled="disabled"
        :aria-expanded="!!civil" :aria-controls="civil ? id + '-fields' : undefined" @click="toggle">
        {{ civil ? '使用自动时间' : '指定时间' }}
      </UButton>
    </div>
    <template v-if="civil">
      <div :id="id + '-fields'" class="fields">
        <EditorDate :id="id + '-date'" v-model="day" label="日期（纽约）" :disabled="disabled" :invalid="invalid" :editor="editor" />
        <EditorText :id="id" v-model="time" label="时间（纽约，24 小时制）" placeholder="HH:mm:ss"
          autocomplete="off" :disabled="disabled" :invalid="invalid" />
      </div>
      <slot />
    </template>
  </section>
</template>
