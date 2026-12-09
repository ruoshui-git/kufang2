<script setup lang="ts" generic="K extends string">
import type { TableColumn } from '@nuxt/ui'
import { useMediaQuery, useResizeObserver } from '@vueuse/core'
import { computed, nextTick, ref, watch } from 'vue'
import ListDate from '../ListDate.vue'
import BrowseCover from './BrowseCover.vue'
import BrowseGroupBand from './BrowseGroupBand.vue'
import type { BrowseEntry } from './browseGroups'
import { identity } from './stockQuery'
import { formatColumn, type BrowseColumn, type OperatorRow, type PrefixGroup } from './stockRegistry'

const props = defineProps<{
  entries: BrowseEntry[]; visible: K[]; collapsed: Set<string>; selected?: Set<string>;
  registry: Record<K, BrowseColumn>; identityColumn: K; coverColumn: K; caption: string;
  rowHref: (row: OperatorRow) => string | undefined;
  unitLabels?: Record<string, string>;
  sort: string; direction: 'asc' | 'desc'; sortable: string[];
}>()
const widths = defineModel<Partial<Record<K, number>>>('widths', { required: true })
const wantedFocus = defineModel<string>('focusKey', { required: true })
const emit = defineEmits<{
  sort: [key: K]; toggleGroup: [group: PrefixGroup]; select: [row: OperatorRow]; cover: [url: string, row: OperatorRow];
}>()

// UTable provides a full-width expanded row after an anchor. Its hidden anchors have
// no controls; the first band can use body-top directly without an anchor.
const leading = computed(() => props.entries[0]?.group ? props.entries[0] : undefined)
const rows = computed(() => leading.value ? props.entries.slice(1) : props.entries)
const expanded = computed(() => Object.fromEntries(rows.value.filter(entry => entry.group).map(entry => [entry.id, true])))
const rowId = (entry: BrowseEntry) => entry.id
const meta = { class: { tr: ({ original }: { original: BrowseEntry }) => original.group ? 'browse-band-anchor' : '' } }
const selection = computed(() => props.selected !== undefined)
const selectionWidth = 50
const frame = ref<HTMLElement>()
const coarse = useMediaQuery('(pointer: coarse), (max-width: 599px)')
const overflow = ref(false)
const atStart = ref(true)
const atEnd = ref(true)
const scrollWidth = ref(0)
const cellText = (row: OperatorRow, key: K) => formatColumn(row, key, 'table', props.registry[key])
const widthOf = (key: K) => Math.max(props.registry[key].min, Math.min(props.registry[key].max, widths.value[key] ?? props.registry[key].width))
const minimumWidth = computed(() => props.visible.reduce((sum, key) => sum + widthOf(key), selection.value ? selectionWidth : 0))
const coverWidth = 'calc(var(--cell-thumbnail) + 2 * var(--cell-pad-inline))'
const hasCover = computed(() => props.visible.includes(props.coverColumn))
const tableWidth = computed(() => hasCover.value
  ? `calc(${minimumWidth.value - widthOf(props.coverColumn)}px + ${coverWidth})`
  : `${minimumWidth.value}px`)
const flexibleColumns = computed(() => props.visible.filter(key => key !== props.coverColumn && props.registry[key].flex === true))
function headerWidth(key: K) {
  if (key === props.coverColumn) return coverWidth
  if (flexibleColumns.value.length && !flexibleColumns.value.includes(key)) return `${widthOf(key)}px`
  const flexible = flexibleColumns.value.length || props.visible.length - Number(hasCover.value)
  return `calc(${widthOf(key)}px + max(0px, (100% - ${tableWidth.value}) / ${flexible}))`
}
const pinned = computed(() => overflow.value && (!coarse.value || (widthOf(props.identityColumn) + (selection.value ? selectionWidth : 0)) <= scrollWidth.value * .45))
const definitions = computed<TableColumn<BrowseEntry>[]>(() => [
  ...(selection.value ? [{
    id: 'selection', header: '选择', size: selectionWidth, enableSorting: false,
    meta: { style: { th: { width: `${selectionWidth}px` } } },
  }] : []),
  ...props.visible.map(key => {
    const isPinned = pinned.value && props.registry[key].pin
    return {
      id: key, accessorFn: (entry: BrowseEntry) => entry.row ? cellText(entry.row, key) : undefined,
      header: props.registry[key].label, enableSorting: props.sortable.includes(key),
      size: widthOf(key), minSize: props.registry[key].min, maxSize: props.registry[key].max,
      meta: {
        class: {
          th: [isPinned && 'browse-pin', props.registry[key].numeric && 'browse-number-heading'].filter(Boolean).join(' '),
          td: [isPinned && 'browse-pin', props.registry[key].numeric && 'browse-number'].filter(Boolean).join(' '),
        },
        style: { th: { width: headerWidth(key) } },
      },
    }
  }),
])
const sorting = computed(() => [{ id: props.sort, desc: props.direction === 'desc' }])
const manualSort = { manualSorting: true }
const expandable = { getRowCanExpand: ({ original }: { original: BrowseEntry }) => Boolean(original.group) }

