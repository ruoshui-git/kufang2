<script setup lang="ts" generic="K extends string">
import { computed } from 'vue'
import ListDate from '../ListDate.vue'
import BrowseCover from './BrowseCover.vue'
import BrowseGroupBand from './BrowseGroupBand.vue'
import type { BrowseEntry } from './browseGroups'
import { identity } from './stockQuery'
import { formatColumn, type BrowseColumn, type OperatorRow, type PrefixGroup } from './stockRegistry'

const props = defineProps<{
  registry: Record<K, BrowseColumn>; identityColumn: K; coverColumn: K;
  rowHref: (row: OperatorRow) => string | undefined;
  unitLabels?: Record<string, string>;
  layout: 'card' | 'list'; visible: K[]; entries: BrowseEntry[]; collapsed: Set<string>; selected?: Set<string>; loanQuantities?: boolean;
}>()
const emit = defineEmits<{
  toggleGroup: [group: PrefixGroup]; cover: [url: string, row: OperatorRow]; details: [row: OperatorRow]; select: [row: OperatorRow];
}>()
const cellText = (row: OperatorRow, key: K) => formatColumn(row, key, props.layout, props.registry[key])
const hasCover = computed(() => props.visible.includes(props.coverColumn))
const primary = computed(() => props.visible.filter(key => props.registry[key].roles[props.layout] === 'amount'))
const meta = computed(() => props.visible.filter(key => props.registry[key].roles[props.layout] === 'meta'))
const fields = computed(() => {
  const visible = props.visible.filter(key => props.registry[key].roles[props.layout] === 'field')
  if (props.layout === 'card') return visible.slice(0, 8)
  const timestamp = visible.find(key => key === 'effectiveAt')
  return (timestamp ? [timestamp, ...visible.filter(key => key !== timestamp)] : visible).slice(0, 6)
})
function secondaryAmount(row: OperatorRow) {
  if (!props.loanQuantities || props.layout !== 'list' || primary.value.length < 2) return undefined
  const outstanding = row.cells.outstanding
  const amounts = Array.isArray(outstanding) ? outstanding.flatMap(part => 'quantity' in part ? [part.quantity] : [])
    : [String(outstanding ?? '0')]
  const open = amounts.some(value => /[1-9]/.test(value))
  return primary.value.find(key => key === (open ? 'lent' : 'outstanding'))
}
function selectByClick(event: MouseEvent, row: OperatorRow) {
  if (props.selected && event.target instanceof Element
    && !event.target.closest('a, button, input, label, [role=checkbox]')) emit('select', row)
}
</script>

