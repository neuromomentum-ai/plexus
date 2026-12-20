import { test } from '@playwright/test'
import { testsOfBothEngines } from './values-both'

// A text with values in Safari's engine: the tests values.spec.ts runs in chromium that are written once, in
// values-both.ts, for both. It saves nothing.

test.use({ browserName: 'webkit' })

testsOfBothEngines()
