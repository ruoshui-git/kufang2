<script setup lang="ts">
import { computed, ref } from 'vue'
import type { TableColumn } from '@nuxt/ui'
import AdminSearch from '../components/AdminSearch.vue'
import AdminShell from '../components/AdminShell.vue'
import FieldInput from '../components/FieldInput.vue'
import { placeName, queryPath, roles } from '../admin'
import { errorMessage, useCommand } from '../api'
import type { Attribution, AttributionRole, Member, PageRows, PlaceScope, Session } from '../wire'

const props = defineProps<{
  session: Session; data: { members: PageRows<Member>; attributions: PageRows<Attribution> }; placeOptions: PlaceScope[]
}>()
const { busy, error, submit } = useCommand(() => props.session)
const path = '/admin/people'
const query = new URLSearchParams(location.search)
const view = query.get('view') === 'attributions' ? 'attributions' : 'members'
const tabs = [{ value: 'members', label: '借用人' }, { value: 'attributions', label: '业务署名人员' }]
const q = ref(query.get('q') ?? '')
const records = computed(() => props.data[view])
const columns: TableColumn<Member | Attribution>[] = [{ id: 'name', header: '姓名' }, { id: 'status', header: '状态' }]
const edit = ref<Member | Attribution>()
const editing = ref(false)
const name = ref('')
const active = ref(true)
const scopes = ref<Attribution['scopes']>([])
const placeId = ref('')
const role = ref<AttributionRole>('recorder')
const available = computed(() => props.placeOptions.filter(place => !scopes.value.some(scope => scope.placeId === place.id && scope.role === role.value)))
let id = ''
function open(record?: Member | Attribution) {
  edit.value = record
  editing.value = true
  id = record?.id ?? crypto.randomUUID()
  name.value = record?.displayName ?? ''
  active.value = record?.active ?? true
  scopes.value = record && 'scopes' in record ? record.scopes.map(scope => ({ ...scope })) : []
  placeId.value = ''
}
function filter() {
  location.assign(queryPath(path, { view, q: q.value }))
}
function changeView(value: string | number) {
  if (value !== view) location.assign(queryPath(path, { view: value === 'attributions' ? value : null }))
}
async function save() {
  const endpoint = `/people/${view}`
  const fields = { displayName: name.value, active: active.value, ...(view === 'attributions' ? { scopes: scopes.value } : {}) }
  const result = edit.value
    ? await submit(`${endpoint}/${id}`, { ...fields, expectedVersion: edit.value.version }, 'PUT')
    : await submit(endpoint, { ...fields, id })
  if (result) location.assign(queryPath(path, { view, q: name.value }))
}
function addScope() {
  if (!available.value.some(place => place.id === placeId.value)) return
  scopes.value.push({ role: role.value, placeId: placeId.value })
  placeId.value = ''
}
</script>

<template>
  <AdminShell title="人员管理" :session="session">
    <template #actions>
      <UButton class="touch" type="button" icon="i-lucide-plus" @click="open()">{{ view === 'members' ? '新建借用人' : '新建署名人员' }}</UButton>
    </template>
    <UTabs :model-value="view" :items="tabs" variant="link" activation-mode="manual" aria-label="人员类别"
      :ui="{ trigger: 'touch' }" @update:model-value="changeView">
      <template #content>
        <AdminSearch v-model="q" label="姓名" submit-label="搜索人员" @submit="filter" />
        <form v-if="editing" class="panel stack" aria-labelledby="person-edit" @submit.prevent="save">
          <h2 id="person-edit">{{ edit ? '编辑人员' : '新建人员' }}</h2>
          <fieldset class="stack" :disabled="busy">
            <FieldInput id="person-name" v-model="name" label="显示姓名" required />
            <label class="place-choice touch"><input v-model="active" type="checkbox" /> 启用</label>
            <template v-if="view === 'attributions'">
              <h3>署名角色和库位</h3>
              <ul v-if="scopes.length" class="stack">
                <li v-for="(scope, index) in scopes" :key="`${scope.role}:${scope.placeId}`" class="actions">
                  <span class="break-anywhere">{{ roles[scope.role] }} · {{ placeName(placeOptions.find(place => place.id === scope.placeId)) }}</span>
                  <UButton class="touch" type="button" color="neutral" variant="outline" @click="scopes.splice(index, 1)">移除此范围</UButton>
                </li>
              </ul>
              <div class="fields">
                <div class="field">
                  <label for="person-role">署名角色</label>
                  <select id="person-role" v-model="role" class="touch" @change="placeId = ''">
                    <option v-for="(label, value) in roles" :key="value" :value="value">{{ label }}</option>
                  </select>
                </div>
                <div class="field">
                  <label for="person-place">库位范围</label>
                  <select id="person-place" v-model="placeId" class="touch">
                    <option value="">请选择</option>
                    <option v-for="place in available" :key="place.id" :value="place.id">{{ placeName(place) }}</option>
                  </select>
                </div>
                <UButton class="touch self-end w-fit" type="button" :disabled="!placeId" @click="addScope">添加署名范围</UButton>
              </div>
            </template>
            <p v-if="error" ref="errorSummary" tabindex="-1" class="error" role="alert">{{ errorMessage(error) }}</p>
            <div class="actions">
              <UButton class="touch" type="submit">保存人员</UButton>
              <UButton class="touch" type="button" color="neutral" variant="outline" @click="editing = false">取消</UButton>
            </div>
          </fieldset>
        </form>
        <UTable v-if="records.rows.length" :data="records.rows" :columns="columns" :caption="view === 'members' ? '借用人' : '业务署名人员'"
          class="table-scroll" :ui="{ th: 'whitespace-nowrap', td: 'whitespace-normal' }">
          <template #name-cell="{ row: { original: record } }">
            <UButton class="touch break-anywhere" type="button" variant="ghost" color="neutral" @click="open(record)">{{ record.displayName }}</UButton>
          </template>
          <template #status-cell="{ row: { original: record } }">
            <UBadge :color="record.active ? 'primary' : 'neutral'" variant="soft">{{ record.active ? '已启用' : '已停用' }}</UBadge>
          </template>
        </UTable>
        <UEmpty v-else icon="i-lucide-users" title="没有符合条件的人员。" />
        <UButton v-if="records.nextCursor" :to="queryPath(path, { view, q: query.get('q'), cursor: records.nextCursor })"
          external color="neutral" variant="outline" class="touch">下一页</UButton>
      </template>
    </UTabs>
  </AdminShell>
</template>
