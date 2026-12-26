import { describe, expect, it } from 'vitest'

const sources = import.meta.glob<string>(['./**/*.vue', './**/*.ts', '!./**/*.test.ts'], {
  query: '?raw',
  import: 'default',
  eager: true,
})

const named = (path: string): string => path.replace(/^\.\//, '')

describe('no JSON box is left outside the node form', () => {
  // Fails without: a page that imports JsonField again, so a person types JSON where a form should ask.
  it('has JsonField imported by the node form alone', () => {
    const importers = Object.entries(sources)
      .filter(([, source]) => /JsonField\.vue['"]/.test(source))
      .map(([path]) => named(path))

    expect(importers).toEqual(['components/NodeForm.vue'])
  })

  // Fails without: what a called run is given drawn by its own fields, so it falls to the JSON box of the settings no form knows.
  it('has the node form draw what a called run is given by its fields', () => {
    const form = sources['./components/NodeForm.vue']!

    expect(form).toMatch(/<GivenField\s+v-else-if="field\.kind === 'given'"/)
  })

  // Fails without: a case or settings page that reads a typed text as JSON.
  it('has no page of cases or settings parse a typed text as JSON', () => {
    const pages = Object.entries(sources).filter(([path]) => {
      const name = named(path)

      return (
        name.startsWith('cases/') ||
        name === 'pages/CaseForm.vue' ||
        name === 'pages/CaseSetForm.vue' ||
        name === 'pages/Settings.vue' ||
        name.startsWith('settings/') ||
        name === 'components/AddressRows.vue' ||
        name === 'components/SettingValue.vue' ||
        name.startsWith('components/Settings') ||
        name === 'components/CaseFields.vue'
      )
    })

    expect(pages.length).toBeGreaterThan(5)
    const parsing = pages.filter(
      ([, source]) => /JSON\.parse\((?!JSON\.stringify\()/.test(source) || source.includes('parseJson('),
    )

    expect(parsing.map(([path]) => named(path))).toEqual([])
  })
})
