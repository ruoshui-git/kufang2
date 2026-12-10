export function numericColumn(id: string, header: string) {
  const cell = 'table-cell-numeric whitespace-nowrap'
  return { id, header, meta: { class: { th: cell, td: cell } } }
}
