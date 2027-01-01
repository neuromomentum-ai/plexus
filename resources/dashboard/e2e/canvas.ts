import AxeBuilder from '@axe-core/playwright'
import { expect, type Locator, type Page } from '@playwright/test'
import { openGroup, panelOf } from './page'

// The canvas editor: the locators of its graph, cards, menus, bars and panels, and the steps that choose, add, undo and check.

export const graphOf = (page: Page) => page.getByRole('region', { name: 'The graph' })
export const saidOf = (page: Page) => graphOf(page).getByRole('status', { name: 'Edits', exact: true })
export const stateOf = (page: Page) => graphOf(page).getByRole('status', { name: "The graph's state", exact: true })
export const barOf = (page: Page) => page.getByRole('toolbar', { name: 'Edit the drawing' })
export const barButton = (page: Page, name: string) => barOf(page).getByRole('button', { name, exact: true })

/** The panel for several: the aside the page draws while two or more nodes are chosen. */
export const severalOf = (page: Page) => page.getByRole('complementary', { name: 'Chosen nodes', exact: true })
export const idField = (page: Page) => panelOf(page).getByLabel('Id', { exact: true })
export const cards = (page: Page) => page.locator('.vue-flow__node[role="option"]')
export const cardOf = (page: Page, id: string) => page.locator(`.vue-flow__node[data-id="${id}"]`)
/** Every node of the drawing, as Vue Flow draws it: those that are not options of the list too. */
export const nodesOf = (page: Page) => page.locator('.vue-flow__node')
export const listboxOf = (page: Page) => page.getByRole('listbox', { name: 'The drawing' })
export const menuOf = (page: Page, name: string) => page.getByRole('menu', { name, exact: true })
export const anyMenu = (page: Page) => page.getByRole('menu')
export const itemOf = (page: Page, menu: string, words: string) => menuOf(page, menu).getByRole('menuitem', { name: words, exact: true })

/** The ⋯ of a row of the list, which opens its node's menu. */
export const dotsOf = (page: Page, id: string) => page.getByRole('button', { name: `Actions for ${id}`, exact: true })

/**
 * The check has answered the last edit, or none was made: its line says something, and not "Checking…". An edit and
 * "Checking…" are one step (graph/check.ts), so once the page has said the edit, this waits for the answer, which can
 * move the drawing.
 */
export async function checkAnswered(page: Page): Promise<void> {
  await expect(stateOf(page)).toHaveText(/\S/)
  await expect(stateOf(page)).not.toHaveText(/Checking/)
}

/**
 * Axe's check that each name starts with the words its control shows (WCAG 2.5.3), run on its own: it is experimental,
 * and off in `scan`.
 */
export async function scanNames(page: Page): Promise<void> {
  const found = await new AxeBuilder({ page }).withRules(['label-content-name-mismatch']).analyze()

  expect(found.violations.map((violation) => violation.nodes.map((node) => node.target.join(' ')).join(', '))).toEqual([])
  expect(found.passes.map((pass) => pass.id), 'the check ran on a control named by aria-label').toContain('label-content-name-mismatch')
}

/** A click on the card's id text, with the modifiers given. */
export async function clickCard(page: Page, id: string, modifiers: ('Shift' | 'Control')[] = []): Promise<void> {
  await cardOf(page, id).getByText(id, { exact: true }).click({ modifiers })
}

export async function rightClick(page: Page, id: string): Promise<void> {
  await cardOf(page, id).getByText(id, { exact: true }).click({ button: 'right' })
}

/** Chooses route, declined and answered by a click and two Shift-clicks. */
export async function chooseThree(page: Page): Promise<void> {
  await clickCard(page, 'route')
  await clickCard(page, 'declined', ['Shift'])
  await clickCard(page, 'answered', ['Shift'])
  await expect(saidOf(page)).toHaveText('3 nodes chosen')
}

export const undoOf = (page: Page) => barOf(page).getByRole('button', { name: 'Undo', exact: true })
export const redoOf = (page: Page) => barOf(page).getByRole('button', { name: 'Redo', exact: true })

/** The list's row of a node: by its `data-row`, since the panel for several has a line button of the same name. */
export const rowOf = (page: Page, id: string) => page.locator(`button[data-row="${id}"]`)

/** The ids of the options chosen on the drawing, in the drawing's order. */
export const chosenOptions = (page: Page) => listboxOf(page).locator('[aria-selected="true"]').evaluateAll((all) => all.map((one) => one.getAttribute('data-id')!).sort())

