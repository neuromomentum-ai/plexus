import { expect, type Locator, type Page } from '@playwright/test'
import { chooseShown } from './canvas'
import { panelGroupOf, panelOf, regionOf } from './page'

// The flow a mail starts and the mail its trigger kept, as mailed() of workbench/database/seeders/DemoSeeder.php stores them.
export const MAIL_FLOW = '/plexus/flows/support-mail'

export const BY_A_MAIL = 'by a mail'

export const KEPT_MAIL = {
  from: 'anna@example.com',
  to: 'support@example.com',
  subject: 'Invoice 1042 is wrong',
  text: 'Hello, invoice 1042 lists two chairs, but we ordered and were sent only one. The delivery note of 9 December says one chair too. Please send us a corrected invoice for one chair, so that we can pay it before the end of the month. Our order number is 7315, and the invoice should name the same delivery address as before. Thank you for looking into it.',
}

/** The box of the flow's page that says how it is started. */
export const mailBoxOf = (page: Page) => regionOf(page, `How this flow is started: ${BY_A_MAIL}`)

/** Fills `form` from the firing the page offers; each of a mail's four fields then holds what the kept mail does. */
export async function filledFromTheMail(page: Page, form: Locator): Promise<void> {
  await page.getByRole('combobox', { name: 'Fill it from a firing', exact: true }).selectOption({ index: 1 })
  for (const [name, value] of Object.entries(KEPT_MAIL)) {
    await expect(form.getByRole('textbox', { name: new RegExp(`^${name}\\b`) })).toHaveValue(value)
  }
}

/** The canvas of the flow's version with its mail trigger chosen, from the list a narrow window opens or from the drawing: its form, or what is stored for one who may only read. */
export async function openMailTrigger(page: Page): Promise<void> {
  await page.goto(`${MAIL_FLOW}/versions/1`)
  await chooseShown(page, 'start', 'Mail trigger')
  await expect(panelGroupOf(page, 'Conditions').or(panelOf(page).getByRole('heading', { name: 'Settings, as stored', level: 3 }))).toBeVisible()
}
