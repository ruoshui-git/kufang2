export const destinations = {
  home: { label: '首页', href: '/dashboard', icon: 'i-lucide-panel-top' },
  stock: { label: '库存', href: '/browse/stock?profile=operator', icon: 'i-lucide-package' },
  movements: { label: '货物流动', href: '/browse/movements?profile=operator', icon: 'i-lucide-arrow-right-left' },
  loans: { label: '借用', href: '/browse/loans?profile=operator', icon: 'i-lucide-redo-2' },
  more: { label: '更多', href: '/more', icon: 'i-lucide-ellipsis' },
} as const

export const warehouse = { label: '库房', href: '/warehouse', icon: 'i-lucide-warehouse' } as const

export const stockLinks = [
  { label: '库存列表', shortLabel: '库存', to: destinations.stock.href, icon: 'i-lucide-package', external: true },
  { label: '效期批次', shortLabel: '效期', to: '/browse/expiry?profile=operator', icon: 'i-lucide-calendar-clock', external: true },
  { label: '库位', shortLabel: '库位', to: '/browse/locations?profile=operator', icon: 'i-lucide-warehouse', external: true },
  { label: '损坏待处理', shortLabel: '损坏', to: '/browse/damage?profile=operator', icon: 'i-lucide-package-x', external: true },
  { label: warehouse.label, shortLabel: warehouse.label, to: warehouse.href, icon: warehouse.icon, external: true },
]

export const moreLinks = {
  operations: { label: '作业', href: '/operations' },
  drafts: { label: '草稿单据', href: '/drafts' },
  approvals: { label: '审批', href: '/approvals' },
  counts: { label: '盘点记录', href: '/browse/counts?profile=operator' },
  savedViews: { label: '保存的视图', href: '/saved-views' },
  inbox: { label: '收件箱', href: '/inbox' },
  exports: { label: '导出任务', href: '/exports' },
  activities: { label: '活动', href: '/browse/activities?profile=operator' },
  reconciliation: { label: '对账', href: '/browse/reconciliation?profile=operator' },
  admin: { label: '管理', href: '/admin' },
  settings: { label: '设置', href: '/settings' },
  notifications: { label: '通知设置', href: '/inbox#notification-settings' },
} as const

type Destination = keyof typeof destinations

const routeGroups: ReadonlyArray<{ destination: Destination; pattern: RegExp }> = [
  { destination: 'home', pattern: /^\/(?:dashboard(?:\/lists)?\/?)?$/ },
  { destination: 'stock', pattern: /^\/(?:browse\/(?:stock|expiry|locations|damage)|holdings|damage|items|lots|units|places|warehouse|admin\/places\/rooms)(?:\/|$)/ },
  { destination: 'movements', pattern: /^\/(?:browse\/movements|events|movements)(?:\/|$)/ },
  { destination: 'loans', pattern: /^\/(?:browse\/loans|loans|settlements)(?:\/|$)/ },
]

const editorRoute = /^\/(?:movements\/new\/[^/]+|counts\/new|loans\/new|settlements\/new|loans\/[^/]+\/settle|events\/[^/]+\/correct)\/?$/

export function routePathname(url: string) {
  return url.split(/[?#]/, 1)[0] ?? '/'
}

export function routeContext(url: string) {
  const pathname = routePathname(url)
  const destination = routeGroups.find(group => group.pattern.test(pathname))?.destination ?? 'more'

  return { pathname, destination, editor: editorRoute.test(pathname) }
}