function measure() {
  const scroll = frame.value?.querySelector<HTMLElement>('.browse-scroller')
  const tableHeader = scroll?.querySelector<HTMLElement>('thead')
  if (!scroll) return
  scrollWidth.value = scroll.clientWidth
  overflow.value = scroll.scrollWidth > scroll.clientWidth + 1
  atStart.value = scroll.scrollLeft <= 1
  atEnd.value = scroll.scrollLeft + scroll.clientWidth >= scroll.scrollWidth - 1
  if (tableHeader) frame.value?.style.setProperty('--browse-thead', `${tableHeader.getBoundingClientRect().height}px`)
}
useResizeObserver(frame, measure)
watch([minimumWidth, () => props.entries], () => void nextTick(measure), { immediate: true })

function advance(direction: number) {
  const scroll = frame.value?.querySelector<HTMLElement>('.browse-scroller')
  scroll?.scrollBy({ left: direction * scroll.clientWidth * .8 })
}

const active = computed(() => props.entries.find(entry => entry.id === wantedFocus.value)?.id ?? props.entries[0]?.id)
function focus(id: string) {
  wantedFocus.value = id
  void nextTick(() => {
    const target = [...(frame.value?.querySelectorAll<HTMLElement>('[data-browse-focus]') ?? [])]
      .find(element => element.dataset.browseFocus === id)
    target?.focus()
  })
}

function moveFocus(event: KeyboardEvent) {
  if (!(event.target instanceof HTMLElement) || !event.target.dataset.browseFocus) return
  const id = event.target.dataset.browseFocus
  const current = props.entries.findIndex(entry => entry.id === id)
  const row = props.entries[current]?.row
  if (selection.value && row && (event.key === 'Enter' || event.key === ' ')) {
    event.preventDefault()
    emit('select', row)
    return
  }
  const first = event.key === 'Home'
  const last = event.key === 'End'
  const step = event.key === 'ArrowDown' ? 1 : event.key === 'ArrowUp' ? -1 : 0
  if (!first && !last && !step) return
  event.preventDefault()
  const next = props.entries[first ? 0 : last ? props.entries.length - 1 : current + step]
  if (next) focus(next.id)
}
function toggle(entry: BrowseEntry) {
  if (!entry.group) return
  emit('toggleGroup', entry.group)
  focus(entry.id)
}
function selectByClick(event: MouseEvent) {
  if (!selection.value || !(event.target instanceof Element)
    || event.target.closest('a, button, input, label, [role=checkbox]')) return
  const id = event.target.closest('tr')?.querySelector<HTMLElement>('[data-browse-focus]')?.dataset.browseFocus
  const row = props.entries.find(entry => entry.id === id)?.row
  if (row) emit('select', row)
}
function setWidth(key: K, value: number) {
  const column = props.registry[key]
  widths.value = { ...widths.value, [key]: Math.max(column.min, Math.min(column.max, value)) }
}

let drag: { key: K; pointer: number; origin: number; width: number } | undefined
function startWidth(event: PointerEvent, key: K) {
  if (event.button !== 0 || !(event.currentTarget instanceof HTMLElement)) return
  event.preventDefault()
  event.currentTarget.focus()
  event.currentTarget.setPointerCapture(event.pointerId)
  drag = { key, pointer: event.pointerId, origin: event.clientX, width: widthOf(key) }
}
function dragWidth(event: PointerEvent) {
  if (drag?.pointer === event.pointerId) setWidth(drag.key, drag.width + event.clientX - drag.origin)
}
function keyWidth(event: KeyboardEvent, key: K) {
  const limits = props.registry[key]
  const delta = event.shiftKey ? 24 : 8
  const value = { ArrowLeft: widthOf(key) - delta, ArrowRight: widthOf(key) + delta, Home: limits.min, End: limits.max }[event.key]
  if (value === undefined) return
  event.preventDefault()
  setWidth(key, value)
}

defineExpose({ focus })
</script>

