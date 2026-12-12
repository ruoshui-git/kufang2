<script setup lang="ts">
import { useMediaQuery } from '@vueuse/core'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { ApiError, api } from '../../api'
import { listDate } from '../../locale'
import { requireLogin } from '../../privacy'
import { periodViews, reportPath, type View } from '../../reportBrowse'
import type { PeriodChoice } from '../../reportPeriods'
import type { CatalogUnit, Category, PageRows } from '../../wire'
import OverlayMenuScope from '../OverlayMenuScope.vue'
import ReportPeriodFields from '../reports/ReportPeriodFields.vue'
import BrowseCutoff from './BrowseCutoff.vue'
import BrowsePlaceTree from './BrowsePlaceTree.vue'
import { lensSpec } from './lensRegistry'
import { groupsFor, sortsFor } from './stockQuery'
import { grainFields, itemStatusOptions, searchFields, statusOptions, trackingOptions, type BrowseLayout, type StockQuery } from './stockRegistry'

const props = withDefaults(defineProps<{ initialPeriod?: PeriodChoice | null; query: StockQuery; layout: BrowseLayout; iconOnly?: boolean; view?: View }>(), { view: 'stock' })
const emit = defineEmits<{ apply: [query: StockQuery, labels: Record<string, string>, choice?: PeriodChoice | null] }>()
const open = ref(false)
const draft = ref<StockQuery>({})
const hasPeriod = computed(() => periodViews.includes(props.view))
const today = ref('')
const periodChoice = ref<PeriodChoice | null>(null)
const periodEdited = ref(false)
const periodValid = ref(true)
const labels = ref<Record<string, string>>({})
const categories = ref<Category[]>([])
const units = ref<CatalogUnit[]>([])
const lookupStatus = ref({ categories: '', units: '' })
const cursors = ref({ categories: '', units: '' })
const cutoffValid = ref(true)
const mobile = useMediaQuery('(max-width: 599px)')
const noGrouping = { value: '', label: '无' }
let lookup: AbortController | undefined

function edit(value: boolean) {
  open.value = value
  if (!value) {
    lookup?.abort()
    return
  }
  draft.value = { ...props.query }
  if (hasPeriod.value) {
    today.value = listDate(new Date().toISOString())
    periodChoice.value = props.initialPeriod ?? null
    periodEdited.value = false
    periodValid.value = true
  }
  cutoffValid.value = true
  labels.value = {}
  categories.value = []
  units.value = []
  lookupStatus.value = { categories: '', units: '' }
  cursors.value = { categories: '', units: '' }
  lookup = new AbortController()
}

function set(key: string, value: StockQuery[string]) {
  draft.value = { ...draft.value, [key]: value || null }
}
const picks = (key: string) => {
  const value = draft.value[key]
  return Array.isArray(value) ? value : []
}
const places = computed({
  get: () => draft.value.placeId ? [String(draft.value.placeId)] : picks('placeIds'),
  set: values => {
    set('placeId', null)
    set('placeIds', values)
  },
})
const stock = computed(() => props.view === 'stock')
const stockFamily = computed(() => ['stock', 'locations', 'expiry', 'damage', 'reconciliation'].includes(props.view))
const activeGrain = computed(() => grainFields.filter(({ key }) => (props.view !== 'locations' || key !== 'locationDetail')
  && (props.view !== 'expiry' || key === 'serialDetail')))
const lens = computed(() => props.view === 'stock' ? undefined : lensSpec(props.view, draft.value))
const allowedSearch = computed(() => stockFamily.value ? searchFields : [...searchFields, { value: 'record', label: '单据号' }])
const groupOptions = computed(() => [noGrouping, ...(lens.value?.groups ?? groupsFor(draft.value))])
const sortOptions = computed(() => lens.value?.sorts ?? sortsFor(draft.value))
const groupBy = computed(() => picks('groupBy'))
function group(index: number, key: string) {
  const groups = [...groupBy.value]
  if (!key) groups.splice(index)
  else groups[index] = key
  set('groupBy', groups)
}

function remember(id: string, label: string) {
  labels.value[id] = label
}

async function loadOptions(kind: 'categories' | 'units', more = false) {
  const signal = lookup?.signal
  if (!signal || lookupStatus.value[kind] === 'loading') return
  lookupStatus.value[kind] = 'loading'
  try {
    const query = { cursor: more ? cursors.value[kind] : null }
    if (kind === 'categories') {
      const page = await api<PageRows<Category>>(reportPath('/catalog/categories', query), { signal })
      if (signal.aborted) return
      categories.value = [...(more ? categories.value : []), ...page.rows]
      page.rows.forEach(row => remember(row.id, row.label))
      cursors.value.categories = page.nextCursor ?? ''
    } else {
      const page = await api<PageRows<CatalogUnit>>(reportPath('/catalog/units', query), { signal })
      if (signal.aborted) return
      units.value = [...(more ? units.value : []), ...page.rows]
      page.rows.forEach(row => remember(row.code, row.label))
      cursors.value.units = page.nextCursor ?? ''
    }
    lookupStatus.value[kind] = 'ready'
  } catch (error) {
    if (signal.aborted) return
    if (error instanceof ApiError && error.status === 401) requireLogin()
    lookupStatus.value[kind] = error instanceof ApiError && [403, 404].includes(error.status) ? 'denied' : 'error'
  }
}

