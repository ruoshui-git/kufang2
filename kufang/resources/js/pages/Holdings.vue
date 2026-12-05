<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3'
import { computed, nextTick, ref } from 'vue'
import Shell from '../OperatorShell.vue'
import FieldInput from '../components/FieldInput.vue'
import { conditions, expiries, unitName } from '../locale'
import type { HoldingsData, Session } from '../wire'

const { data, session } = defineProps<{ data: HoldingsData; session: Session }>()
const page = usePage()
const query = computed(() => new URL(page.url, window.location.origin).searchParams)

const extraFilters = {
  placeId: '库位编号', itemId: '物品编号', lotId: '批次编号', unitId: '单件编号', asOf: '库存截止时间',
} as const
const extraKeys = Object.keys(extraFilters) as (keyof typeof extraFilters)[]
const filterKeys = ['q', 'condition', 'expiry', ...extraKeys] as const
const filters = ref(Object.fromEntries(filterKeys.map(key => [key, query.value.get(key) ?? ''])) as
  Record<typeof filterKeys[number], string>)

const columns = { itemName: '物品名称', itemCode: '物品编码', qty: '数量' } as const
type Sort = keyof typeof columns
const currentSort = computed(() => query.value.get('sort'))
const direction = computed(() => query.value.get('direction') === 'desc' ? 'desc' : 'asc')
const busy = ref(false)
const error = ref('')
const alert = ref<HTMLElement>()
const hasPendingFilters = computed(() => filterKeys.some(key => filters.value[key] !== (query.value.get(key) ?? '')))

async function showError(message: string) {
  error.value = message
  await nextTick()
  alert.value?.focus()
}

function visit(params: URLSearchParams) {
  if (busy.value) return
  error.value = ''
  router.get(params.size ? `/holdings?${params}` : '/holdings', {}, {
    only: ['session', 'data'],
    preserveState: true,
    preserveScroll: true,
    onStart: () => { busy.value = true },
    onFinish: () => { busy.value = false },
    onHttpException: response => {
      if ([401, 403, 404].includes(response.status)) return
      void showError(response.status === 422 ? '筛选条件或分页已失效，请检查条件后重新筛选。' : '无法加载库存，请重试。')
      return false
    },
    onNetworkError: () => {
      void showError('网络连接失败，请重试。')
      return false
    },
  })
}

function filter() {
  const params = new URLSearchParams(query.value)
  params.delete('cursor')
  for (const key of filterKeys) {
    if (filters.value[key] === '') params.delete(key)
    else params.set(key, filters.value[key])
  }
  visit(params)
}

function sort(column: Sort | null) {
  const params = new URLSearchParams(query.value)
  params.delete('cursor')
  if (column) {
    params.set('sort', column)
    params.set('direction', column === currentSort.value && direction.value === 'asc' ? 'desc' : 'asc')
  } else {
    params.delete('sort')
    params.delete('direction')
  }
  visit(params)
}

function changePage(cursor?: string) {
  const params = new URLSearchParams(query.value)
  if (cursor) params.set('cursor', cursor)
  else params.delete('cursor')
  visit(params)
}
</script>

<template>
  <Head title="库存" />
  <Shell :session="session">
    <h1>库存</h1>
    <form class="panel stack" aria-label="筛选库存" @submit.prevent="filter">
      <fieldset :disabled="busy" class="fields">
        <FieldInput id="q" v-model="filters.q" label="物品名称或编码" type="search" />
        <div class="field">
          <label for="condition">状态</label>
          <select id="condition" v-model="filters.condition" class="touch">
            <option value="">全部状态</option>
            <option v-for="(label, key) in conditions" :key="key" :value="key">{{ label }}</option>
          </select>
        </div>
        <div class="field">
          <label for="expiry">有效期</label>
          <select id="expiry" v-model="filters.expiry" class="touch">
            <option value="">全部有效期</option>
            <option v-for="(label, key) in expiries" :key="key" :value="key">{{ label }}</option>
          </select>
        </div>
      </fieldset>
      <details :open="extraKeys.some(key => Boolean(filters[key])) || undefined">
        <summary class="touch w-fit cursor-pointer py-3">更多筛选条件</summary>
        <fieldset :disabled="busy" class="fields">
          <FieldInput v-for="key in extraKeys" :id="key" :key="key" v-model="filters[key]"
            :label="extraFilters[key]" :aria-describedby="key === 'asOf' ? 'as-of-help' : undefined">
            <small v-if="key === 'asOf'" id="as-of-help">请填写带时区的时间，例如 2026-12-04T12:00:00-05:00。</small>
          </FieldInput>
        </fieldset>
      </details>
      <div class="actions">
        <UButton class="touch" type="submit" :disabled="busy">筛选</UButton>
        <UButton v-if="currentSort" class="touch" color="neutral" variant="outline" type="button"
          :disabled="busy || hasPendingFilters" @click="sort(null)">恢复默认排序</UButton>
      </div>
    </form>

    <p v-if="error" ref="alert" tabindex="-1" class="error" role="alert">{{ error }}</p>
    <p role="status" class="muted">
      {{ busy ? '正在加载库存…' : data.rows.length ? `本页共 ${data.rows.length} 条库存记录` : '没有符合条件的库存记录。' }}
    </p>
    <div v-if="data.rows.length" class="table-scroll" tabindex="0" role="region" aria-label="库存列表">
      <table :aria-busy="busy">
        <thead>
          <tr>
            <th v-for="(label, column) in columns" :key="column" scope="col"
              :aria-sort="currentSort === column ? (direction === 'asc' ? 'ascending' : 'descending') : undefined">
              <button class="touch table-sort" type="button" :disabled="busy || hasPendingFilters" @click="sort(column)">
                {{ label }}<span v-if="currentSort === column" aria-hidden="true">{{ direction === 'asc' ? ' ↑' : ' ↓' }}</span>
              </button>
            </th>
            <th scope="col">库位编号</th>
            <th scope="col">状态</th>
            <th scope="col">批次或单件编号</th>
            <th scope="col">有效期</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in data.rows" :key="row.holdingId">
            <th scope="row">{{ row.itemName }}</th>
            <td>{{ row.itemCode }}</td>
            <td class="numeric">{{ row.qty }} {{ unitName(row.baseUnit) }}</td>
            <td class="identifier">{{ row.placeId }}</td>
            <td>{{ conditions[row.condition] }}</td>
            <td>{{ row.lotId ?? row.unitId ?? '—' }}</td>
            <td>{{ expiries[row.expiry] }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <div class="actions">
      <UButton v-if="query.has('cursor')" class="touch" color="neutral" variant="outline" type="button"
        :disabled="busy || hasPendingFilters" @click="changePage()">返回首页</UButton>
      <UButton v-if="data.nextCursor" class="touch" type="button"
        :disabled="busy || hasPendingFilters" @click="changePage(data.nextCursor)">下一页</UButton>
    </div>
  </Shell>
</template>
