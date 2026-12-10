import { router } from '@inertiajs/vue3'
import { nextTick } from 'vue'
import type { SelectionAction, StageHandoff } from './components/browse/stageSelection'

let pending: StageHandoff | undefined

// An editor seed belongs to one Inertia visit. It is never serialized with the page.
router.on('before', () => { pending = undefined })

export function visitStageHandoff(handoff: StageHandoff) {
  if (handoff.kind === 'exact-entry') {
    router.visit(handoff.href)
    return
  }
  const seed: StageHandoff = {
    ...handoff,
    options: handoff.options.map(option => ({
      ...option,
      holdingKey: option.holdingKey ? { ...option.holdingKey } : null,
    })),
  }
  const clear = () => {
    if (pending === seed) pending = undefined
  }
  router.visit(seed.href, {
    onStart: () => { pending = seed },
    onCancel: clear,
    onFinish: () => { void nextTick(clear) },
  })
}

export function takeStageHandoff(href: string, action: SelectionAction): StageHandoff | null {
  if (pending?.href !== href || pending.action !== action) return null
  const seed = pending
  pending = undefined
  return seed
}