<template>
  <div ref="frame" class="browse-table-frame" :class="{ 'browse-pin-selection': pinned && selection }"
    :style="{ '--browse-min-width': tableWidth, '--browse-identity-left': pinned && selection ? `${selectionWidth}px` : '0px' }"
    @keydown="moveFocus" @click="selectByClick" @scroll.capture="measure">
    <div v-if="overflow" class="browse-table-advances" role="group" aria-label="表格横向滚动">
      <UButton icon="i-lucide-arrow-left" type="button" color="neutral" variant="ghost" size="xs" aria-label="向左滚动表格" :disabled="atStart" @click="advance(-1)" />
      <UButton icon="i-lucide-arrow-right" type="button" color="neutral" variant="ghost" size="xs" aria-label="向右滚动表格" :disabled="atEnd" @click="advance(1)" />
    </div>
    <div class="browse-scroll-frame" :class="{ 'browse-overflow-start': !atStart, 'browse-overflow-end': !atEnd }">
      <UTable :data="rows" :columns="definitions" :get-row-id="rowId" :meta="meta" :expanded="expanded"
        :expanded-options="expandable" :sorting="sorting" :sorting-options="manualSort" sticky="header" :caption="caption"
        :ui="{ root: 'browse-scroller', base: 'browse-native-table', caption: 'sr-only', separator: 'hidden' }">
        <template #body-top>
          <tr v-if="leading?.group" class="browse-first-band" :data-level="leading.group.parentKey ? 2 : 1">
            <td :colspan="visible.length + Number(selection)">
              <BrowseGroupBand :group="leading.group" :collapsed="collapsed.has(identity(leading.group.key))" :unit-labels="unitLabels"
                :focus-id="leading.id" :tab="active === leading.id ? 0 : -1" @focus="wantedFocus = leading.id" @toggle="toggle(leading)" />
            </td>
          </tr>
        </template>
        <template #expanded="{ row }">
          <BrowseGroupBand v-if="row.original.group" :group="row.original.group" :collapsed="collapsed.has(identity(row.original.group.key))" :unit-labels="unitLabels"
            :focus-id="row.original.id" :tab="active === row.original.id ? 0 : -1"
            @focus="wantedFocus = row.original.id" @toggle="toggle(row.original)" />
        </template>
        <template v-for="key in visible" :key="key" #[`${key}-header`]>
          <div class="browse-column-header">
            <UButton v-if="sortable.includes(key)" color="neutral" variant="ghost" size="xs" type="button"
              class="browse-column-sort" :trailing-icon="sort === key ? (direction === 'asc' ? 'i-lucide-arrow-up' : 'i-lucide-arrow-down') : 'i-lucide-arrow-up-down'"
              @click="emit('sort', key)">{{ registry[key].label }}</UButton>
            <span v-else>{{ registry[key].label }}</span>
            <span v-if="key !== coverColumn" role="separator" tabindex="0" aria-orientation="vertical"
              :aria-label="`调整${registry[key].label}列宽`" :aria-valuemin="registry[key].min" :aria-valuemax="registry[key].max"
              :aria-valuenow="widthOf(key)" :aria-valuetext="`${widthOf(key)} 像素`" class="browse-resize"
              @pointerdown="startWidth($event, key)" @pointermove="dragWidth" @lostpointercapture="drag = undefined"
              @keydown="keyWidth($event, key)" />
          </div>
        </template>
        <template v-for="key in visible" :key="key" #[`${key}-cell`]="{ row }">
          <template v-if="row.original.row">
            <BrowseCover v-if="key === coverColumn" :cover="row.original.row.operator?.thumbnail"
              :name="cellText(row.original.row, identityColumn)" :interactive="!selection"
              @open="emit('cover', $event, row.original.row)" />
            <div v-else-if="key === identityColumn" data-m7-result-row class="browse-cell browse-identity" :tabindex="active === row.original.id ? 0 : -1"
              :data-browse-focus="row.original.id" @focus="wantedFocus = row.original.id">
              <ULink v-if="!selection && rowHref(row.original.row)" :to="rowHref(row.original.row)" external
                :title="cellText(row.original.row, key)">{{ cellText(row.original.row, key) }}</ULink>
              <span v-else :title="cellText(row.original.row, key)">{{ cellText(row.original.row, key) }}</span>
            </div>
            <ULink v-else-if="!selection && registry[key].href?.(row.original.row)" :to="registry[key].href?.(row.original.row)" external class="browse-cell text-primary">
              {{ cellText(row.original.row, key) }}
            </ULink>
            <UBadge v-else-if="['place', 'locationCount'].includes(key) && row.original.row.cells.placeCodePath" color="primary" variant="soft" icon="i-lucide-warehouse"
              :title="String(row.original.row.cells.placeLabel ?? '')" class="browse-place"><span class="browse-cell">{{ cellText(row.original.row, key) }}</span></UBadge>
            <ListDate v-else-if="registry[key].date && typeof row.original.row.cells[key] === 'string'" class="browse-cell"
              :value="row.original.row.cells[key]" :show-time="registry[key].date === 'minute'" />
            <span v-else class="browse-cell" :class="{ 'browse-available': key === 'available' }" :title="cellText(row.original.row, key)">
              {{ cellText(row.original.row, key) }}
            </span>
          </template>
        </template>
        <template #selection-cell="{ row }">
          <UCheckbox v-if="row.original.row" :model-value="selected?.has(identity(row.original.row.id))"
            :aria-label="`选择 ${cellText(row.original.row, identityColumn)}`" @update:model-value="emit('select', row.original.row)" />
        </template>
      </UTable>
    </div>
  </div>
