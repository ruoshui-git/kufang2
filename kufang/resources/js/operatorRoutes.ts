export const destinations = {
  home: { label: '首页', href: '/dashboard' },
  stock: { label: '库存', href: '/browse/stock?profile=operator' },
  movements: { label: '货物流动', href: '/browse/movements' },
  loans: { label: '借用', href: '/browse/loans' },
  more: { label: '更多', href: '/more' },
} as const

export const stockLinks = [
  { label: '库存列表', to: destinations.stock.href, external: true },
  { label: '效期批次', to: '/browse/expiry', external: true },
  { label: '库位', to: '/browse/locations', external: true },
  { label: '损坏待处理', to: '/browse/damage', external: true },
]

export const moreLinks = {
  operations: { label: '作业', href: '/operations' },
  drafts: { label: '草稿单据', href: '/drafts' },
  approvals: { label: '审批', href: '/approvals' },
  counts: { label: '盘点记录', href: '/browse/counts' },
  savedViews: { label: '保存的视图', href: '/saved-views' },
  inbox: { label: '收件箱', href: '/inbox' },
  exports: { label: '导出任务', href: '/exports' },
  activities: { label: '活动', href: '/browse/activities' },
  reconciliation: { label: '对账', href: '/browse/reconciliation' },
  admin: { label: '管理', href: '/admin' },
  display: { label: '显示设置', href: '/operations#display-preferences' },
  notifications: { label: '通知设置', href: '/inbox#notification-settings' },
} as const

type Destination = keyof typeof destinations

const routeGroups: ReadonlyArray<{ destination: Destination; pattern: RegExp }> = [
  { destination: 'home', pattern: /^\/(?:dashboard\/?)?$/ },
  { destination: 'stock', pattern: /^\/(?:browse\/(?:stock|expiry|locations|damage)|holdings|damage|items|lots|units|places)(?:\/|$)/ },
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
