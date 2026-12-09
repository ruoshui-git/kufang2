import { fileURLToPath } from 'node:url'
import ui from '@nuxt/ui/vite'
import vue from '@vitejs/plugin-vue'
import laravel from 'laravel-vite-plugin'
import { defineConfig, normalizePath } from 'vite'

const nuxtPalettePlugin = normalizePath(fileURLToPath(import.meta.resolve('@nuxt/ui/runtime/plugins/colors.js')))

export default defineConfig({
  plugins: [
    laravel({ input: ['resources/js/app.ts'], refresh: true }),
    vue({ template: { transformAssetUrls: { base: null, includeAbsolute: false } } }),
    ui({
      router: 'inertia',
      colorMode: false,
      icon: {
        mode: 'svg',
        clientBundle: { scan: { globInclude: ['resources/js/**/*.{vue,ts}'] }, sizeLimitKb: 64 },
      },
    }),
    {
      // Nuxt UI 4.13's standalone Vue plugin always registers its inline palette.
      // Keep the palette in resources/css/nuxt-palette.css for the enforced CSP.
      name: 'kufang:static-nuxt-palette',
      load(id) {
        if (id === nuxtPalettePlugin) return 'export default { install() {} }'
      },
    },
  ],
  server: { host: '127.0.0.1', port: Number(process.env.KUFANG_VITE_PORT ?? 8341), strictPort: true },
})
