// Focus the dialog itself on entry so the keyboard stays inside without opening a phone keyboard.
export const focusOverlayOnOpen = {
  onOpenAutoFocus(event: Event) {
    if (!(event.target instanceof HTMLElement)) return
    event.preventDefault()
    event.target.focus({ preventScroll: true })
  },
}
