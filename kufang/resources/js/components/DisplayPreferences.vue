<script setup lang="ts">
import { ref, watch } from 'vue'
import { errorMessage, useCommand } from '../api'
import type { DisplayPreference, Session } from '../wire'

const props = defineProps<{ session: Session; initial?: DisplayPreference }>()
const density = ref<DisplayPreference['density']>(props.initial?.density ?? 'comfortable')
const textSize = ref<DisplayPreference['textSize']>(props.initial?.textSize ?? 'normal')
const status = ref('')
const { busy, error, submit } = useCommand(() => props.session)
watch([density, textSize], () => { status.value = '' })
async function save() {
  const result = await submit<DisplayPreference>('/preferences/display', { density: density.value, textSize: textSize.value }, 'PUT')
  if (!result) return
  const main = document.getElementById('main')
  if (main) {
    main.dataset.density = result.density
    main.dataset.textSize = result.textSize
  }
  status.value = '显示设置已保存。'
}
</script>

<template>
  <form class="panel stack" aria-label="显示设置" @submit.prevent="save">
    <h2>显示设置</h2>
    <fieldset class="fields" :disabled="busy">
      <div class="field">
        <label for="display-density">列表间距</label>
        <select id="display-density" v-model="density" class="touch">
          <option value="comfortable">宽松</option>
          <option value="compact">紧凑</option>
        </select>
      </div>
      <div class="field">
        <label for="display-text">文字大小</label>
        <select id="display-text" v-model="textSize" class="touch">
          <option value="normal">标准</option>
          <option value="large">大字</option>
        </select>
      </div>
    </fieldset>
    <p v-if="error" ref="errorSummary" class="error" tabindex="-1" role="alert">{{ errorMessage(error) }}</p>
    <p v-if="status" role="status">{{ status }}</p>
    <UButton class="touch w-fit" type="submit" :disabled="busy">保存显示设置</UButton>
  </form>
</template>
