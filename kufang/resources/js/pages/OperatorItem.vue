<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import Shell from '../OperatorShell.vue'
import ListDate from '../components/ListDate.vue'
import ItemTraceList from '../components/ItemTraceList.vue'
import BrowseCover from '../components/browse/BrowseCover.vue'
import BrowseLightbox from '../components/browse/BrowseLightbox.vue'
import BrowseTotals from '../components/browse/BrowseTotals.vue'
import ItemDetailMedia from '../components/media/ItemDetailMedia.vue'
import type { Cover } from '../components/browse/stockRegistry'
import { unitName } from '../locale'
import type { Totals } from '../reportBrowse'
import type { Session } from '../wire'

const props = defineProps<{ session: Session; data: {
  item: { id: string; name: string; code: string | null; aliases: string[]; barcodes?: string[];
    category?: string | null; retired: boolean; description: string | null; baseUnit: string; tracking: 'none' | 'lot' | 'serial' }
  conversions: { entryUnit: string; factor: string }[]
  unitLabels: Record<string, string>
  stock: { asOf: string; totals: Totals }
  thumbnail: Cover | null
  links: { label: string; href: string }[]
} }>()
const lightbox = ref<{ url: string; name: string }>()
const selectedPlace = new URLSearchParams(window.location.search).has('placeId')
const media = computed(() => props.data.links.find(link => link.href.startsWith(`/items/${props.data.item.id}/media`))?.href)
const tracking = { none: '无追踪', lot: '批次', serial: '序列号' }
const unit = (code: string) => props.data.unitLabels[code] ?? unitName(code)
</script>

<template>
  <Head :title="data.item.name" />
  <Shell :session="session" :title="data.item.name">
    <UCard :ui="{ body: 'grid gap-4 md:grid-cols-[14rem_minmax(0,1fr)]' }">
      <BrowseCover :cover="data.thumbnail" :name="data.item.name" interactive class="item-detail-cover"
        @open="url => lightbox = { url, name: data.item.name }" />
      <div class="stack">
        <div class="flex items-center gap-3 flex-wrap">
          <h1>{{ data.item.name }}</h1>
          <UBadge :color="data.item.retired ? 'neutral' : 'primary'" variant="soft">{{ data.item.retired ? '已停用' : '在用' }}</UBadge>
        </div>
        <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1">
          <dt>物品编号</dt><dd>{{ data.item.code ?? '—' }}</dd>
          <template v-if="data.item.category"><dt>分类</dt><dd>{{ data.item.category }}</dd></template>
          <dt>追踪方式</dt><dd>{{ tracking[data.item.tracking] }}</dd>
          <dt>基本单位</dt><dd>{{ unit(data.item.baseUnit) }}</dd>
          <template v-if="data.item.aliases.length"><dt>别名</dt><dd class="break-all">{{ data.item.aliases.join('、') }}</dd></template>
          <template v-if="data.item.barcodes?.length"><dt>条码</dt><dd class="break-all">{{ data.item.barcodes.join('、') }}</dd></template>
          <template v-if="data.item.description"><dt>备注</dt><dd class="whitespace-pre-wrap">{{ data.item.description }}</dd></template>
        </dl>
      </div>
    </UCard>
    <UCard>
      <template #header><h2>库存</h2></template>
      <BrowseTotals :totals="data.stock.totals" :unit-labels="data.unitLabels" />
      <p class="text-muted mt-2">截至 <ListDate :value="data.stock.asOf" show-time /></p>
    </UCard>
    <UCard v-if="data.conversions.length">
      <template #header><h2>单位换算</h2></template>
      <ul class="grid gap-2">
        <li v-for="conversion in data.conversions" :key="conversion.entryUnit">
          1 {{ unit(conversion.entryUnit) }} = {{ conversion.factor }} {{ unit(data.item.baseUnit) }}
        </li>
      </ul>
    </UCard>
    <ItemTraceList v-if="data.item.tracking !== 'none' && !selectedPlace" :item-id="data.item.id" :tracking="data.item.tracking" />
    <ItemDetailMedia v-if="media" :href="media" />
    <nav class="flex flex-wrap gap-2" aria-label="物品相关记录">
      <UButton v-for="link in data.links" :key="link.href" :to="link.href" external color="neutral" variant="outline">
        {{ link.label }}
      </UButton>
    </nav>
    <BrowseLightbox v-model="lightbox" />
  </Shell>
</template>

<style scoped>
.item-detail-cover { --browse-cover-size: min(100%, 14rem); }
</style>