<template>
  <div class="browse-items" :class="`browse-items--${layout}`">
    <template v-for="entry in entries" :key="entry.id">
      <BrowseGroupBand v-if="entry.group" class="item-group" :group="entry.group" :collapsed="collapsed.has(identity(entry.group.key))"
        :unit-labels="unitLabels" @toggle="emit('toggleGroup', entry.group)" />
      <UCard v-else data-m7-result-row :data-browse-focus="entry.id" tabindex="-1"
        class="browse-item" :ui="{ root: layout === 'list' ? 'rounded-none ring-0 bg-transparent' : undefined, body: 'browse-item-body' }"
        @click="selectByClick($event, entry.row)">
        <BrowseCover v-if="hasCover" :cover="entry.row.operator?.thumbnail" :name="cellText(entry.row, identityColumn)"
          :interactive="!selected" @open="emit('cover', $event, entry.row)" />
        <div class="item-content">
          <p v-if="meta.length" class="item-meta">
            <span v-for="key in meta" :key="key">{{ cellText(entry.row, key) }}</span>
          </p>
          <div class="item-lead">
            <UCheckbox v-if="selected" :model-value="selected.has(identity(entry.row.id))"
              :aria-label="`选择 ${cellText(entry.row, identityColumn)}`" @update:model-value="emit('select', entry.row)" />
            <ULink v-if="!selected && rowHref(entry.row)" :to="rowHref(entry.row)" class="item-name" external>
              {{ cellText(entry.row, identityColumn) }}
            </ULink>
            <strong v-else class="item-name">{{ cellText(entry.row, identityColumn) }}</strong>
            <template v-for="key in primary" :key="key">
              <span v-if="key !== secondaryAmount(entry.row)" class="item-amount" :aria-label="registry[key].label">{{ cellText(entry.row, key) }}</span>
            </template>
          </div>
          <p v-if="layout === 'list' && (fields.length || secondaryAmount(entry.row))" class="item-metadata">
            <template v-for="key in primary" :key="key">
              <span v-if="key === secondaryAmount(entry.row)" class="item-secondary-amount">{{ registry[key].label }} {{ cellText(entry.row, key) }}<span v-if="fields.length" aria-hidden="true"> · </span></span>
            </template>
            <template v-for="(key, index) in fields" :key="key">
              <span v-if="index" aria-hidden="true"> · </span>
              <ULink v-if="!selected && registry[key].href?.(entry.row)" :to="registry[key].href?.(entry.row)" external class="text-primary underline underline-offset-2">{{ cellText(entry.row, key) }}</ULink>
              <ListDate v-else-if="registry[key].date && typeof entry.row.cells[key] === 'string'"
                :value="entry.row.cells[key]" :show-time="registry[key].date === 'minute'" />
              <span v-else :title="registry[key].label">{{ cellText(entry.row, key) }}</span>
            </template>
          </p>
          <dl v-else-if="fields.length" class="item-fields">
            <div v-for="key in fields" :key="key">
              <dt>{{ registry[key].label }}</dt>
              <dd :title="cellText(entry.row, key)">
                <ULink v-if="!selected && registry[key].href?.(entry.row)" :to="registry[key].href?.(entry.row)" external class="text-primary">{{ cellText(entry.row, key) }}</ULink>
                <template v-else>{{ cellText(entry.row, key) }}</template>
              </dd>
            </div>
          </dl>
        </div>
        <UButton type="button" color="neutral" variant="ghost" icon="i-lucide-ellipsis" size="xs"
          :aria-label="`更多字段：${cellText(entry.row, identityColumn)}`" class="item-more" @click="emit('details', entry.row)" />
      </UCard>
    </template>
  </div>
</template>

<style scoped>
.browse-items { display: grid; gap: .45rem; min-width: 0; }
.browse-items--list { gap: 0; background: var(--surface); border: 1px solid var(--separator); border-radius: var(--radius-card); overflow: clip; }
.browse-items--list .browse-item + .browse-item { border-top: 1px solid var(--separator); }
.browse-items--card { grid-template-columns: repeat(auto-fill, minmax(min(100%, var(--preferred-card-width)), 1fr)); }
.browse-items--card .item-group { grid-column: 1 / -1; }
.browse-item { min-width: 0; --browse-cover-size: var(--phone-thumbnail); }
.browse-item :deep(.browse-item-body) {
  display: flex; align-items: start; gap: max(6px, var(--cell-pad-inline));
  padding: var(--cell-pad-block) var(--cell-pad-inline);
}
.browse-items--list .browse-item :deep(.browse-item-body) { min-height: var(--phone-item-row); align-items: center; }
.browse-items--card .browse-item { --browse-cover-size: 100%; }
.browse-items--card .browse-item :deep(.browse-item-body) { display: grid; height: 100%; }
.item-content { flex: 1; min-width: 0; }
.item-lead { display: flex; flex-wrap: wrap; align-items: baseline; gap: .1rem .6rem; }
.item-name { font-weight: 650; color: var(--ink); overflow-wrap: anywhere; }
.item-name:is(a) { color: var(--brand); }
.item-amount { margin-inline-start: auto; font-weight: 750; color: var(--ink); font-variant-numeric: tabular-nums; white-space: nowrap; }
.item-metadata { margin-block-start: .3rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; color: var(--secondary); font-size: var(--text-small); }
.item-meta, .item-fields { display: flex; flex-wrap: wrap; gap: .1rem .55rem; color: var(--secondary); font-size: var(--text-small); }
.item-fields div { display: flex; min-width: 0; gap: .25rem; }
.item-fields dt { flex: none; }
.item-fields dd { max-width: 28ch; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.item-more { justify-self: end; align-self: center; }
@media (max-width: 599px) {
  .browse-items--card { grid-template-columns: repeat(auto-fill, minmax(min(100%, calc(8.4rem * var(--text-scale))), 1fr)); }
  .item-more { min-width: var(--touch-size); min-height: var(--touch-size); justify-content: center; }
}
</style>
