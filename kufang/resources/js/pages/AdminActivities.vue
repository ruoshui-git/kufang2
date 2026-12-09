<script setup lang="ts">
import { computed, ref } from 'vue'
import type { TableColumn } from '@nuxt/ui'
import AdminSearch from '../components/AdminSearch.vue'
import AdminShell from '../components/AdminShell.vue'
import ActivityTypes from '../components/ActivityTypes.vue'
import FieldInput from '../components/FieldInput.vue'
import { placeName, queryPath } from '../admin'
import { errorMessage, useCommand } from '../api'
import type { Activity, ActivityType, PageRows, PlaceScope, Session } from '../wire'

const props = defineProps<{ session: Session; data: { activities: PageRows<Activity>; types: ActivityType[] }; placeOptions: PlaceScope[] }>()
const { busy, error, submit } = useCommand(() => props.session)
const path = '/admin/activities'
const query = new URLSearchParams(location.search)
const original = { q: query.get('q'), from: query.get('from'), through: query.get('through'), includeArchived: query.get('includeArchived') }
const q = ref(original.q ?? '')
const from = ref(original.from ?? '')
const through = ref(original.through ?? '')
const includeArchived = ref(original.includeArchived === 'true')
const chips = computed(() => [
  ...(original.from ? [{ key: 'from', label: '起始日期', text: `起始 ${original.from}` }] : []),
  ...(original.through ? [{ key: 'through', label: '结束日期', text: `截止 ${original.through}` }] : []),
  ...(original.includeArchived === 'true' ? [{ key: 'includeArchived', label: '归档活动筛选', text: '包含已归档活动' }] : []),
])
const editing = ref(false)
const row = ref<Activity>()
const label = ref('')
const typeId = ref('')
const startsOn = ref('')
const endsOn = ref('')
const archived = ref(false)
const placeIds = ref<string[]>([])
const placeToAdd = ref('')
const columns: TableColumn<Activity>[] = [{ id: 'name', header: '活动名称' }, { id: 'status', header: '状态' }]
let id = ''
function search() {
  location.assign(queryPath(path, { ...original, q: q.value }))
}
function filter() {
  location.assign(queryPath(path, { q: q.value, from: from.value, through: through.value, includeArchived: includeArchived.value || null }))
}
function removeFilter(key: string) {
  location.assign(queryPath(path, { ...original, q: q.value, [key]: null }))
}
function open(activity?: Activity) {
  row.value = activity
  editing.value = true
  id = activity?.id ?? crypto.randomUUID()
  label.value = activity?.label ?? ''
  typeId.value = activity?.typeId ?? ''
  startsOn.value = activity?.startsOn ?? ''
  endsOn.value = activity?.endsOn ?? ''
  archived.value = activity?.archived ?? false
  placeIds.value = [...activity?.placeIds ?? []]
  placeToAdd.value = ''
}
async function save() {
  const fields = { label: label.value, typeId: typeId.value, startsOn: startsOn.value || null, endsOn: endsOn.value || null,
    archived: archived.value, placeIds: placeIds.value }
  const result = row.value
    ? await submit(`/activities/${id}`, { ...fields, expectedVersion: row.value.version }, 'PUT')
    : await submit('/activities', { id, ...fields })
  if (result) location.assign(queryPath(path, { q: label.value, includeArchived: archived.value || null }))
}
async function remove() {
  if (!row.value || !window.confirm(`删除活动“${row.value.label}”？`)) return
  const result = await submit(`/activities/${id}`, { expectedVersion: row.value.version }, 'DELETE')
  if (result) location.reload()
}
</script>

