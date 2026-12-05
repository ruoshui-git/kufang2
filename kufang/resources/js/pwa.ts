export function installPwa() {
  const manifest = document.createElement('link')
  manifest.rel = 'manifest'
  manifest.href = '/manifest.webmanifest'
  document.head.append(manifest)

  const color = document.createElement('meta')
  color.name = 'theme-color'
  color.content = '#126154'
  document.head.append(color)

  const icon = document.createElement('link')
  icon.rel = 'apple-touch-icon'
  icon.href = '/icons/kufang-192.png'
  document.head.append(icon)

  if ('serviceWorker' in navigator && import.meta.env.PROD) {
    void navigator.serviceWorker.register('/sw.js').catch(() => {
      // The web application remains available when the browser disables workers.
    })
  }
}
