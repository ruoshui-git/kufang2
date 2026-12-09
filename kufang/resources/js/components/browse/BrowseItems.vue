<script setup lang="ts">
import { computed } from 'vue'
import BrowseCover from './BrowseCover.vue'
import BrowseGroupBand from './BrowseGroupBand.vue'
import type { BrowseEntry } from './browseGroups'
import { identity } from './stockQuery'
import { cellText, itemLink, stockColumns, type ColumnKey, type OperatorRow, type PrefixGroup } from './stockRegistry'

const props = defineProps<{
  layout: 'card' | 'list'; visible: ColumnKey[]; entries: BrowseEntry[]; collapsed: Set<string>; selected?: Set<string>;
}>()
const emit = defineEmits<{
  toggleGroup: [group: PrefixGroup]; cover: [url: string, row: OperatorRow]; details: [row: OperatorRow]; select: [row: OperatorRow];
}>()
const hasCover = computed(() => props.visible.includes('cover'))
const primary = computed(() => props.visible.filter(key => stockColumns[key].roles[props.layout] === 'amount'))
const meta = computed(() => props.visible.filter(key => stockColumns[key].roles[props.layout] === 'meta'))
const fields = computed(() => props.visible
  .filter(key => stockColumns[key].roles[props.layout] === 'field')
  .slice(0, props.layout === 'card' ? 8 : 6))
function selectByClick(event: MouseEvent, row: OperatorRow) {
  if (props.selected && event.target instanceof Element
    && !event.target.closest('a, button, input, label, [role=checkbox]')) emit('select', row)
}
</script>

<template>
  <div class="browse-items" :class="`browse-items--${layout}`">
    <template v-for="entry in entries" :key="entry.id">
      <BrowseGroupBand v-if="entry.group" class="item-group" :group="entry.group" :collapsed="collapsed.has(identity(entry.group.key))"
        @toggle="emit('toggleGroup', entry.group)" />
      <UCard v-else data-m7-result-row :data-browse-focus="entry.id" tabindex="-1"
        class="browse-item" :ui="{ body: 'browse-item-body' }" @click="selectByClick($event, entry.row)">
        <BrowseCover v-if="hasCover" :cover="entry.row.operator?.thumbnail" :name="cellText(entry.row, 'itemName', layout)"
          :interactive="!selected" @open="emit('cover', $event, entry.row)" />
        <div class="item-content">
          <p v-if="meta.length" class="item-meta">
            <span v-for="key in meta" :key="key">{{ cellText(entry.row, key, layout) }}</span>
          </p>
          <div class="item-lead">
            <UCheckbox v-if="selected" :model-value="selected.has(identity(entry.row.id))"
              :aria-label="`选择 ${cellText(entry.row, 'itemName', layout)}`" @update:model-value="emit('select', entry.row)" />
            <ULink v-if="!selected && itemLink(entry.row)" :to="itemLink(entry.row)?.href" class="item-name" external>
              {{ cellText(entry.row, 'itemName', layout) }}
            </ULink>
            <strong v-else class="item-name">{{ cellText(entry.row, 'itemName', layout) }}</strong>
            <span v-for="key in primary" :key="key" class="item-amount" :aria-label="stockColumns[key].label">{{ cellText(entry.row, key, layout) }}</span>
          </div>
          <dl v-if="fields.length" class="item-fields">
            <div v-for="key in fields" :key="key">
              <dt>{{ stockColumns[key].label }}</dt><dd :title="cellText(entry.row, key, layout)">{{ cellText(entry.row, key, layout) }}</dd>
            </div>
          </dl>
        </div>
        <UButton type="button" color="neutral" variant="ghost" icon="i-lucide-ellipsis" size="xs"
          :aria-label="`更多字段：${cellText(entry.row, 'itemName', layout)}`" class="item-more" @click="emit('details', entry.row)" />
      </UCard>
    </template>
  </div>
</template>

<style scoped>
.browse-items { display: grid; gap: .45rem; min-width: 0; }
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
.item-amount { font-weight: 650; color: var(--brand); font-variant-numeric: tabular-nums; }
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
