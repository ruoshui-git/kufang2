<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { useMediaQuery } from '@vueuse/core'
import { computed, nextTick, ref, watch } from 'vue'
import Shell from '../OperatorShell.vue'
import type { TableColumn } from '@nuxt/ui'
import AdminSearch from '../components/AdminSearch.vue'
import AdminPlaceBranch, { type AdminBranch } from '../components/AdminPlaceBranch.vue'
import BarcodeForm from '../components/BarcodeForm.vue'
import FieldInput from '../components/FieldInput.vue'
import { kinds, placeName, queryPath } from '../admin'
import { errorMessage, useCommand } from '../api'
import type { PageRows, PlaceKind, Session } from '../wire'
import type { StructurePlace, StructureScope } from '../warehouse'

const props = defineProps<{ session: Session; data: PageRows<StructurePlace>; placeOptions: StructureScope[]; createTemple: boolean; goLiveRoomIds?: string[] }>()
const { busy, error, submit } = useCommand(() => props.session)
const path = '/warehouse'
const structure = { view: 'structure' }
const mobile = useMediaQuery('(max-width: 63.999rem)')
const editorOpen = ref(false)
let opener: HTMLElement | null = null
const query = new URLSearchParams(location.search)
const original = { ...structure, q: query.get('q'), includeRetired: query.get('includeRetired'), parentId: query.get('parentId') }
const q = ref(original.q ?? '')
const inactive = ref(original.includeRetired === 'true')
const chips = computed(() => [
  ...(original.includeRetired === 'true' ? [{ key: 'includeRetired', label: '停用库位筛选', text: '包含已停用库位' }] : []),
  ...(original.parentId ? [{ key: 'parentId', label: '上级库位筛选', text: placeName(options.value.get(original.parentId)) }] : []),
])
const layouts = [{ value: 'tree', label: '库位树', slot: 'tree' as const }, { value: 'table', label: '列表', slot: 'table' as const }]
const columns: TableColumn<StructurePlace>[] = [
  { id: 'name', header: '库位名称' },
  { accessorKey: 'codePath', header: '库位路径' },
  { id: 'kind', header: '类型' },
  { id: 'state', header: '状态' },
]
const options = computed(() => new Map(props.placeOptions.map(place => [place.id, place])))
const rows = computed(() => new Map(props.data.rows.map(place => [place.id, place])))
const tree = computed(() => {
  const nodes = new Map<string, AdminBranch>()
  for (const id of rows.value.keys()) {
    let place = options.value.get(id)
    while (place && !nodes.has(place.id)) {
      nodes.set(place.id, { ...place, listed: rows.value.has(place.id), goLive: !!props.goLiveRoomIds?.includes(place.id), children: [] })
      place = place.parentId ? options.value.get(place.parentId) : undefined
    }
  }
  const roots: AdminBranch[] = []
  for (const node of [...nodes.values()].sort((a, b) => a.codePath.localeCompare(b.codePath, 'zh-CN'))) {
    const parent = node.parentId ? nodes.get(node.parentId) : undefined
    if (parent) parent.children.push(node)
    else roots.push(node)
  }
  return roots
})

const editing = ref<StructurePlace>()
const creation = ref(false)
const code = ref('')
const label = ref('')
const kind = ref<PlaceKind>('temple')
const parentId = ref<string | null>(null)
const storable = ref(false)
const confirmation = ref(false)
const moveConfirmation = ref<HTMLElement>()
const reviewMove = ref<{ $el: HTMLButtonElement }>()
let id = ''
const scope = computed(() => editing.value && options.value.get(editing.value.id))
const children: Record<PlaceKind, PlaceKind[]> = { temple: ['area', 'room'], area: ['area', 'room'], room: ['shelf'], shelf: ['shelf'] }
const creatableKinds = computed(() => {
  const parent = parentId.value && options.value.get(parentId.value)
  return parent ? children[parent.kind] : ['temple'] as PlaceKind[]
})
const allowedParents = computed(() => {
  const place = editing.value
  if (!place?.parentId || !place.moveTargets.length) return []
  const current = options.value.get(place.parentId)
  return [...(current ? [current] : []), ...place.moveTargets.flatMap(id => {
    const target = options.value.get(id)
    return target ? [target] : []
  })]
})
const moving = computed(() => !!editing.value && parentId.value !== editing.value.parentId)
const editable = computed(() => creation.value || scope.value?.editable)
const proposedPath = computed(() => {
  const parent = parentId.value ? options.value.get(parentId.value)?.codePath : null
  return [parent, code.value].filter(Boolean).join('/')
})
watch([parentId, code, label, storable], () => { confirmation.value = false })

