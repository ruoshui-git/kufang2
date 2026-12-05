import ui from '@nuxt/ui/vite'
import vue from '@vitejs/plugin-vue'
import laravel from 'laravel-vite-plugin'
import { defineConfig } from 'vite'

export default defineConfig({
  plugins: [
    laravel({ input: ['resources/js/app.ts'], refresh: true }),
    vue({ template: { transformAssetUrls: { base: null, includeAbsolute: false } } }),
    ui({ router: 'inertia' }),
  ],
  server: { host: '127.0.0.1', port: Number(process.env.KUFANG_VITE_PORT ?? 8341), strictPort: true },
})
