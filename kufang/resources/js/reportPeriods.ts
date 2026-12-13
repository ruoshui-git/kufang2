import { CalendarDate, parseDate } from '@internationalized/date'
import type { ReportQuery } from './reportBrowse'

export const periodLabels = {
  all: '全部时间',
  today: '今日',
  this_week: '本周',
  this_month: '本月',
  this_quarter: '本季度',
  last_quarter: '上季度',
  this_year: '本年',
  last_year: '去年',
  q1: '第1季度',
  q2: '第2季度',
  q3: '第3季度',
  q4: '第4季度',
  last_7_days: '近7天',
  last_30_days: '近30天',
  last_90_days: '近90天',
  last_365_days: '近365天',
}

export type NamedPeriod = keyof typeof periodLabels
export type DateRange =
  | { kind: 'preset'; preset: NamedPeriod }
  | { kind: 'rolling'; days: number }
  | { kind: 'fixed'; from: string; through: string }

export type PeriodChoice = DateRange | { kind: 'quarter'; year: number; quarter: number } | { kind: 'manual' }
export type PeriodBounds = { from: string | null; through: string | null }
export type PeriodMode = 'default' | 'explicit' | null

export const namedPeriods = Object.keys(periodLabels) as NamedPeriod[]

export function quarterForMonth(month: number) {
  return Math.floor((month - 1) / 3) + 1
}

function quarterOf(year: number, quarter: number, through?: string): PeriodBounds {
  const first = new CalendarDate(year, 3 * quarter - 2, 1)
  return { from: first.toString(), through: through ?? first.add({ months: 2 }).set({ day: 31 }).toString() }
}

export function resolvePeriod(choice: Exclude<PeriodChoice, { kind: 'manual' }>, today: string): PeriodBounds {
  if (choice.kind === 'fixed') return { from: choice.from, through: choice.through }
  const day = parseDate(today)
  const trailing = (days: number) => ({ from: day.subtract({ days: days - 1 }).toString(), through: today })
  const quarter = quarterForMonth(day.month)
  if (choice.kind === 'rolling') return trailing(choice.days)
  if (choice.kind === 'quarter') {
    return quarterOf(choice.year, choice.quarter, choice.year === day.year && choice.quarter === quarter ? today : undefined)
  }
  switch (choice.preset) {
    case 'all': return { from: null, through: null }
    case 'today': return trailing(1)
    case 'this_week': return trailing((day.toDate('UTC').getUTCDay() + 6) % 7 + 1)
    case 'this_month': return { from: day.set({ day: 1 }).toString(), through: today }
    case 'this_quarter': return quarterOf(day.year, quarter, today)
    case 'last_quarter': return day.year === 1 && quarter === 1 ? { from: '0001-01-01', through: '0001-01-01' } :
      quarterOf(quarter === 1 ? day.year - 1 : day.year, quarter === 1 ? 4 : quarter - 1)
    case 'this_year': return { from: day.set({ month: 1, day: 1 }).toString(), through: today }
    case 'last_year': return { from: new CalendarDate(Math.max(1, day.year - 1), 1, 1).toString(),
      through: new CalendarDate(Math.max(1, day.year - 1), 12, 31).toString() }
    case 'q1': case 'q2': case 'q3': case 'q4': return quarterOf(day.year, Number(choice.preset[1]))
    case 'last_7_days': return trailing(7)
    case 'last_30_days': return trailing(30)
    case 'last_90_days': return trailing(90)
    case 'last_365_days': return trailing(365)
  }
}

export function periodLabel(choice: PeriodChoice) {
  switch (choice.kind) {
    case 'preset': return periodLabels[choice.preset]
    case 'rolling': return choice.days ? `近${choice.days}天` : '近 N 天'
    case 'fixed': return '固定日期'
    case 'quarter': return `${choice.year} 年第 ${choice.quarter} 季度`
    case 'manual': return '手动'
  }
}

export function periodBounds(query: ReportQuery): PeriodBounds {
  return { from: typeof query.from === 'string' ? query.from : null, through: typeof query.through === 'string' ? query.through : null }
}

function sameBounds(a: PeriodBounds, b: PeriodBounds) {
  return a.from === b.from && a.through === b.through
}

export function periodForBounds(query: ReportQuery, today: string): PeriodChoice {
  const bounds = periodBounds(query)
  if (!bounds.from || !bounds.through) return { kind: 'manual' }
  const named = namedPeriods.find(preset => sameBounds(bounds, resolvePeriod({ kind: 'preset', preset }, today)))
  if (named) return { kind: 'preset', preset: named }
  const date = parseDate(bounds.from)
  const quarter = { kind: 'quarter', year: date.year, quarter: quarterForMonth(date.month) } as const
  return sameBounds(bounds, resolvePeriod(quarter, today)) ? quarter : { kind: 'manual' }
}

export function periodSummary(query: ReportQuery, choice: PeriodChoice | null, inherited = false) {
  const { from, through } = periodBounds(query)
  const bounds = [from, through].filter(Boolean).join(' 至 ')
  return [inherited ? '默认日期范围' : null, choice ? periodLabel(choice) : null, bounds].filter(Boolean).join(' · ')
}

export function withinDateLimit(from: string, through: string) {
  try {
    return parseDate(from).add({ days: 365 }).compare(parseDate(through)) >= 0
  } catch {
    return false
  }
}

function selectionKey(account: string, lens: string) {
  return `kufang.period-selection.${account}.${lens}`
}

// A per-tab label for an explicit choice. The URL and server own the actual bounds.
export function readPeriodChoice(account: string, lens: string, query: ReportQuery): PeriodChoice | null {
  try {
    const stored = sessionStorage.getItem(selectionKey(account, lens))
    if (!stored) return null
    const { choice, bounds } = JSON.parse(stored) as { choice: PeriodChoice; bounds: PeriodBounds }
    if (sameBounds(bounds, periodBounds(query))) return choice
  } catch {
    // Absolute bounds still work when the browser blocks storage.
  }
  return null
}

export function savePeriodChoice(account: string, lens: string, query: ReportQuery, choice: PeriodChoice | null) {
  try {
    const key = selectionKey(account, lens)
    if (choice) sessionStorage.setItem(key, JSON.stringify({ choice, bounds: periodBounds(query) }))
    else sessionStorage.removeItem(key)
  } catch {
    // The saved URL still carries the explicit bounds.
  }
}
