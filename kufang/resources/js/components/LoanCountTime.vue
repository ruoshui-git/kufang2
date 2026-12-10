<script setup lang="ts">
import { computed, useId } from 'vue'
import EditorEffectiveTime from './editors/EditorEffectiveTime.vue'
import EditorSelect from './editors/EditorSelect.vue'
import type { EditorAsync } from '../editorAsync'
import { localInstants } from '../movement'
import { siteTime } from '../locale'

defineProps<{ id?: string; label: string; automaticLabel?: string; disabled?: boolean; editor?: EditorAsync }>()
const civil = defineModel<string>('civil', { required: true })
const offset = defineModel<string>('offset', { required: true })
const generatedId = useId()
const choices = computed(() => civil.value ? localInstants(civil.value) : [])
const invalid = computed(() => !!civil.value && (!choices.value.length || choices.value.length > 1 && !choices.value.includes(offset.value)))
</script>

<template>
  <EditorEffectiveTime :id="id ?? generatedId" v-model="civil" :label="label" :automatic-label="automaticLabel" :disabled="disabled"
    :invalid="invalid" :editor="editor" @update:model-value="offset = ''">
    <EditorSelect v-if="choices.length > 1" :id="`${id ?? generatedId}-offset`" v-model="offset" label="选择对应的 UTC 时间"
      :items="choices.map(value => ({ value, label: `${siteTime(value)} · ${value.slice(11, 19)} UTC` }))"
      :disabled="disabled" :editor="editor" placeholder="选择时间" />
    <p v-if="!choices.length" class="error" role="status">此本地时间不存在，请重新选择。</p>
  </EditorEffectiveTime>
</template>
