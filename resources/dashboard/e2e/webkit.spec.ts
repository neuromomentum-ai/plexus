import { expect, test } from '@playwright/test'

// What only Safari's engine shows (run-live.spec.ts starts it for a test of its own). It writes nothing.

test.use({ browserName: 'webkit' })

// Fails without: the box given the focus a frame after its table or its rows are hidden. At once, WebKit's next Tab goes on from the hidden link, past the list.
test('a window widened over the width leaves the next Tab in the list', async ({ page }) => {
  await page.setViewportSize({ width: 639, height: 900 })
  await page.goto('/plexus/flows/cased/cases')
  const box = page.getByRole('group', { name: /^\d+ cases$/ })
  await box.getByRole('link', { name: 'answering-2', exact: true }).focus()

  await page.setViewportSize({ width: 640, height: 900 })
  await expect(box).toBeFocused()
  await page.keyboard.press('Tab')
  await expect(box.getByRole('link').first()).toBeFocused()
})
