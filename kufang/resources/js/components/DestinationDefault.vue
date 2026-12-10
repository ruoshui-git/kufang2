<script setup lang="ts">
import EditorSelect from './editors/EditorSelect.vue'
import type { EditorAsync } from '../editorAsync'
import type { PlaceOption } from '../wire'

defineProps<{ places: PlaceOption[]; disabled: boolean; editor?: EditorAsync }>()
const model = defineModel<string>({ required: true })
</script>

<template>
  <EditorSelect v-model="model" label="默认目标库位" class="max-w-lg" :disabled="disabled" :editor="editor"
    description="保存草稿时记住此库位。每项明细可以指定其他库位。"
    :items="[{ value: '', label: '无默认库位' },
      ...places.filter(place => place.selectable).map(place => ({ value: place.id, label: place.label + ' · ' + (place.codePath ?? place.code) }))]" />
</template>
