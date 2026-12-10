import { strictEqual } from 'node:assert'
import { test } from 'node:test'
import { siteCutoffTime } from '../../resources/js/locale.ts'

for (const [instant, offset] of [['05:30', '-04:00'], ['06:30', '-05:00']]) {
  test(`M7IR4-04 formats the repeated New York hour at UTC${offset}`, () => {
    strictEqual(siteCutoffTime(`2026-11-01T${instant}:00Z`), `2026-11-01 01:30 UTC${offset}（纽约时间）`)
  })
}

test('M7IR4-04 omits the offset for an ordinary New York time', () => {
  strictEqual(siteCutoffTime('2026-11-01T07:30:17Z'), '2026-11-01 02:30:17（纽约时间）')
})