function chooseOptions(kind: 'categories' | 'units', values: string[]) {
  if (values.length <= 20) set(kind === 'categories' ? 'categoryIds' : 'baseUnits', values)
}

function apply() {
  if (!cutoffValid.value || !periodValid.value) return
  emit('apply', draft.value, labels.value, periodEdited.value ? periodChoice.value : undefined)
  edit(false)
}

watch(() => props.query, () => { if (open.value) edit(false) })
onBeforeUnmount(() => lookup?.abort())
</script>

<template>
  <USlideover :open="open" :side="mobile ? 'bottom' : 'right'" :title="stock ? '筛选库存' : '筛选结果'" description="应用后更新结果。"
    :ui="{ content: mobile ? 'max-h-[85dvh]' : 'max-w-lg' }" @update:open="edit">
    <UButton icon="i-lucide-filter" :variant="iconOnly ? 'ghost' : 'outline'" color="neutral" type="button"
      aria-label="筛选" :title="iconOnly ? '筛选' : undefined"><template v-if="!iconOnly">筛选</template></UButton>
    <template #body>
      <OverlayMenuScope>
      <UForm id="stock-filter-form" class="browse-filter-form" @submit="apply">
        <UFormField v-if="query.q" label="搜索范围">
          <USelectMenu :model-value="picks('searchFields')" :items="allowedSearch" value-key="value" multiple
            placeholder="默认搜索物品" class="w-full" @update:model-value="set('searchFields', $event)" />
        </UFormField>
        <UAccordion :items="[{ label: '库位范围', slot: 'places' }, ...(view === 'activities' ? [] : [{ label: '分类与单位', slot: 'catalog' }])]">
          <template #places>
            <BrowsePlaceTree v-if="open" v-model="places" @label="remember" />
            <UButton v-if="places.length" type="button" color="neutral" variant="ghost" @click="places = []">清除已选库位</UButton>
          </template>
          <template #catalog>
            <div class="browse-filter-form">
              <UFormField label="分类">
                <USelectMenu :model-value="picks('categoryIds')" :items="categories.map(item => ({ value: item.id, label: item.label }))" value-key="value"
                  multiple placeholder="全部分类" class="w-full" :loading="lookupStatus.categories === 'loading'"
                  :disabled="lookupStatus.categories === 'denied'" @update:open="$event && !lookupStatus.categories && loadOptions('categories')"
                  @update:model-value="chooseOptions('categories', $event)" />
              </UFormField>
              <UButton v-if="cursors.categories || lookupStatus.categories === 'error'" type="button" variant="ghost" color="neutral" @click="loadOptions('categories', !!cursors.categories)">加载分类</UButton>
              <UCheckbox label="包括未分类物品" :model-value="draft.uncategorized === true" @update:model-value="set('uncategorized', $event === true)" />
              <UFormField label="单位">
                <USelectMenu :model-value="picks('baseUnits')" :items="units.map(item => ({ value: item.code, label: item.label }))" value-key="value"
                  multiple placeholder="全部单位" class="w-full" :loading="lookupStatus.units === 'loading'"
                  :disabled="lookupStatus.units === 'denied'" @update:open="$event && !lookupStatus.units && loadOptions('units')"
                  @update:model-value="chooseOptions('units', $event)" />
              </UFormField>
              <UButton v-if="cursors.units || lookupStatus.units === 'error'" type="button" variant="ghost" color="neutral" @click="loadOptions('units', !!cursors.units)">加载单位</UButton>
              <p v-if="Object.values(lookupStatus).includes('denied')" class="filter-explanation">当前账号无法查看部分目录选项。</p>
            </div>
          </template>
        </UAccordion>
        <UFormField v-if="stock" label="库存状态">
          <USelect :model-value="String(draft.stockStatus ?? 'all')" :items="statusOptions" class="w-full" :disabled="draft.stockless === true"
            @update:model-value="set('stockStatus', $event)" />
        </UFormField>
        <UFormField v-if="view !== 'activities'" label="物品状态">
          <USelect :model-value="String(draft.itemStatus ?? 'all')" :items="itemStatusOptions" class="w-full"
            @update:model-value="set('itemStatus', $event)" />
        </UFormField>
        <UFormField v-if="view !== 'activities'" label="跟踪方式">
          <USelectMenu :model-value="picks('tracking')" :items="trackingOptions" value-key="value" multiple placeholder="全部跟踪方式" class="w-full"
            @update:model-value="set('tracking', $event)" />
        </UFormField>
        <UCheckbox v-if="stock" label="所选范围无库存" :model-value="draft.stockless === true"
          :disabled="!!draft.lotId || !!draft.unitId" @update:model-value="set('stockless', $event === true)" />
        <fieldset v-if="stockFamily">
          <legend>库存粒度</legend>
          <UCheckbox v-for="option in activeGrain" :key="option.key" :label="option.label"
            :model-value="draft.stockless !== true && draft[option.key] === true"
            :disabled="draft.stockless === true || (option.key === 'lotDetail' && !!draft.lotId) || (option.key === 'serialDetail' && !!draft.unitId)"
            @update:model-value="set(option.key, $event === true)" />
        </fieldset>
        <UFormField v-if="view === 'expiry'" label="效期状态">
          <USelect :model-value="String(draft.expiry ?? 'all')" class="w-full" :items="[
            { value: 'all', label: '全部效期状态' }, { value: 'valid', label: '有效' }, { value: 'expired', label: '过期' },
            { value: 'uncertain', label: '效期不确定' }, { value: 'unknown', label: '未知' }, { value: 'soon', label: '即将到期' },
          ]" @update:model-value="set('expiry', $event)" />
        </UFormField>
        <UFormField v-if="view === 'loans'" label="应还状态">
          <USelect :model-value="String(draft.due ?? 'all')" class="w-full" :items="[
            { value: 'all', label: '全部应还状态' }, { value: 'overdue', label: '逾期' },
            { value: 'dated', label: '有应还日期' }, { value: 'undated', label: '无应还日期' },
          ]" @update:model-value="set('due', $event)" />
        </UFormField>
        <UFormField v-if="view === 'movements' && (draft.kind === 'issue' || picks('kinds').join(',') === 'issue')" label="出库用途">
          <USelect :model-value="String(draft.purpose ?? 'all')" class="w-full" :items="[
            { value: 'all', label: '全部出库用途' }, { value: 'distribution', label: '发放' },
            { value: 'dispose', label: '处置' }, { value: 'loss', label: '遗失' },
          ]" @update:model-value="set('purpose', $event === 'all' ? null : $event)" />
        </UFormField>
        <UCheckbox v-if="view === 'activities'" label="包含已归档活动" :model-value="draft.includeArchived === true"
          @update:model-value="set('includeArchived', $event === true)" />
        <ReportPeriodFields v-if="open && hasPeriod" v-model="draft" v-model:choice="periodChoice" v-model:valid="periodValid"
          :today="today" :reconciliation="view === 'reconciliation'" @change="periodEdited = true" />
        <BrowseCutoff v-if="open" v-model="draft" v-model:valid="cutoffValid" />
        <UFormField label="第一分组">
          <USelect :model-value="groupBy[0] ?? ''" :items="groupOptions" class="w-full" @update:model-value="group(0, $event)" />
        </UFormField>
        <UFormField label="第二分组">
          <USelect :model-value="groupBy[1] ?? ''" :items="groupOptions.filter(option => option.value !== groupBy[0])"
            class="w-full" :disabled="!groupBy[0]" @update:model-value="group(1, $event)" />
        </UFormField>
        <template v-if="layout !== 'table'">
          <UFormField label="排序字段">
            <USelect :model-value="sortOptions.find(option => option.value === draft.sort)?.value ?? sortOptions[0]?.value" :items="sortOptions" class="w-full" @update:model-value="set('sort', $event)" />
          </UFormField>
          <UFormField label="排序方向">
            <USelect :model-value="String(draft.direction ?? 'asc')" :items="[{ value: 'asc', label: '升序' }, { value: 'desc', label: '降序' }]"
              class="w-full" @update:model-value="set('direction', $event)" />
          </UFormField>
        </template>
        <p class="filter-explanation">数量按各自单位显示。当前库存列表提供文字字段排序。</p>
      </UForm>
      </OverlayMenuScope>
    </template>
    <template #footer>
      <UButton type="submit" form="stock-filter-form" :disabled="!cutoffValid || !periodValid">应用</UButton>
      <UButton type="button" variant="ghost" color="neutral" @click="edit(false)">取消</UButton>
    </template>
  </USlideover>
</template>

<style scoped>
.browse-filter-form { display: grid; gap: .9rem; }
.browse-filter-form fieldset { display: grid; gap: .5rem; }
.browse-filter-form legend { font-weight: 600; margin-block-end: .4rem; }
.filter-explanation { font-size: var(--text-small); color: var(--secondary); }
</style>
