import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vite'

export default defineConfig({
  base: '/build/',
  plugins: [vue()],
  build: {
    cssCodeSplit: false,
    lib: {
      entry: 'src/main.ts',
      formats: ['es'],
      fileName: () => 'p3b.js',
      cssFileName: 'p3b',
    },
  },
})