/** The listbox names the card as its active option: its `aria-activedescendant` is the id the card's wrapper has. */
export async function activeIs(page: Page, id: string): Promise<void> {
  const want = await cardOf(page, id).getAttribute('id')

  expect(want, `the card ${id} has an id`).toBeTruthy()
  await expect(listboxOf(page)).toHaveAttribute('aria-activedescendant', want!)
}

export const leadsTo = (page: Page, port: string) => panelOf(page).getByLabel(`${port} leads to`, { exact: true })

/** The drawing drawn: its first card, or the button that stands for it where it is a list, and the status line of the edits. */
export async function drawn(page: Page): Promise<void> {
  await expect(cards(page).first().or(page.getByRole('button', { name: /^start /, exact: false }))).toBeVisible()
  await expect(saidOf(page)).toBeVisible()
}

/** `drawn`, and the list of node types holding its types: until the registry has come, one who may edit is read as one who may only arrange. */
export async function drawnAndKnown(page: Page): Promise<void> {
  await drawn(page)
  await expect(typesUnread(page)).toHaveCount(0)
}

/** The list of node types while it holds no type: one who may edit has it so until the registry has come. */
export const typesUnread = (page: Page) => page.locator('section[aria-label="Node types"]:not(:has(button))')

/**
 * The move recorded, as Undo's tooltip says it: the drag is known by it, never by a card's box. The check's answer is
 * waited for first: one with problems adds a line above the drawing, which takes Undo from under the pointer and its
 * tooltip away. The caller makes sure that the edit has landed: "Checking…" comes in the same step.
 */
export async function undoSays(page: Page, words: string): Promise<void> {
  await checkAnswered(page)
  await undoOf(page).hover()
  await expect(barOf(page).getByRole('tooltip')).toContainText(words)
  await page.mouse.move(0, 0)
}

export const instructions = (page: Page) => panelOf(page).getByLabel('Instructions', { exact: true })
export const typeOf = (page: Page, words: string) => page.getByRole('region', { name: 'Node types' }).getByRole('button', { name: words, exact: true })
export const deleteOf = (page: Page) => barOf(page).getByRole('button', { name: 'Delete', exact: true })
export const CHOOSE = 'Choose a node to see its id, its ports and its settings.'
export const toListButton = (page: Page) => page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Show as a list' })

export type Point = { x: number; y: number }

/**
 * A point of bare ground in the window: the pane, inside the drawing, away from every card, the toolbars and the small
 * map.
 */
export async function bareGround(page: Page): Promise<Point> {
  const found = await page.evaluate(() => {
    const frame = document.querySelector('.vue-flow')!.getBoundingClientRect()

    for (let y = frame.top + 40; y < frame.bottom - 40; y += 20) {
      for (let x = frame.left + 40; x < frame.right - 40; x += 20) {
        const there = document.elementFromPoint(x, y)

        if (there !== null && there.classList.contains('vue-flow__pane')) {
          return { x, y }
        }
      }
    }

    return null
  })

  expect(found, 'a point of bare ground').not.toBeNull()

  return found!
}

export const problemsOf = (page: Page) => page.getByRole('list', { name: 'Problems of the graph' })

/** A port's handle, by its row: `route`'s `declined` is p0 and its `else` p1. */
export const handleOfPort = (page: Page, id: string, row = 'p0') => cardOf(page, id).locator(`.vue-flow__handle.source[data-handleid="${row}"]`)

/** The middle of an element's box. */
export async function middleOf(target: Locator): Promise<{ x: number; y: number }> {
  const box = (await target.boundingBox())!

  return { x: box.x + box.width / 2, y: box.y + box.height / 2 }
}

export const zoomShown = (page: Page) => page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: /%, zoom to 100%$/ })
export const CLIP_KEY = 'plexus:clipboard'
export const typesOf = (page: Page) => page.getByRole('region', { name: 'Node types' })
export const fieldOf = (page: Page, label: string) => panelOf(page).getByLabel(label, { exact: true })
export const foldOf = (page: Page) => page.getByRole('button', { name: 'Add a node', exact: true })
export const layoutLine = (page: Page) => graphOf(page).getByRole('status', { name: 'Layout', exact: true })

/** A card's note, while a port is held over a card that cannot take it, and the mark of a card refused: for the eye alone. */
export const noteOf = (page: Page) => page.locator('.plexus-connect-note')

/** The words at the line's end while a port is held over a card that takes it: drawn for the eye alone. */
export const wordsOf = (page: Page) => page.locator('.plexus-connect-words')

export const saveOf = (page: Page) => page.getByRole('button', { name: /^Save as version \d+$/ })
export const saveButton = (page: Page, number: number) => page.getByRole('button', { name: `Save as version ${number}`, exact: true })

