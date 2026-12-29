import js from '@eslint/js'
import vue from 'eslint-plugin-vue'
import { defineConfig } from 'eslint/config'
import tseslint from 'typescript-eslint'

/** The tests and the helpers that tests alone import. */
const TESTS = ['src/**/*.test.ts', 'src/**/testing.ts', 'src/**/fixture.ts']

export default defineConfig(
  {
    files: ['src/**/*.{ts,vue}'],
    extends: [js.configs.recommended, tseslint.configs.recommended, vue.configs['flat/essential']],
    rules: {
      'no-undef': 'off',
      'vue/multi-word-component-names': 'off',
      '@typescript-eslint/no-unused-vars': [
        'error',
        { argsIgnorePattern: '^_', varsIgnorePattern: '^_', ignoreRestSiblings: true },
      ],
    },
  },
  {
    files: ['src/**/*.vue'],
    languageOptions: { parserOptions: { parser: tseslint.parser } },
    // What typescript-eslint changes of ESLint's own rules for `.ts`, for a script in TypeScript here too.
    rules: tseslint.configs.eslintRecommended.rules,
  },
  {
    files: TESTS,
    rules: { 'vue/one-component-per-file': 'off' },
  },
  // Sizes are warnings, so that the faults alone are errors.
  {
    files: ['src/**/*.{ts,vue}'],
    ignores: TESTS,
    rules: {
      complexity: ['warn', 15],
      'max-lines-per-function': ['warn', { max: 50, skipBlankLines: true, skipComments: true }],
      'max-lines': ['warn', { max: 500, skipBlankLines: true, skipComments: true }],
      'max-depth': ['warn', 4],
      'max-params': ['warn', 5],
    },
  },
)
