import { expect, it } from 'vitest'
import styles from './styles.css?raw'

// Fails without: one rule for every modal dialog; before it, behind thirteen of the fifteen the page scrolled.
it('holds the page behind every modal dialog and names no dialog', () => {
  expect(styles).toMatch(/html:has\(dialog:modal\)\s*\{\s*overflow:\s*hidden;\s*\}/)
  expect(styles).not.toMatch(/:has\(\.[\w-]+:modal\)/)
})
