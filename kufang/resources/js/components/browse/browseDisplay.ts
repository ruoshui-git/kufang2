import { useMediaQuery } from '@vueuse/core'
import { computed, ref, watch } from 'vue'
import { layoutOptions, type BrowseLayout, type ColumnKey } from './stockRegistry'

export type ColumnPreference<K extends string = ColumnKey> = { hidden: K[]; shown: K[]; order: K[] }
type DisplayPreference<K extends string> = {
  layout: BrowseLayout | null
  columns: Partial<Record<BrowseLayout, ColumnPreference<K>>>
  widths: Partial<Record<K, number>>
}

export const defaultColumns = <K extends string = ColumnKey>(): ColumnPreference<K> => ({ hidden: [], shown: [], order: [] })
const defaults = <K extends string>(): DisplayPreference<K> => ({ layout: null, columns: {}, widths: {} })

function read<K extends string>(key: string, keys: readonly K[]): DisplayPreference<K> {
  const allowed = new Set<string>(keys)
  const validColumns = (value: unknown): K[] => Array.isArray(value)
    ? [...new Set(value.filter((column): column is K => allowed.has(column)))] : []
  try {
    const raw = JSON.parse(localStorage.getItem(key) ?? 'null')
    if (!raw) return defaults<K>()
    return {
      layout: ['table', 'list', 'card'].includes(raw.layout) ? raw.layout : null,
      columns: Object.fromEntries(layoutOptions.map(({ value }) => {
        const pref = raw.columns?.[value]
        return [value, { hidden: validColumns(pref?.hidden), shown: validColumns(pref?.shown), order: validColumns(pref?.order) }]
      })),
      widths: Object.fromEntries(keys.flatMap(column => Number.isFinite(raw.widths?.[column]) ? [[column, raw.widths[column]]] : [])) as Partial<Record<K, number>>,
    }
  } catch {
    return defaults<K>()
  }
}

export function useBrowseDisplay<K extends string>(account: () => string, lens: string, grain: () => string, keys: readonly K[]) {
  const phone = useMediaQuery('(max-width: 599px)')
  // The single-site deployment already partitions localStorage by origin.
  const key = computed(() => `kufang.browse.display.${account()}.${lens}.${grain()}.${phone.value ? 'phone' : 'wide'}`)
  const display = ref(read(key.value, keys)) as import('vue').Ref<DisplayPreference<K>>
  const layout = computed({
    get: () => display.value.layout ?? (phone.value ? 'list' : 'table'),
    set: (value: BrowseLayout) => { display.value.layout = value },
  })
  const widths = computed({
    get: () => display.value.widths,
    set: value => { display.value.widths = value },
  })
  watch(key, value => { display.value = read(value, keys) }, { flush: 'sync' })
  watch(display, value => {
    try {
      localStorage.setItem(key.value, JSON.stringify(value))
    } catch {
      // Storage can be unavailable; display choices still work for this mount.
    }
  }, { deep: true, flush: 'sync' })
  return { display, layout, widths }
}