<template>
  <AdminShell title="活动管理" :session="session">
    <template #actions>
      <UButton class="touch" type="button" icon="i-lucide-plus" @click="open()">新建活动</UButton>
    </template>
    <AdminSearch v-model="q" label="活动名称" submit-label="搜索活动" :chips="chips"
      @submit="search" @apply="filter" @remove="removeFilter"
      @open-filters="from = original.from ?? ''; through = original.through ?? ''; includeArchived = original.includeArchived === 'true'">
      <template #filters>
        <UFormField label="筛选起始日期"><UInput v-model="from" type="date" class="w-full" /></UFormField>
        <UFormField label="筛选结束日期"><UInput v-model="through" type="date" :min="from || undefined" class="w-full" /></UFormField>
        <UCheckbox v-model="includeArchived" label="包含已归档活动" />
      </template>
    </AdminSearch>
    <ActivityTypes :session="session" :types="data.types" />
    <form v-if="editing" class="panel stack" aria-labelledby="edit-activity" @submit.prevent="save">
      <h2 id="edit-activity">{{ row ? '编辑活动' : '新建活动' }}</h2>
      <fieldset class="stack" :disabled="busy">
        <div class="fields">
          <FieldInput id="activity-name" v-model="label" label="名称" required />
          <div class="field">
            <label for="activity-type-id">活动类型</label>
            <select id="activity-type-id" v-model="typeId" class="touch" required>
              <option value="" disabled>请选择</option>
              <option v-for="type in data.types" :key="type.id" :value="type.id">{{ type.label }}{{ type.active ? '' : '（已停用）' }}</option>
            </select>
          </div>
          <FieldInput id="activity-start" v-model="startsOn" label="开始日期" type="date" />
          <FieldInput id="activity-end" v-model="endsOn" label="结束日期" type="date" :min="startsOn || undefined" />
        </div>
        <label class="place-choice touch"><input v-model="archived" type="checkbox" /> 归档活动</label>
        <ul v-if="placeIds.length" class="stack">
          <li v-for="(place, index) in placeIds" :key="place" class="actions">
            <span class="break-anywhere">{{ placeName(placeOptions.find(option => option.id === place)) }}</span>
            <UButton class="touch" type="button" color="neutral" variant="outline" @click="placeIds.splice(index, 1)">移除此库位</UButton>
          </li>
        </ul>
        <div class="actions">
          <div class="field">
            <label for="activity-place">关联库位</label>
            <select id="activity-place" v-model="placeToAdd" class="touch">
              <option value="">请选择</option>
              <option v-for="place in placeOptions.filter(entry => !placeIds.includes(entry.id))" :key="place.id" :value="place.id">{{ placeName(place) }}</option>
            </select>
          </div>
          <UButton class="touch self-end" type="button" :disabled="!placeToAdd" @click="placeIds.push(placeToAdd); placeToAdd = ''">添加库位</UButton>
        </div>
        <p v-if="error" ref="errorSummary" tabindex="-1" class="error" role="alert">{{ errorMessage(error) }}</p>
        <div class="actions">
          <UButton class="touch" type="submit">保存活动</UButton>
          <UButton v-if="row" class="touch" type="button" color="error" variant="outline" @click="remove">删除活动</UButton>
          <UButton class="touch" type="button" color="neutral" variant="outline" @click="editing = false">取消</UButton>
        </div>
      </fieldset>
    </form>
    <UTable v-if="data.activities.rows.length" :data="data.activities.rows" :columns="columns" caption="活动"
      class="table-scroll" :ui="{ th: 'whitespace-nowrap', td: 'whitespace-normal' }">
      <template #name-cell="{ row: { original: activity } }">
        <UButton class="touch break-anywhere" type="button" color="neutral" variant="ghost" @click="open(activity)">{{ activity.label }}</UButton>
      </template>
      <template #status-cell="{ row: { original: activity } }">
        <UBadge :color="activity.archived ? 'neutral' : 'primary'" variant="soft">{{ activity.archived ? '已归档' : '在用' }}</UBadge>
      </template>
    </UTable>
    <UEmpty v-else icon="i-lucide-calendar" title="没有符合条件的活动。" />
    <UButton v-if="data.activities.nextCursor" :to="queryPath(path, { ...original, cursor: data.activities.nextCursor })"
      external color="neutral" variant="outline" class="touch">下一页</UButton>
  </AdminShell>
</template>
