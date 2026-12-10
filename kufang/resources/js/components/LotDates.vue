<script setup lang="ts">
import { useId } from 'vue'
import EditorDate from './editors/EditorDate.vue'
import EditorSelect from './editors/EditorSelect.vue'
import EditorText from './editors/EditorText.vue'
import type { LotEvidence } from '../wire'

defineProps<{ disabled?: boolean }>()
const model = defineModel<LotEvidence>({ required: true })
const id = useId()
const precisions: { value: LotEvidence['precision']; label: string }[] = [
  { value: 'unknown', label: '未知' },
  { value: 'day', label: '具体日期' },
  { value: 'month', label: '月份' },
  { value: 'range', label: '日期范围' },
]
function update(fields: Partial<LotEvidence>) {
  model.value = { ...model.value, ...fields }
}
function changeFirst(value: string) {
  const first = value || null
  update(model.value.precision === 'day' ? { first, last: first } : { first })
}
</script>

<template>
  <div class="fields">
    <EditorDate :id="`${id}-made`" :model-value="model.manufacturedOn ?? ''" label="生产日期" :disabled="disabled"
      @update:model-value="update({ manufacturedOn: $event || null })" />
    <EditorSelect :id="`${id}-precision`" :model-value="model.precision" label="有效期精度" :items="precisions" :disabled="disabled"
      @update:model-value="update({ precision: $event, first: null, last: null })" />
    <EditorDate v-if="model.precision !== 'unknown'" :id="`${id}-first`" :model-value="model.first ?? ''" label="有效期起始日期"
      required :disabled="disabled" @update:model-value="changeFirst" />
    <EditorDate v-if="model.precision === 'range' || model.precision === 'month'" :id="`${id}-last`" :model-value="model.last ?? ''" label="有效期截止日期"
      required :disabled="disabled" :min="model.first ?? undefined" @update:model-value="update({ last: $event || null })" />
    <EditorText :id="`${id}-source`" :model-value="model.sourceNote ?? ''" label="日期依据" :disabled="disabled"
      @update:model-value="update({ sourceNote: $event || null })" />
  </div>
</template>
