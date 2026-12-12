export const periodLabels = {
  'trailing-7': '近 7 日',
  'trailing-30': '近 30 日',
  'current-quarter': '本季度',
  'previous-quarter': '上季度',
  'current-month': '本月',
  manual: '手动',
}

export type NamedPeriodPreset = keyof typeof periodLabels
type CalendarQuarter = `${string}-Q${number}`
export type PeriodPreset = NamedPeriodPreset | CalendarQuarter

export function namedPeriodPresets(dashboard = false) {
  return (Object.keys(periodLabels) as NamedPeriodPreset[])
    .filter((key): key is Exclude<NamedPeriodPreset, 'manual'> => key !== 'manual' && (key !== 'current-month' || dashboard))
}

export function parseCalendarQuarter(key: string | null) {
  const match = /^(\d{4})-Q([1-4])$/.exec(key ?? '')
  if (match && match[1] !== '0000') return { year: Number(match[1]), quarter: Number(match[2]) }
}

export function calendarQuarterKey(year: number, quarter: number): CalendarQuarter {
  return `${String(year).padStart(4, '0')}-Q${quarter}`
}

export function quarterForMonth(month: number) {
  return Math.floor((month - 1) / 3) + 1
}

export function resolvePeriod(key: Exclude<PeriodPreset, 'manual'>, today: string) {
  if (key === 'current-month') return { from: `${today.slice(0, 7)}-01`, through: today }
  if (key === 'trailing-7' || key === 'trailing-30') {
    // The input is already a New York civil date. Do calendar arithmetic in UTC
    // so the browser's timezone and daylight-saving transitions do not shift it.
    const start = new Date(`${today}T00:00:00Z`)
    start.setUTCDate(start.getUTCDate() - (key === 'trailing-7' ? 6 : 29))
    return { from: start.toISOString().slice(0, 10), through: today }
  }

  const year = Number(today.slice(0, 4))
  const quarter = quarterForMonth(Number(today.slice(5, 7)))
  const selected = parseCalendarQuarter(key) ?? { year, quarter: key === 'previous-quarter' ? quarter - 1 : quarter }
  const startMonth = (selected.quarter - 1) * 3
  const date = new Date(0)
  date.setUTCFullYear(selected.year, startMonth, 1)
  const from = date.toISOString().slice(0, 10)
  date.setUTCMonth(date.getUTCMonth() + 3, 0)
  const quarterEnd = date.toISOString().slice(0, 10)
  return { from, through: quarterEnd < today ? quarterEnd : today }
}

export function presetForBounds(from: string, through: string, today: string, dashboard = false): PeriodPreset {
  if (!from || !through) return 'manual'
  const matches = (key: Exclude<PeriodPreset, 'manual'>) => {
    const bounds = resolvePeriod(key, today)
    return bounds.from === from && bounds.through === through
  }
  const named = namedPeriodPresets(dashboard).find(matches)
  if (named) return named
  const year = Number(from.slice(0, 4))
  const quarter = quarterForMonth(Number(from.slice(5, 7)))
  const key = calendarQuarterKey(year, quarter)
  return from <= through && parseCalendarQuarter(key) && matches(key) ? key : 'manual'
}

function storageKey(account: string, lens: string) {
  return `kufang.period-preset.${account}.${lens}`
}

export function readPeriodPreset(account: string, lens: string): PeriodPreset | null {
  try {
    const key = localStorage.getItem(storageKey(account, lens))
    if (key && (Object.hasOwn(periodLabels, key) || parseCalendarQuarter(key))) return key as PeriodPreset
  } catch {
    // The filters still work in browsers that block local storage.
  }
  return null
}

export function defaultPeriod(search: URLSearchParams, account: string, lens: string, today: string) {
  if (search.has('from') || search.has('through') || search.has('asOf') || search.has('asOfDay')) return
  const key = readPeriodPreset(account, lens)
  if (!key || key === 'manual' || (key === 'current-month' && lens !== 'dashboard')) return
  const bounds = resolvePeriod(key, today)
  if (bounds.from <= bounds.through) return bounds
}

export function savePeriodPreset(account: string, lens: string, key: PeriodPreset | null) {
  if (!key) return
  try {
    localStorage.setItem(storageKey(account, lens), key)
  } catch {
    // Applying an absolute date range does not require local storage.
  }
}
