<script setup lang="ts">
import { ref, useId, watch } from 'vue'
import FieldInput from './editors/EditorText.vue'
import EditorDisclosure from './editors/EditorDisclosure.vue'
import { queryPath } from '../admin'
import { ApiError, api, handleAccessError } from '../api'
import type { EditorAsync } from '../editorAsync'
import type { Activity, Attribution, OperationAttribution, PageRows } from '../wire'

const props = defineProps<{ operation: 'receipt' | 'transfer'; placeIds: string[]; editor: EditorAsync; disabled: boolean }>()
const model = defineModel<OperationAttribution>({ required: true })
const fields = { activityId: '活动', recorderId: '录入人', handlerId: '经手人', witnessId: '见证人' } as const
type Key = keyof typeof fields
type Option = { id: string; label: string }
const roles = { recorderId: 'recorder', handlerId: 'handler', witnessId: 'witness' } as const
const id = useId()
const choices = ref<Partial<Record<Key, Option[]>>>({})
const selected = ref<Partial<Record<Key, Option>>>({})
const searching = ref<Key>()
const errors = ref<Partial<Record<Key, string>>>({})
const queries = ref({ activityId: '', recorderId: '', handlerId: '', witnessId: '' })
const cursors = ref<Partial<Record<Key, string | null>>>({})
const lastQuery = ref<Partial<Record<Key, string>>>({})
for (const field of Object.keys(fields) as Key[]) {
  watch(() => queries.value[field], () => {
    choices.value[field] = undefined
    cursors.value[field] = null
  }, { flush: 'sync' })
}
let scopeRevision = 0
watch(() => props.placeIds.join(','), () => {
  scopeRevision++
  choices.value = {}
  cursors.value = {}
  errors.value = {}
}, { flush: 'sync' })

async function search(field: Key, cursor?: string | null) {
  if (!props.placeIds.length || searching.value || props.disabled) return
  const revision = scopeRevision
  const query = queries.value[field]
  const controller = new AbortController()
  const binding = props.editor.bind(() => {
    if (revision !== scopeRevision) return '明细库位已变更，请重新查找。'
    if (query !== queries.value[field]) return '搜索内容已变更，请重新查找。'
  }, { abort: () => controller.abort(), cancelOnWrite: '已取消活动或业务署名查找。' })
  if (!binding) return
  const placeIds = props.placeIds.join(',')
  const q = cursor ? lastQuery.value[field] : queries.value[field]
  lastQuery.value[field] = q
  const filter = { placeIds, operation: props.operation, q, cursor }
  searching.value = field
  errors.value[field] = undefined
  try {
    const result = field === 'activityId'
      ? await api<PageRows<Activity>>(queryPath('/activities', filter), { signal: controller.signal })
      : await api<PageRows<Attribution>>(queryPath('/people/attributions', { ...filter, role: roles[field] }), { signal: controller.signal })
    if (!binding.valid()) return
    choices.value[field] = result.rows.map(row => ({ id: row.id, label: 'label' in row ? row.label : row.displayName }))
    cursors.value[field] = result.nextCursor
    if (!result.rows.length) errors.value[field] = '没有符合条件的记录。'
  } catch (failure) {
    if (failure instanceof ApiError && failure.status === 401 && handleAccessError(failure)) return
    if (!binding.valid()) return
    errors.value[field] = '无法查找此记录，请检查库位后重试。'
  } finally {
    searching.value = undefined
    binding.finish()
  }
}
function choose(field: Key, option?: Option) {
  if (props.disabled) return
  selected.value[field] = option
  model.value = { ...model.value, [field]: option?.id ?? null }
  choices.value[field] = undefined
  cursors.value[field] = null
}
</script>

<template>
  <EditorDisclosure label="活动和业务署名">
    <p v-if="!placeIds.length" class="muted">请先为明细选择库位。</p>
    <div class="fields">
      <div v-for="(label, field) in fields" :key="field" class="field">
        <FieldInput :id="`${id}-${field}`" v-model="queries[field]" :label="`搜索${label}`" type="search"
          :disabled="disabled || !placeIds.length" @keydown.enter.prevent="search(field)" />
        <div class="actions">
          <UButton class="touch" type="button" color="neutral" variant="outline" :disabled="disabled || !placeIds.length || !!searching"
            @click="search(field)">查找{{ label }}</UButton>
          <UButton v-if="model[field]" class="touch" type="button" color="neutral" variant="ghost" :disabled="disabled"
            @click="choose(field)">移除{{ label }}</UButton>
        </div>
        <p v-if="model[field]" class="muted">{{ selected[field]?.label ?? `已选择${label}` }}</p>
        <p v-if="errors[field]" class="muted" role="status">{{ errors[field] }}</p>
        <ul v-if="choices[field]?.length" class="stack">
          <li v-for="option in choices[field]" :key="option.id">
            <UButton class="touch break-anywhere" type="button" color="neutral" variant="outline" @click="choose(field, option)">{{ option.label }}</UButton>
          </li>
        </ul>
        <UButton v-if="cursors[field]" class="touch w-fit" type="button" color="neutral" variant="outline"
          :disabled="disabled || !!searching" @click="search(field, cursors[field])">下一页</UButton>
      </div>
    </div>
  </EditorDisclosure>
</template>
