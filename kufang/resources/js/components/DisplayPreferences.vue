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
const textSizes = [{ label: '标准', value: 'normal' }, { label: '大字', value: 'large' }]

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
        <USelect v-model="density" class="touch w-full" :items="densities" :disabled="busy" />
      </UFormField>
      <UFormField label="文字大小" name="textSize">
        <USelect v-model="textSize" class="touch w-full" :items="textSizes" :disabled="busy" />
      </UFormField>
    </fieldset>
    <UAlert v-if="error" color="error" role="alert" :description="errorMessage(error)" />
    <p v-if="status" role="status">{{ status }}</p>
    <UButton class="touch w-fit" type="submit" :disabled="busy">保存显示设置</UButton>
  </form>
</template>