/** A node chosen by its card, the whole graph fitted to the view first. */
export async function choose(page: Page, id: string): Promise<void> {
  await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view', exact: true }).click()
  await page.locator(`.vue-flow__node[data-id="${id}"]`).click()
  await expect(panelOf(page).getByRole('heading', { name: id, level: 2 })).toBeVisible()
}

/** The node `id`, an agent unless `type` says another, chosen from the list a narrow window opens or from the drawing, whichever is shown. */
export async function chooseShown(page: Page, id = 'answer', type = 'Agent'): Promise<void> {
  const list = page.getByRole('button', { name: `${id} ${type}` })
  const card = page.locator(`.vue-flow__node[data-id="${id}"]`)
  await expect(list.or(card)).toBeVisible()
  await ((await list.isVisible()) ? list : card).click()
}

/** chooseShown, then the panel's heading of the node. */
export async function chooseShownAndRead(page: Page, id = 'answer'): Promise<void> {
  await chooseShown(page, id)
  await expect(panelOf(page).getByRole('heading', { name: id, level: 2 })).toBeVisible()
}

/** Adds a node of a type from the list of types; it is chosen. */
export async function added(page: Page, words: string, id: string): Promise<void> {
  await typesOf(page).getByRole('button', { name: words, exact: true }).click()
  await expect(panelOf(page).getByRole('heading', { name: id, level: 2 })).toBeVisible()
}

/** The open canvas's trigger `start` taken out and a new one of the type `words`, named `id`, in its place, leading to `done` and chosen. */
export async function inPlaceOfStart(page: Page, words: string, id: string): Promise<void> {
  await choose(page, 'start')
  await panelOf(page).getByRole('button', { name: 'Delete this node', exact: true }).click()
  await expect(cardOf(page, 'start')).toHaveCount(0)
  await added(page, words, id)
  await openConnections(page)
  await leadsTo(page, 'out').selectOption({ label: 'done' })
}

/** The read-only list of what a node of the package stores that no field draws. */
export const alsoOf = (page: Page) => panelOf(page).getByRole('group', { name: 'Also stored in this node', exact: true })

export const STARTED_LINE = '.vue-flow__node-started'

/** The dashed box under a trigger's card: the one link of the drawing is its way to the flow's page. */
export const dashedOf = (page: Page) => page.locator('.vue-flow').locator('.border-dashed').filter({ hasText: "Set on the flow's page" })

export const itemsOf = (page: Page, name: string) =>
  menuOf(page, name)
    .locator('[role="menuitem"], [role="separator"]')
    .evaluateAll((all) => all.map((one) => (one.getAttribute('role') === 'separator' ? '—' : (one.querySelector('[data-words]')?.textContent ?? '').trim())))

/** A card's head pressed and moved `by` in two steps of five, the mouse not let go: the head is 14 px under the top, in the middle. */
export async function pullCard(page: Page, box: { x: number; y: number; width: number; height: number }, by: { x: number; y: number }): Promise<void> {
  const from = { x: box.x + box.width / 2, y: box.y + 14 }

  await page.mouse.move(from.x, from.y)
  await page.mouse.down()
  await page.mouse.move(from.x + by.x / 2, from.y + by.y / 2, { steps: 5 })
  await page.mouse.move(from.x + by.x, from.y + by.y, { steps: 5 })
}

/** A node chosen by its row where the drawing is a list, else by its card, the drawing fitted first when the card is not whole in it. */
export async function chooseByRowOrFitted(page: Page, id: string): Promise<void> {
  // The list's row by its `data-row`: with several chosen, the panel's lines are buttons of the same name.
  const line = page.locator(`button[data-row="${id}"]`)
  const card = cardOf(page, id)
  await expect(line.or(card)).toBeVisible()

  if (await line.isVisible()) {
    await line.click()
  } else {
    // A card the drawing does not show whole (a narrower drawing, beside the list of node types) is shown by fitting the view.
    const drawing = (await page.locator('.vue-flow').boundingBox())!
    const at = (await card.boundingBox())!

    if (at.x < drawing.x || at.y < drawing.y || at.x + at.width > drawing.x + drawing.width || at.y + at.height > drawing.y + drawing.height) {
      await page.getByRole('toolbar', { name: 'View' }).getByRole('button', { name: 'Fit to view' }).click()
    }

    await card.click()
  }

  await expect(panelOf(page).getByRole('heading', { name: id, level: 2 })).toBeVisible()
}

/** Opens the group of the chosen node's panel that holds its id, its ports and what it reads. */
export const openConnections = (page: Page) => openGroup(page, 'Name and connections')
