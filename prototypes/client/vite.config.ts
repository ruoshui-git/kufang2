import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vite'

export default defineConfig({
  base: '/build/',
  plugins: [vue()],
  build: {
    cssCodeSplit: false,
    rolldownOptions: {
      input: 'src/main.ts',
      output: {
        entryFileNames: 'p3b.js',
        assetFileNames: 'p3b[extname]',
      },
    },
  },
})
