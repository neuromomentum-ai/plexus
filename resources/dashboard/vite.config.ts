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
  // A stylesheet a test imports as text (?raw) is given whole; Vitest empties every other CSS import.
  test: { environment: 'jsdom', exclude: [...configDefaults.exclude, 'e2e/**'], css: { include: /\.css\?raw$/ } },
})
