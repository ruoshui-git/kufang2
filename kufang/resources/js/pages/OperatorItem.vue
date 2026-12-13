<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed } from 'vue'
import Shell from '../OperatorShell.vue'
import DetailHeader from '../components/DetailHeader.vue'
import ListDate from '../components/ListDate.vue'
import ItemDetailReport from '../components/ItemDetailReport.vue'
import ItemTraceList from '../components/ItemTraceList.vue'
import ItemDetailMedia from '../components/media/ItemDetailMedia.vue'
import { decimal, type Cover } from '../components/browse/stockRegistry'
import { detailUnitName } from '../components/detailLabels'
import { navigationCutoff, reportPath, type Totals } from '../reportBrowse'
import type { Session } from '../wire'

const props = defineProps<{ session: Session; canEditItem: boolean; data: {
  item: { id: string; name: string; code: string | null; aliases: string[]; barcodes?: string[];
    category?: string | null; retired: boolean; description: string | null; baseUnit: string; tracking: 'none' | 'lot' | 'serial' }
  conversions: { entryUnit: string; factor: string }[]
  unitLabels: Record<string, string>
  stock: { asOf: string; totals: Totals }
  thumbnail: Cover | null
  links: { label: string; href: string }[]
} }>()
const selectors = new URLSearchParams(window.location.search)
const placeId = selectors.get('placeId')
const asOf = computed(() => navigationCutoff({ asOf: selectors.get('asOf'), asOfDay: selectors.get('asOfDay') }, props.data.stock.asOf))
const stockScope = computed(() => ({ profile: 'operator', placeId, asOf: asOf.value }))
const scope = computed(() => ({ ...stockScope.value, itemId: props.data.item.id }))
const media = computed(() => props.data.links.find(link => link.href.startsWith(`/items/${props.data.item.id}/media`))?.href)
const provenance = computed(() => props.data.links.filter(link => link.href.startsWith('/events/')))
const tracking = { none: '不追踪', lot: '批次', serial: '序列号' }
const unit = (code: string) => detailUnitName(code, props.data.unitLabels)
const metrics = [{ key: 'available', label: '可用' }, { key: 'loaned', label: '借出' }, { key: 'damaged', label: '损坏' }]
const stock = computed(() => props.data.stock.totals.byUnit.length ? props.data.stock.totals.byUnit
  : [{ baseUnit: props.data.item.baseUnit, quantities: {} }])
const stockAction = computed(() => ({ label: '查看库存', icon: 'i-lucide-package',
  to: reportPath('/browse/stock', { ...scope.value, locationDetail: placeId ? true : null }), external: true }))
const primary = computed(() => props.canEditItem
  ? { label: '编辑物品资料', to: `/admin/catalog/items/${props.data.item.id}`, icon: 'i-lucide-pencil' }
  : stockAction.value)
const actions = computed(() => [
  ...(props.canEditItem ? [stockAction.value] : []),
  ...props.data.links.filter(link => /^\/browse\/(locations|expiry)\?|^\/items\//.test(link.href))
    .map(({ href, label }) => ({ label, to: href, external: true })),
])
</script>

<template>
  <Head :title="data.item.name" />
  <Shell :session="session" :title="data.item.name">
    <DetailHeader title="物品详情" :back="{ label: '返回库存', to: reportPath('/browse/stock', { ...stockScope, locationDetail: placeId ? true : null }) }"
      :primary="primary" :actions="actions" />
    <ItemDetailMedia :href="media" :item-id="data.item.id" :place-id="placeId" :cover="data.thumbnail" :name="data.item.name">
      <div class="stack">
        <div class="stack">
          <p v-if="data.item.category || data.item.code" class="text-muted break-anywhere">{{ [data.item.category, data.item.code].filter(Boolean).join(' · ') }}</p>
          <div class="flex flex-wrap items-center gap-3">
            <h2 class="break-anywhere">{{ data.item.name }}</h2>
            <UBadge :color="data.item.retired ? 'neutral' : 'primary'" variant="soft">{{ data.item.retired ? '已停用' : '在用' }}</UBadge>
          </div>
        </div>
        <dl v-for="balance in stock" :key="balance.baseUnit" class="grid grid-cols-3 gap-2" data-detail-item-stock>
          <div v-for="metric in metrics" :key="metric.key" class="min-w-0 rounded-lg bg-elevated px-2 py-3 sm:px-3">
            <dt class="text-muted text-sm">{{ metric.label }}</dt>
            <dd class="break-anywhere tabular-nums"><b class="text-lg">{{ decimal(balance.quantities[metric.key] ?? '0') }}</b> {{ unit(balance.baseUnit) }}</dd>
          </div>
        </dl>
        <dl class="grid grid-cols-2 gap-3 lg:grid-cols-3">
          <div v-if="data.item.barcodes?.length"><dt>条码</dt><dd class="break-anywhere">{{ data.item.barcodes.join('、') }}</dd></div>
          <div><dt>单位</dt><dd>{{ unit(data.item.baseUnit) }}</dd></div>
          <div><dt>追踪方式</dt><dd>{{ tracking[data.item.tracking] }}</dd></div>
          <div v-if="data.item.aliases.length"><dt>别名</dt><dd class="break-anywhere">{{ data.item.aliases.join('、') }}</dd></div>
          <div v-if="data.conversions.length" class="col-span-full">
            <dt>单位换算</dt>
            <dd><ul class="flex flex-wrap gap-x-4 gap-y-1"><li v-for="conversion in data.conversions" :key="conversion.entryUnit">
              1 {{ unit(conversion.entryUnit) }} = {{ conversion.factor }} {{ unit(data.item.baseUnit) }}
            </li></ul></dd>
          </div>
          <div v-if="data.item.description" class="col-span-full"><dt>备注</dt><dd class="whitespace-pre-wrap break-anywhere">{{ data.item.description }}</dd></div>
        </dl>
        <p class="text-muted text-sm">库存截至 <ListDate :value="data.stock.asOf" cutoff /></p>
      </div>
    </ItemDetailMedia>
    <ItemDetailReport view="locations" :scope="scope" :unit-labels="data.unitLabels" :base-unit="data.item.baseUnit" />
    <template v-if="data.item.tracking !== 'none'">
      <ItemTraceList v-if="!placeId && !asOf" :item-id="data.item.id" :tracking="data.item.tracking" />
      <ItemDetailReport v-else :view="data.item.tracking" :scope="scope" :unit-labels="data.unitLabels" :base-unit="data.item.baseUnit" />
    </template>
    <ItemDetailReport view="movements" :scope="scope" :unit-labels="data.unitLabels" :base-unit="data.item.baseUnit" />
    <ItemDetailReport view="loans" :scope="scope" :unit-labels="data.unitLabels" :base-unit="data.item.baseUnit" />
    <UCard v-if="provenance.length" data-detail-item-provenance>
      <template #header><h2>导入来源</h2></template>
      <ul class="grid gap-2"><li v-for="link in provenance" :key="link.href"><ULink :to="link.href" external class="text-link">{{ link.label }}</ULink></li></ul>
    </UCard>
  </Shell>
</template>
