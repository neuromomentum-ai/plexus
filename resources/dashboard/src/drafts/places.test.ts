import { expect, it } from 'vitest'

const sources = import.meta.glob<string>(['../**/*.vue', '../**/*.ts', '!../**/*.test.ts', '!./**'], { query: '?raw', import: 'default', eager: true })

// Fails without: the token shown once, or a dialog that asks nothing before it closes, begins keeping what is typed in it.
it('has the canvas and the eight forms alone keep their edits', () => {
  const keeping = Object.entries(sources)
    .filter(([, source]) => /import\s*\{[^}]*\buseKept(Form)?\b[^}]*\}\s*from\s*'[./]*\/drafts\//.test(source))
    .map(([path]) => path.replace(/^\.\.\//, ''))
    .sort()

  expect(keeping).toEqual([
    'components/ScheduleForm.vue',
    'pages/Canvas.vue',
    'pages/CaseForm.vue',
    'pages/CaseSetForm.vue',
    'pages/FencesForm.vue',
    'pages/KnowledgeBaseForm.vue',
    'pages/KnowledgeDocumentForm.vue',
    'pages/Settings.vue',
    'pages/SkillForm.vue',
  ])
})