function search() {
  location.assign(queryPath(path, { ...original, q: q.value }))
}
function filter() {
  location.assign(queryPath(path, { ...structure, q: q.value, parentId: original.parentId, includeRetired: inactive.value || null }))
}
function removeFilter(key: string) {
  location.assign(queryPath(path, { ...original, q: q.value, [key]: null }))
}
function open(place: StructurePlace | undefined, parent: string | null = null) {
  error.value = undefined
  opener = document.activeElement instanceof HTMLElement ? document.activeElement : null
  editing.value = place
  creation.value = !place
  parentId.value = place?.parentId ?? parent
  kind.value = place?.kind ?? creatableKinds.value[0]!
  code.value = place?.code ?? ''
  label.value = place?.label ?? ''
  storable.value = place?.storable ?? false
  id = place?.id ?? crypto.randomUUID()
  confirmation.value = false
  editorOpen.value = true
}
function closeEditor(value: boolean) {
  if (!value && !busy.value) editorOpen.value = false
}
function restoreFocus(event: Event) {
  event.preventDefault()
  opener?.focus()
}
function escapeEditor(event: Event) {
  if (confirmation.value) {
    event.preventDefault()
    void cancelMove()
  }
}
function select(id: string) {
  const place = rows.value.get(id)
  if (place) open(place)
}
async function cancelMove() {
  if (busy.value) return
  confirmation.value = false
  await nextTick()
  reviewMove.value?.$el.focus()
}
async function save() {
  if (!editable.value) return
  if (moving.value && !confirmation.value) {
    confirmation.value = true
    await nextTick()
    moveConfirmation.value?.focus()
    return
  }
  const fields = { code: code.value, label: label.value, storable: storable.value }
  const current = editing.value
  const result = current
    ? await submit(`/places/${id}`, {
      ...fields, expectedRevision: current.revision, ...(moving.value ? { parentId: parentId.value } : {}),
    }, 'PUT')
    : await submit('/places', { ...fields, id, parentId: parentId.value, kind: kind.value })
  if (result) location.assign(queryPath(path, { ...structure, q: label.value, includeRetired: inactive.value || null }))
}
async function lifecycle(action: 'retire' | 'delete') {
  const place = editing.value
  if (!place || !window.confirm(`${action === 'retire' ? '停用' : '删除'}“${place.label}”？`)) return
  const result = await submit(`/places/${id}${action === 'retire' ? '/retire' : ''}`, { expectedRevision: place.revision },
    action === 'retire' ? 'POST' : 'DELETE')
  if (result) location.assign(queryPath(path, { ...structure, includeRetired: action === 'retire' || inactive.value || null }))
}
</script>

