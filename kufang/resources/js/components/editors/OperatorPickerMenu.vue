<script setup lang="ts">
import { computed, shallowRef, ref, watch } from 'vue'
import BrowseCover from '../browse/BrowseCover.vue'
import { placeName } from '../../admin'
import { unitName } from '../../locale'
import { pickerError, readPicker, type PickerMode, type PickerRow } from '../../operatorPicker'

const props = defineProps<{ mode: PickerMode; placeId?: string; disabled?: boolean; initialQuery?: string }>()
const emit = defineEmits<{ select: [row: PickerRow] }>()
const search = ref(props.initialQuery ?? '')
const rows = shallowRef<PickerRow[]>([])
const next = ref<string | null>(null)
const message = ref('')
const busy = ref(false)
const selected = ref<string>()
const more = ref(0)
const items = computed(() => rows.value.map(row => ({
  id: typeof row.key === 'string' ? row.key : JSON.stringify(row.key),
  label: [row.item.name, row.item.code, row.place ? placeName(row.place) : '',
    row.remaining === null ? '' : `${row.remaining} ${unitName(row.baseUnit)}`].filter(Boolean).join(' · '),
  row,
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
      const result = await readPicker({ mode, placeId, q: q.trim(), cursor, limit: '25' }, controller.signal)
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
  const item = items.value.find(option => option.id === id)
  if (item) emit('select', item.row)
  selected.value = undefined
}
</script>

<template>
  <div class="stack">
    <UFormField label="按名称或编码搜索物品">
      <UInputMenu v-model="selected" v-model:search-term="search" value-key="id" :items="items"
        :loading="busy" :disabled="disabled" ignore-filter :reset-search-term-on-select="false"
        class="w-full" :ui="{ base: 'touch' }" @update:model-value="choose">
        <template #item-leading="{ item }">
          <BrowseCover :cover="item.row.thumbnail" :name="item.row.item.name" />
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
