import tailwindcss from '@tailwindcss/vite'
import vue from '@vitejs/plugin-vue'
import { configDefaults, defineConfig } from 'vitest/config'

export default defineConfig({
  base: '',
  plugins: [vue(), tailwindcss()],
  build: {
    outDir: '../../dist',
    emptyOutDir: true,
    manifest: 'manifest.json',
    assetsInlineLimit: 0,
    rollupOptions: { input: 'src/main.ts' },
  },
  // e2e/ holds the browser test, which Playwright runs, not Vitest.
  test: { environment: 'jsdom', exclude: [...configDefaults.exclude, 'e2e/**'] },
})
