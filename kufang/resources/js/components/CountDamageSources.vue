<script setup lang="ts">
import { computed, useId } from 'vue'
import FieldInput from './editors/EditorText.vue'
import { useEditorPage, holdingIdentity } from '../loanCount'
import type { EditorAsync } from '../editorAsync'
import type { CountDraftInput, HoldingKey } from '../wire'

type Use = NonNullable<CountDraftInput['observations'][number]['damageFrom']>[number]
type Arrival = { key: HoldingKey; arrivalDeltaId: string; arrivalEventId: string; remaining: string }
const props = defineProps<{ holding: HoldingKey; sources: Use[]; editor: EditorAsync }>()
const emit = defineEmits<{ update: [sources: Use[]] }>()
const id = useId()
const { page, busy, message, load } = useEditorPage<Arrival>(
  '/damage/pending', () => ({ placeId: props.holding.placeId, itemId: props.holding.itemId }),
  props.editor, { cancelOnDispose: '已取消损坏库存来源查找。' },
)
const arrivals = computed(() => page.value.rows.filter(row => holdingIdentity(row.key) === holdingIdentity(props.holding)))
function change(deltaId: string, qty: string) {
  emit('update', [...props.sources.filter(source => source.deltaId !== deltaId), ...(qty ? [{ deltaId, qty }] : [])])
}
</script>

<template>
  <div class="stack">
    <UButton class="touch w-fit" type="button" color="neutral" variant="outline" :disabled="busy" @click="load()">查找损坏库存来源</UButton>
    <p v-if="message" role="status">{{ message }}</p>
    <p v-for="source in sources.filter(entry => !arrivals.some(arrival => arrival.arrivalDeltaId === entry.deltaId))" :key="source.deltaId">
      来源 {{ source.deltaId }} · {{ source.qty }}
    </p>
    <FieldInput v-for="row in arrivals" :id="`${id}-${row.arrivalDeltaId}`" :key="row.arrivalDeltaId"
      :label="`来源 ${row.arrivalDeltaId} · 可用 ${row.remaining}`" inputmode="decimal"
      :model-value="sources.find(entry => entry.deltaId === row.arrivalDeltaId)?.qty ?? ''" @update:model-value="change(row.arrivalDeltaId, $event)" />
    <UButton v-if="page.nextCursor" class="touch w-fit" type="button" color="neutral" variant="outline"
      :disabled="busy" @click="load(page.nextCursor)">下一页损坏库存来源</UButton>
  </div>
</template>
