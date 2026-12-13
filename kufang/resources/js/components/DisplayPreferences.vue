<script setup lang="ts">
import { router } from '@inertiajs/vue3'
import { ref, watch } from 'vue'
import { errorMessage, useCommand } from '../api'
import type { DisplayPreference, Session } from '../wire'

const props = defineProps<{ session: Session; initial: DisplayPreference }>()
const density = ref(props.initial.displayDensity)
const textSize = ref(props.initial.textSize)
const status = ref('')
const { busy, error, submit } = useCommand(() => props.session)
const densities = [
  { label: '超紧凑', value: 'xcompact' },
  { label: '紧凑', value: 'compact' },
  { label: '均衡', value: 'balanced' },
  { label: '宽松', value: 'spacious' },
]
const scales = [100, 125, 150, 175, 200] as const
const textSizes: { label: string; value: DisplayPreference['textSize'] }[] = scales.map(value => ({ label: `${value}%`, value }))
const selectUi = { base: 'leading-[var(--line-body)]', value: 'whitespace-normal break-words' }

watch([density, textSize], () => { status.value = '' })
async function save() {
  status.value = ''
  const result = await submit<DisplayPreference>('/operator/preferences/display', {
    displayDensity: density.value, textSize: textSize.value,
  }, 'PUT')
  if (!result) return

  router.replaceProp('displayPreferences', result)
  status.value = '显示设置已保存。'
}
</script>

<template>
  <form class="panel stack" aria-label="显示设置" @submit.prevent="save">
    <h2>显示设置</h2>
    <fieldset class="fields" :disabled="busy">
      <UFormField label="列表间距" name="displayDensity">
        <USelect v-model="density" class="touch w-full" :items="densities" :disabled="busy" :ui="selectUi" />
      </UFormField>
      <UFormField label="文字大小" name="textSize">
        <USelect v-model="textSize" class="touch w-full" :items="textSizes" :disabled="busy" :ui="selectUi" />
      </UFormField>
    </fieldset>
    <UCard role="group" aria-label="显示示例">
      <div class="settings-sample" :data-preview-density="density" :style="{ '--preview-scale': textSize / 100 }">
        <span>北殿 / 一号库房 / 东侧货架 · 法会用品</span>
        <span>12 件</span>
        <UButton type="button" variant="outline" disabled aria-hidden="true">查看库存</UButton>
      </div>
    </UCard>
    <UAlert v-if="error" color="error" role="alert" :description="errorMessage(error)" />
    <p v-if="status" role="status">{{ status }}</p>
    <UButton class="touch w-fit" type="submit" :disabled="busy">保存显示设置</UButton>
  </form>
</template>

<style scoped>
.settings-sample {
  display: flex;
  flex-wrap: wrap;
  gap: .5rem 1rem;
  align-items: center;
  padding-block: var(--preview-padding, .625rem);
  font-size: calc(.875rem * var(--preview-scale));
  overflow-wrap: anywhere;
}
.settings-sample button { font-size: inherit; line-height: inherit; }
.settings-sample[data-preview-density="xcompact"] { --preview-padding: .125rem; }
.settings-sample[data-preview-density="compact"] { --preview-padding: .375rem; }
.settings-sample[data-preview-density="spacious"] { --preview-padding: 1rem; }
</style>