</template>

<style scoped>
.browse-table-frame { min-width: 0; isolation: isolate; --browse-thead: var(--table-row-height); }
.browse-table-advances { display: flex; justify-content: flex-end; }
.browse-scroll-frame { position: relative; border: 1px solid var(--separator); border-radius: var(--radius-inner); background: var(--surface); }
.browse-table-frame :deep(.browse-scroller) {
  overflow: auto;
  max-height: max(14rem, calc(100dvh - var(--operator-header-height) - var(--operator-bottom-height) - 15rem));
  border-radius: inherit;
  scroll-padding-block: calc(var(--browse-thead) + 2 * var(--group-row-height)) var(--cell-pad-block);
}
.browse-table-frame :deep(.browse-native-table) {
  width: max(100%, var(--browse-min-width));
  border-collapse: separate;
  border-spacing: 0;
  table-layout: fixed;
}
.browse-table-frame :deep(thead) { z-index: 11; background: var(--surface); }
.browse-table-frame :deep(th), .browse-table-frame :deep(td) {
  padding: var(--cell-pad-block) var(--cell-pad-inline);
  border-bottom: 1px solid var(--separator);
}
.browse-table-frame :deep(td) { vertical-align: middle; }
.browse-table-frame :deep(tbody > tr:not(.browse-band-anchor):not(:has(.browse-group-band))) { height: var(--table-row-height); }
.browse-table-frame :deep(.browse-pin) { position: sticky; left: var(--browse-identity-left); z-index: 7; background: var(--surface); }
.browse-pin-selection :deep(th:first-child), .browse-pin-selection :deep(tbody > tr:not(:has(.browse-group-band)) > td:first-child) {
  position: sticky; left: 0; z-index: 7; background: var(--surface);
}
.browse-table-frame :deep(.browse-band-anchor) { display: none; }
.browse-table-frame :deep(tr:has(.browse-group-band)) { position: sticky; z-index: 9; top: calc(var(--browse-thead) + var(--group-row-height)); }
.browse-table-frame :deep(tr:has(.browse-group-band[data-level='1'])) { z-index: 10; top: var(--browse-thead); }
.browse-table-frame :deep(tr:has(.browse-group-band) > td) { height: var(--group-row-height); padding: 0; border: none; }
.browse-table-frame :deep(.browse-group-band) { position: sticky; left: 0; width: min(100cqi, 100%); }
.browse-scroll-frame { container-type: inline-size; }
.browse-column-header { display: flex; align-items: center; position: relative; padding-inline-end: 12px; white-space: nowrap; min-height: var(--cell-control); }
.browse-column-sort { padding-inline: 0; min-width: 0; font-weight: 650; }
.browse-resize { position: absolute; inset: 0 -8px 0 auto; width: 18px; cursor: col-resize; touch-action: none; }
.browse-resize::after { content: ''; position: absolute; inset: 25% 8px; background: transparent; }
.browse-column-header:hover .browse-resize::after, .browse-resize:focus-visible::after { background: var(--focus); width: 2px; }
.browse-cell { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-variant-numeric: tabular-nums; }
.browse-place { display: inline-flex; max-width: 100%; vertical-align: middle; }
.browse-identity { font-weight: 650; }
.browse-identity a { color: var(--brand); }
.browse-identity a:hover { text-decoration: underline; }
.browse-table-frame :deep(.browse-number) { text-align: end; }
.browse-table-frame :deep(.browse-number-heading) { text-align: end; }
.browse-table-frame :deep(.browse-number-heading .browse-column-header) { justify-content: flex-end; padding-inline-end: 0; }
.browse-available { font-weight: 750; }
.browse-identity:focus-visible { outline-offset: -2px; }
@media (max-width: 599px), (pointer: coarse) {
  .browse-table-advances { display: none; }
  .browse-column-header { min-height: var(--touch-size); padding-inline-end: 18px; }
  .browse-column-sort { min-height: var(--touch-size); }
  .browse-resize { width: 24px; }
  .browse-overflow-end::after, .browse-overflow-start::before {
    position: absolute; content: ''; z-index: 12; inset-block: 0; width: 12px; pointer-events: none;
  }
  .browse-overflow-end::after { inset-inline-end: 0; background: linear-gradient(to left, rgb(20 45 30 / .15), transparent); }
  .browse-overflow-start::before { inset-inline-start: 0; background: linear-gradient(to right, rgb(20 45 30 / .15), transparent); }
}
</style>
