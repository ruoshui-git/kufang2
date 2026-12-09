import { useMediaQuery } from '@vueuse/core'
import { computed, ref, watch } from 'vue'
import { columnKeys, layoutOptions, type BrowseLayout, type ColumnKey } from './stockRegistry'

export type ColumnPreference = { hidden: ColumnKey[]; shown: ColumnKey[]; order: ColumnKey[] }
type DisplayPreference = {
  layout: BrowseLayout | null
  columns: Partial<Record<BrowseLayout, ColumnPreference>>
  widths: Partial<Record<ColumnKey, number>>
}

export const defaultColumns = (): ColumnPreference => ({ hidden: [], shown: [], order: [] })
const defaults = (): DisplayPreference => ({ layout: null, columns: {}, widths: {} })
const validColumns = (value: unknown): ColumnKey[] => Array.isArray(value)
  ? [...new Set(value.filter((key): key is ColumnKey => columnKeys.includes(key)))] : []

function read(key: string): DisplayPreference {
  try {
    const raw = JSON.parse(localStorage.getItem(key) ?? 'null')
    if (!raw) return defaults()
    return {
      layout: ['table', 'list', 'card'].includes(raw.layout) ? raw.layout : null,
      columns: Object.fromEntries(layoutOptions.map(({ value }) => {
        const pref = raw.columns?.[value]
        return [value, { hidden: validColumns(pref?.hidden), shown: validColumns(pref?.shown), order: validColumns(pref?.order) }]
      })),
      widths: Object.fromEntries(columnKeys.flatMap(column => Number.isFinite(raw.widths?.[column]) ? [[column, raw.widths[column]]] : [])),
    }
  } catch {
    return defaults()
  }
}

export function useBrowseDisplay(account: () => string, grain: () => string) {
  const phone = useMediaQuery('(max-width: 599px)')
  // The single-site deployment already partitions localStorage by origin.
  const key = computed(() => `kufang.browse.display.${account()}.stock.${grain()}.${phone.value ? 'phone' : 'wide'}`)
  const display = ref(read(key.value))
  const layout = computed({
    get: () => display.value.layout ?? (phone.value ? 'list' : 'table'),
    set: (value: BrowseLayout) => { display.value.layout = value },
  })
  const widths = computed({
    get: () => display.value.widths,
    set: value => { display.value.widths = value },
  })
  watch(key, value => { display.value = read(value) }, { flush: 'sync' })
  watch(display, value => {
    try {
      localStorage.setItem(key.value, JSON.stringify(value))
    } catch {
      // Storage can be unavailable; display choices still work for this mount.
    }
  }, { deep: true, flush: 'sync' })
  return { display, layout, widths }
}
