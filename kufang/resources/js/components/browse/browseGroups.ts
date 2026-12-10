import type { OperatorResult, OperatorRow, PrefixGroup } from './stockRegistry'
import { identity } from './stockQuery'

export type BrowseEntry =
  | { id: string; row: OperatorRow; group?: never }
  | { id: string; group: PrefixGroup; row?: never }

export function browseEntries(data: OperatorResult, collapsed: Set<string>): BrowseEntry[] {
  const groups = new Map(data.operator.prefixGroups.map(group => [identity(group.key), group]))
  const emitted = new Set<string>()
  const entries: BrowseEntry[] = []

  for (const row of data.rows) {
    const leaf = row.groupKey ? groups.get(identity(row.groupKey)) : undefined
    const parent = leaf?.parentKey ? groups.get(identity(leaf.parentKey)) : undefined
    let visible = true
    for (const group of [parent, leaf]) {
      if (!group) continue
      const key = identity(group.key)
      if (!emitted.has(key)) {
        entries.push({ id: `group:${key}`, group })
        emitted.add(key)
      }
      if (collapsed.has(key)) {
        visible = false
        break
      }
    }
    if (visible) entries.push({ id: `row:${identity(row.id)}`, row })
  }
  return entries
}
