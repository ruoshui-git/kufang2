<script setup lang="ts" generic="Row extends PickerRow & { detail?: string } = PickerRow">
import { nextTick, shallowRef, ref, useTemplateRef, watch } from 'vue'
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
const results = useTemplateRef('results')
const searchBox = useTemplateRef('searchBox')
const showResults = ref(true)
const more = ref(0)
const resultKey = (row: Row) => typeof row.key === 'string' ? row.key : JSON.stringify(row.key)
function label(row: Row) {
  return [row.item.name, row.item.code, row.place ? placeName(row.place) : '',
    row.detail, row.remaining === null ? '' : `${row.remaining} ${unitName(row.baseUnit)}`].filter(Boolean).join(' · ')
}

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
      const merged = cursor ? [...rows.value, ...result.rows] : result.rows
      rows.value = [...new Map(merged.map(row => [resultKey(row), row])).values()]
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

async function choose(row: Row) {
  emit('select', row)
  showResults.value = false
  await nextTick()
  searchBox.value?.inputRef?.focus({ preventScroll: true })
}

async function focusResult(index: number) {
  showResults.value = true
  await nextTick()
  if (index < 0) {
    searchBox.value?.inputRef?.focus()
  } else {
    results.value?.querySelectorAll<HTMLButtonElement>('[data-picker-choose]')[index]?.focus()
  }
}
</script>

<template>
  <div class="stack" data-item-picker>
    <UFormField label="按名称或编码搜索物品">
      <UInput ref="searchBox" v-model="search" :loading="busy" :disabled="disabled"
        class="block w-full" :ui="{ base: 'touch text-base' }" @click="showResults = true" @input="showResults = true"
        @keydown.down.prevent="focusResult(0)" @keydown.enter.prevent="focusResult(0)" />
    </UFormField>
    <ul v-if="showResults && rows.length" ref="results" aria-label="物品搜索结果" :aria-busy="busy"
      class="grid max-h-[min(16rem,35dvh)] gap-1 overflow-auto rounded-md border border-default p-1">
      <li v-for="(row, index) in rows" :key="resultKey(row)" class="flex min-w-0 items-center gap-2">
        <BrowseCover :cover="row.thumbnail" :name="row.item.name" :place-id="row.place?.id ?? placeId" class="shrink-0" />
        <UButton data-picker-choose type="button" color="neutral" variant="ghost" class="touch flex-1 justify-start break-anywhere text-start"
          :disabled="disabled" @click="choose(row)" @keydown.up.prevent="focusResult(index - 1)"
          @keydown.down.prevent="focusResult(index + 1)">{{ label(row) }}</UButton>
      </li>
    </ul>
    <UAlert v-if="message" color="warning" :title="message">
      <template #actions>
        <UButton class="touch" color="neutral" variant="outline" @click="more++">重试查找</UButton>
      </template>
    </UAlert>
    <UEmpty v-else-if="!busy && !rows.length" title="没有符合条件的物品" />
    <UButton v-if="next" type="button" class="touch w-fit" color="neutral" variant="outline"
      :disabled="busy || disabled" @click="showResults = true; more++">加载更多物品</UButton>
  </div>
</template>
