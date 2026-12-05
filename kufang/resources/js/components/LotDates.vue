<script setup lang="ts">
import { useId } from 'vue'
import FieldInput from './FieldInput.vue'
import type { LotEvidence } from '../wire'

const model = defineModel<LotEvidence>({ required: true })
const id = useId()
function date(value: string) {
  return value || null
}
</script>

<template>
  <div class="fields">
    <FieldInput :id="`${id}-made`" :model-value="model.manufacturedOn ?? ''" label="生产日期" type="date" @update:model-value="model.manufacturedOn = date($event)" />
    <div class="field">
      <label :for="`${id}-precision`">有效期精度</label>
      <select :id="`${id}-precision`" v-model="model.precision" class="touch" @change="model.first = null; model.last = null">
        <option value="unknown">未知</option><option value="day">具体日期</option><option value="month">月份</option><option value="range">日期范围</option>
      </select>
    </div>
    <FieldInput v-if="model.precision !== 'unknown'" :id="`${id}-first`" :model-value="model.first ?? ''" label="有效期起始日期"
      type="date" required @update:model-value="model.first = date($event); if (model.precision === 'day') model.last = model.first" />
    <FieldInput v-if="model.precision === 'range' || model.precision === 'month'" :id="`${id}-last`" :model-value="model.last ?? ''" label="有效期截止日期"
      type="date" required :min="model.first ?? undefined" @update:model-value="model.last = date($event)" />
    <FieldInput :id="`${id}-source`" :model-value="model.sourceNote ?? ''" label="日期依据" @update:model-value="model.sourceNote = $event || null" />
  </div>
</template>
