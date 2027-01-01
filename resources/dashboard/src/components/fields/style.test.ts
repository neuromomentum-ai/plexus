import { describe, expect, it } from 'vitest'
import { errorClass, fieldHelpClass } from './style'

const sources = import.meta.glob<string>(['../../**/*.vue', '../../**/*.ts', '!../../**/*.test.ts'], {
  query: '?raw',
  import: 'default',
  eager: true,
})

/** The help's colour as a class, and not the end of an id such as `name-text-help` or `idOf('text-help')`. */
const HELP_COLOUR = /(?<!idOf\(')(?<![\w-])text-help(?![\w-])/

describe('the class of a field\'s help', () => {
  // Fails without: the help's colour written once, in fieldHelpClass, and read from there by every form.
  it('writes the colour of a field\'s help in one place', () => {
    const holders = Object.entries(sources)
      .filter(([, source]) => HELP_COLOUR.test(source))
      .map(([path]) => new URL(path, 'file:///src/components/fields/').pathname.replace('/src/', ''))

    expect(holders).toEqual(['components/fields/style.ts'])
    expect(fieldHelpClass.split(' ')).toEqual(expect.arrayContaining(['text-[14px]', 'leading-5', 'text-help']))
    expect(errorClass.split(' ')).toEqual(expect.arrayContaining(['text-[14px]', 'leading-5', 'text-fail-ink']))
  })
})
