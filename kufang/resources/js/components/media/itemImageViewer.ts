import { inject, type InjectionKey } from 'vue'

export type ItemImageTarget = {
  itemId: string
  attachmentId: string
  placeId: string | null
}
export type Cover = ItemImageTarget & { state: 'ready' | 'pending' | 'failed'; url: string | null }

export const itemImageViewerKey: InjectionKey<{
  open: (target: ItemImageTarget, name: string, event: MouseEvent) => void
  close: () => void
}> = Symbol('itemImageViewer')

export function useItemImageViewer() {
  const viewer = inject(itemImageViewerKey)
  if (!viewer) throw new Error('Missing item image viewer')
  return viewer
}
