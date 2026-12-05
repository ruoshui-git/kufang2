import type { Category, PlaceKind, PlaceSummary } from './wire'

export const adminSections = {
  catalog: { label: '物品目录', href: '/admin/catalog' },
  places: { label: '库位管理', href: '/admin/places' },
  people: { label: '人员管理', href: '/admin/people' },
  activities: { label: '活动管理', href: '/admin/activities' },
  access: { label: '账号和权限', href: '/admin/access' },
} as const

export const kinds: Record<PlaceKind, string> = { temple: '寺院', area: '区域', room: '库房', shelf: '货架' }
export const roles = { recorder: '录入人', handler: '经手人', witness: '见证人' } as const

export function placeName(place?: Pick<PlaceSummary, 'label' | 'codePath'> | null) {
  return place ? `${place.label} · ${place.codePath}` : '库位不可选'
}

export function categoryName(category: Category, categories: Category[]): string {
  const parent = categories.find(candidate => candidate.id === category.parentId)
  return parent ? `${categoryName(parent, categories)} / ${category.label}` : category.label
}

export function textList(value: string) {
  return value.split(/\r?\n/).filter(line => line !== '')
}

export function queryPath(path: string, params: Record<string, string | boolean | null | undefined>) {
  const query = new URLSearchParams()
  for (const [key, value] of Object.entries(params)) {
    if (value !== null && value !== undefined && value !== '') query.set(key, String(value))
  }
  return query.size ? `${path}?${query}` : path
}
