<script setup lang="ts" generic="Row extends PickerRow & { detail?: string } = PickerRow">
import { computed, shallowRef, ref, watch } from 'vue'
import BrowseCover from '../browse/BrowseCover.vue'
import { placeName } from '../../admin'
import { useEditorUnitName } from './editorUnitName'
import { pickerError, readPicker, type PickerMode, type PickerRow } from '../../operatorPicker'

const unitName = useEditorUnitName()

type Page<T> = { rows: T[]; nextCursor: string | null }
const props = defineProps<{
  mode: PickerMode; placeId?: string; disabled?: boolean; initialQuery?: string
  load?: (query: string, cursor: string | null, signal: AbortSignal) => Promise<Page<Row>>
}>()
const emit = defineEmits<{ select: [row: Row] }>()
const search = ref(props.initialQuery ?? '')
const rows = shallowRef<Row[]>([])
const next = ref<string | null>(null)
const message = ref('')
const busy = ref(false)
const selected = ref<string>()
const more = ref(0)
const options = computed(() => new Map(rows.value.map(row =>
  [typeof row.key === 'string' ? row.key : JSON.stringify(row.key), row])))
const items = computed(() => [...options.value].map(([id, row]) => ({
  id,
  label: [row.item.name, row.item.code, row.place ? placeName(row.place) : '',
    row.detail, row.remaining === null ? '' : `${row.remaining} ${unitName(row.baseUnit)}`].filter(Boolean).join(' · '),
  cover: row.thumbnail,
  name: row.item.name,
})))

watch([search, () => props.mode, () => props.placeId, more], ([q, mode, placeId, count], previous, cleanup) => {
  const cursor = previous && previous[3] !== count ? next.value : null
  const controller = new AbortController()
  if (cursor === null) {
    rows.value = []
    next.value = null
  }
  busy.value = true
  message.value = ''
  const timer = window.setTimeout(async () => {
    try {
      const result = props.load
        ? await props.load(q.trim(), cursor, controller.signal)
        : await readPicker({ mode, placeId, q: q.trim(), cursor, limit: '25' }, controller.signal) as Page<Row>
      if (controller.signal.aborted) return
      rows.value = cursor ? [...rows.value, ...result.rows] : result.rows
      next.value = result.nextCursor
    } catch (failure) {
      if (controller.signal.aborted) return
      rows.value = []
      next.value = null
      message.value = pickerError(failure)
    } finally {
      if (!controller.signal.aborted) busy.value = false
    }
  }, cursor ? 0 : 180)
  cleanup(() => {
    controller.abort()
    window.clearTimeout(timer)
  })
}, { immediate: true, flush: 'sync' })

function choose(id: string | undefined) {
  const row = id === undefined ? undefined : options.value.get(id)
  if (row) emit('select', row)
  selected.value = undefined
}
</script>

<template>
  <div class="stack">
    <UFormField label="按名称或编码搜索物品">
      <UInputMenu v-model="selected" v-model:search-term="search" value-key="id" :items="items"
        :loading="busy" :disabled="disabled" ignore-filter :reset-search-term-on-select="false"
        :portal="false" :content="{ position: 'inline' }" open-on-focus
        class="w-full" :ui="{ root: 'block', base: 'touch text-base', content: 'w-full max-h-[min(16rem,35dvh)] mt-2' }" @update:model-value="choose">
        <template #item-leading="{ item }">
          <BrowseCover :cover="item.cover" :name="item.name" />
        </template>
      </UInputMenu>
    </UFormField>
    <UAlert v-if="message" color="warning" :title="message">
      <template #actions>
        <UButton class="touch" color="neutral" variant="outline" @click="more++">重试查找</UButton>
      </template>
    </UAlert>
    <UEmpty v-else-if="!busy && !items.length" title="没有符合条件的物品" />
    <UButton v-if="next" type="button" class="touch w-fit" color="neutral" variant="outline"
      :disabled="busy || disabled" @click="more++">加载更多物品</UButton>
  </div>
</template>