<template>
  <Head title="库房 · 结构管理" />
  <Shell :session="session">
    <header class="flex flex-wrap items-center justify-between gap-2">
      <h1>库房 <span class="text-muted">· 结构管理</span></h1>
      <div class="flex flex-wrap gap-2">
        <UButton :to="queryPath(path, { parentId: original.parentId, q: original.q })" external
          color="neutral" variant="outline" class="touch">库房作业</UButton>
        <UButton v-if="createTemple" class="touch" type="button" icon="i-lucide-plus" @click="open(undefined)">新建寺院</UButton>
      </div>
    </header>
    <AdminSearch v-model="q" label="库位名称或路径" submit-label="搜索库位" :chips="chips"
      @submit="search" @apply="filter" @remove="removeFilter"
      @open-filters="inactive = original.includeRetired === 'true'">
      <template #filters><UCheckbox v-model="inactive" label="包含已停用库位" /></template>
    </AdminSearch>
    <USlideover :open="editorOpen" :side="mobile ? 'bottom' : 'right'" :title="editing?.label ?? '新建库位'"
      description="库位资料" :ui="{ content: mobile ? 'max-h-[90dvh]' : 'max-w-lg', title: 'break-anywhere' }"
      :content="{ onCloseAutoFocus: restoreFocus, onEscapeKeyDown: escapeEditor }" @update:open="closeEditor">
      <template #body>
        <section class="stack">
          <p v-if="editing" class="muted break-anywhere">{{ editing.codePath }} · {{ kinds[editing.kind] }}<template v-if="!scope?.active"> · 已停用</template></p>
          <form v-if="editable" class="stack" aria-label="库位资料" @submit.prevent="save">
            <fieldset class="fields" :disabled="busy">
              <FieldInput id="place-code" v-model="code" label="库位编码" required />
              <FieldInput id="place-label" v-model="label" label="库位名称" required />
              <div v-if="creation" class="field">
                <label for="new-kind">类型</label>
                <select id="new-kind" v-model="kind" class="touch" @change="storable = false">
                  <option v-for="value in creatableKinds" :key="value" :value="value">{{ kinds[value] }}</option>
                </select>
              </div>
              <div v-if="allowedParents.length" class="field">
                <label for="new-parent">上级库位</label>
                <select id="new-parent" v-model="parentId" class="touch" required>
                  <option v-for="place in allowedParents" :key="place.id" :value="place.id">{{ placeName(place) }}</option>
                </select>
              </div>
              <label v-if="kind === 'room' || kind === 'shelf'" class="place-choice touch"><input v-model="storable" type="checkbox" /> 可直接存放库存</label>
            </fieldset>
            <p v-if="proposedPath" class="break-anywhere">保存后的路径：{{ proposedPath }}</p>
            <div v-if="confirmation" ref="moveConfirmation" class="error stack" tabindex="-1" role="alert">
              <p>移动库位会按新位置重新计算历史记录的访问权限。跨寺院移动后，原寺院的人员可能失去访问权限，新寺院的人员可能获得访问权限。已入账凭证仍保留原路径。</p>
              <div class="actions">
                <UButton class="touch" type="submit" :disabled="busy">确认移动</UButton>
                <UButton class="touch" type="button" color="neutral" variant="outline" :disabled="busy" @click="cancelMove">取消确认</UButton>
              </div>
            </div>
            <UButton v-else ref="reviewMove" class="touch w-fit" type="submit" :disabled="busy">{{ moving ? '检查移动影响' : '保存库位' }}</UButton>
          </form>
          <p v-if="editing && scope?.manageable && scope.active && kind !== 'temple' && editing.parentId === null" class="muted">当前上级库位不可见。</p>
          <template v-if="editing">
            <p v-if="editing.printCode" class="break-anywhere">打印编码：{{ editing.printCode }}</p>
            <BarcodeForm v-if="scope?.manageable" :key="editing.id" :session="session" kind="place" :id="editing.id" :barcodes="editing.barcodes" />
            <div class="actions">
              <UButton v-if="scope" :to="scope.stockHref" external class="touch" color="neutral" variant="outline">查看库存</UButton>
              <UButton v-if="scope?.retirable" class="touch" type="button" color="error" variant="outline" :disabled="busy" @click="lifecycle('retire')">停用库位</UButton>
              <UButton v-if="scope?.manageable" class="touch" type="button" color="error" variant="outline" :disabled="busy" @click="lifecycle('delete')">删除库位</UButton>
            </div>
          </template>
          <p v-if="error" ref="errorSummary" tabindex="-1" class="error" role="alert">{{ errorMessage(error) }}</p>
        </section>
      </template>
    </USlideover>
    <UTabs v-if="data.rows.length" :items="layouts" default-value="tree" variant="link" aria-label="库位布局" :ui="{ trigger: 'touch' }">
      <template #tree>
        <UCard>
          <ul class="stack" aria-label="库位树">
            <AdminPlaceBranch v-for="branch in tree" :key="branch.id" :branch="branch" @select="select" @child="open(undefined, $event)" />
          </ul>
        </UCard>
      </template>
      <template #table>
        <UTable :data="data.rows" :columns="columns" caption="库位" class="table-scroll"
          :ui="{ th: 'whitespace-nowrap', td: 'whitespace-normal' }">
          <template #name-cell="{ row: { original: place } }">
            <UButton class="touch break-anywhere" type="button" variant="ghost" color="neutral" @click="open(place)">{{ place.label }}</UButton>
          </template>
          <template #kind-cell="{ row: { original: place } }">{{ kinds[place.kind] }}</template>
          <template #state-cell="{ row: { original: place } }">
            <UBadge :color="options.get(place.id)?.active ? 'primary' : 'neutral'" variant="soft">
              {{ options.get(place.id)?.active ? '在用' : '已停用' }}
            </UBadge>
          </template>
        </UTable>
      </template>
    </UTabs>
    <UEmpty v-else icon="i-lucide-warehouse" title="没有符合条件的库位。" />
    <UButton v-if="data.nextCursor" :to="queryPath(path, { ...original, cursor: data.nextCursor })"
      external color="neutral" variant="outline" class="touch">下一页</UButton>
  </Shell>
</template>
