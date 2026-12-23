import { nextTick } from 'vue'
import { afterEach, describe, expect, it } from 'vitest'
import { useListButton } from './listButton'

describe('useListButton', () => {
  afterEach(() => {
    document.body.innerHTML = ''
  })

  /** A button and its open list in the document, the list holding a row that may take the focus. */
  function drawn(chosen: string[] = []) {
    const element = document.createElement('button')
    const list = document.createElement('div')
    const row = document.createElement('button')

    list.id = 'pick-values'
    list.append(row)
    document.body.append(element, list)

    const choice = useListButton('pick-values', (path) => chosen.push(path))

    choice.button.value = element

    return { choice, element, row }
  }

  // Fails without: the press on the button, which closes the open list by taking the focus, kept from opening it again.
  it('closes the list on a click whose press found it open, and opens it on the next', () => {
    const { choice } = drawn()

    choice.toggle()
    expect(choice.open.value).toBe(true)

    choice.pressed()
    choice.open.value = false
    choice.toggle()
    expect(choice.open.value).toBe(false)

    choice.pressed()
    choice.toggle()
    expect(choice.open.value).toBe(true)
  })

  // Fails without: a row chosen closing the list, sent on, and the focus given back to the button.
  it('closes on a choice, sends the path and gives the focus to the button', async () => {
    const chosen: string[] = []
    const { choice, element } = drawn(chosen)

    choice.toggle()
    choice.choose('input.text')
    await nextTick()

    expect(choice.open.value).toBe(false)
    expect(chosen).toEqual(['input.text'])
    expect(document.activeElement).toBe(element)
  })

  // Fails without: the focus given back on a close only where it was in the list, and left where it is otherwise.
  it('gives the focus back on a close only from inside the list', async () => {
    const { choice, element, row } = drawn()
    const outside = document.createElement('input')

    document.body.append(outside)
    choice.toggle()
    outside.focus()
    choice.closed()
    await nextTick()

    expect(choice.open.value).toBe(false)
    expect(document.activeElement).toBe(outside)

    choice.toggle()
    row.focus()
    choice.closed()
    await nextTick()

    expect(document.activeElement).toBe(element)
  })
})
