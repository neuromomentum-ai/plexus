import { afterEach, describe, expect, it } from 'vitest'
import { focusRow } from './rowMenu'

afterEach(() => {
  document.body.innerHTML = ''
})

describe('focusRow', () => {
  // Fails without: the buttons of a row before its link, the link of a row that has none, or false where nothing takes the focus.
  it.each([
    ['the first button of the row', '<li><a href="/a" id="link">A</a><button id="first"></button><button id="next"></button></li>', 'first', true],
    ['the link of a row with no button', '<li><a href="/a" id="link">A</a></li>', 'link', true],
    ['the next drawing where the first takes none', '<li><a href="/a" id="link">A</a><button disabled></button></li><li><button id="card"></button></li>', 'card', true],
    ['nothing where there is no row', '', '', false],
  ])('gives the focus to %s', (_, html, to, took) => {
    document.body.innerHTML = html

    expect([focusRow([...document.querySelectorAll('li')]), document.activeElement?.id]).toEqual([took, to])
  })
})
