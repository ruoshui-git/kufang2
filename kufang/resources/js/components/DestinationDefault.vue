<script setup lang="ts">
import { useId } from 'vue'
import type { PlaceOption } from '../wire'

defineProps<{ places: PlaceOption[]; disabled: boolean }>()
const model = defineModel<string>({ required: true })
const id = useId()
</script>

<template>
  <div class="field">
    <label :for="id">默认目标库位</label>
    <select :id="id" v-model="model" class="touch" :disabled="disabled">
      <option value="">无默认库位</option>
      <option v-for="place in places.filter(candidate => candidate.selectable)" :key="place.id" :value="place.id">
        {{ place.label }} · {{ place.codePath ?? place.code }}
      </option>
    </select>
    <small>保存草稿时记住此库位。每项明细可以指定其他库位。</small>
  </div>
</template>
