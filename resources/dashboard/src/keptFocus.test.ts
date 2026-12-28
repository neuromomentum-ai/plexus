import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick, ref, shallowRef } from 'vue'
import { focusList, useKeptFocus } from './keptFocus'
import { mountsApps, settle } from './testing'

const { mount } = mountsApps()

/** What a page draws and does: the buttons it has, whether something is open, and what holds each step. */
const drawn = ref<string[]>([])
const alert = ref(false)
const open = ref(false)
const asking = ref(false)
const may = ref({ land: true, reread: true })
const leaves = ref(false)
const data = shallowRef({})
const reread = vi.fn(() => Promise.resolve(true))
const calls: string[] = []
let kept: ReturnType<typeof useKeptFocus<string>>

const button = (id: string): HTMLElement | null => document.getElementById(id)
const at = (): string => document.activeElement?.id ?? ''

function place(id: string): boolean {
  calls.push(id)
  button(id)?.focus()

  return button(id) !== null
}

/** Draws these buttons as a new reading does. */
async function read(ids: string[]): Promise<void> {
  data.value = {}
  drawn.value = ids
  await settle()
}

function mounted(apart = false): void {
  mount(
    {
      setup() {
        kept = useKeptFocus<string>({
          list: () => ({ holdsFocus: () => at() === 'list', focusList: () => place('list') }),
          data: () => data.value,
          reread,
          open: () => open.value,
          asking: apart ? () => asking.value : undefined,
          places: [(written) => place(written), () => place('add')],
          nothingWritten: () => void place('nothing'),
          vanished: (on) => {
            const was = on.parentElement?.id

            return () => void place(`after-${was}`)
          },
          mayLand: () => may.value.land,
          mayReread: () => may.value.reread,
          leaves: () => leaves.value,
        })
        const { alertBox } = kept

        return () => [
          h('h1', { id: 'heading' }, 'A list'),
          alert.value ? h('p', { ref: alertBox, id: 'alert', tabindex: -1 }) : null,
          h('div', { id: 'box' }, drawn.value.map((id) => h('button', { key: id, id }))),
        ]
      },
    },
    { tag: 'main', attach: 'replace' },
  )
}

beforeEach(() => {
  drawn.value = ['row', 'add', 'list', 'nothing', 'after-box', 'elsewhere']
  alert.value = open.value = asking.value = leaves.value = false
  may.value = { land: true, reread: true }
  reread.mockClear()
  calls.length = 0
})

describe('useKeptFocus: after a write', () => {
  // Fails without: the alert before the page's places, these in their order, and the heading after them.
  it.each([
    ['the alert', ['row', 'add'], true, 'alert', []],
    ['the first place', ['row', 'add'], false, 'row', ['row']],
    ['the next place when the first is gone', ['add'], false, 'add', ['row', 'add']],
    ['the heading when no place is left', [], false, 'heading', ['row', 'add']],
  ])('goes to %s', async (_, ids, refused, to, tried) => {
    mounted()
    drawn.value = ids
    alert.value = refused
    await kept.land('row')

    expect([at(), calls]).toEqual([to, tried])
  })

  // Fails without: the element that was pressed told from one that the reader has gone on to.
  it('leaves the focus with a reader who has gone on, and moves it from what was pressed', async () => {
    mounted()
    button('add')!.focus()
    kept.press()
    button('elsewhere')!.focus()
    await kept.land('row')
    expect(at()).toBe('elsewhere')

    button('add')!.focus()
    await kept.land('row')
    expect(at()).toBe('row')
  })

  // Fails without: the list that has the focus since a width hid what was pressed told from one the reader has pressed.
  it.each([
    ['takes it from the list where what was pressed is drawn no more', 0, 'row'],
    ['leaves it on the list where what was pressed is still drawn', 1, 'list'],
  ])('%s', async (_, rects, to) => {
    mounted()
    button('add')!.focus()
    kept.press()
    vi.spyOn(button('add')!, 'getClientRects').mockReturnValue({ length: rects } as DOMRectList)
    button('list')!.focus()
    await kept.land('row')

    expect(at()).toBe(to)
  })

  // Fails without: what was written kept while the page may not land, for the next landing.
  it('keeps what was written until the page may land', async () => {
    mounted()
    may.value.land = false
    await kept.land('row')
    expect(calls).toEqual([])

    may.value.land = true
    await kept.land()
    expect(at()).toBe('row')
  })

  // Fails without: what was written forgotten once it was landed on.
  it('is landed on once, and a focus that fell then goes where the page says', async () => {
    mounted()
    await kept.land('row')
    ;(document.activeElement as HTMLElement).blur()
    await kept.land()

    expect(at()).toBe('nothing')
  })
})

describe('useKeptFocus: the read that is owed', () => {
  // Fails without: one read owed by an opening, made as it closes unless the page may not read, or has read after a write.
  it.each([
    ['is made as it closes', true, false, 1],
    ['is left out where the page may not read', false, false, 0],
    ['is not made beside the read after a write', true, true, 1],
  ])('%s', async (_, reads, wrote, times) => {
    mounted()
    may.value.reread = reads
    open.value = true
    await nextTick()

    if (wrote) {
      await kept.readWritten('row')
    }

    open.value = false
    await settle()
    expect(reread).toHaveBeenCalledTimes(times)
  })

  // Fails without: a refused write forgotten, with its read owed again.
  it('is owed again after a refusal, with nothing written', async () => {
    mounted()
    open.value = true
    await nextTick()
    await kept.readWritten('row')
    kept.refused()
    open.value = false
    await settle()

    expect([reread.mock.calls.length, at()]).toEqual([2, 'nothing'])
  })

  // Fails without: the closing that places the focus told apart from one that only owes a read.
  it('places the focus only as the question closes, where the page tells it apart', async () => {
    mounted(true)
    open.value = true
    await nextTick()
    open.value = false
    await settle()
    expect([reread.mock.calls.length, calls]).toEqual([1, []])

    asking.value = true
    await nextTick()
    asking.value = false
    await settle()
    expect(at()).toBe('nothing')
  })
})

describe('useKeptFocus: a new reading', () => {
  // Fails without: the focus given back to what was moved, and to where the page says, asked before the redraw, when it is gone.
  it('gives the focus back to what it moved, and minds one whose element is gone', async () => {
    mounted()
    button('row')!.focus()
    await read(['add', 'elsewhere', 'list', 'after-box', 'row'])
    expect([at(), calls]).toEqual(['row', []])

    await read(['after-box'])
    expect([at(), calls]).toEqual(['after-box', ['after-box']])
  })

  // Fails without: the focus left alone where the page says so, and until what was written is landed on.
  it.each([
    ['while the page leaves it', () => (leaves.value = true)],
    ['after a write', () => kept.readWritten('row')],
  ])('places nothing %s', async (_, held) => {
    mounted()
    button('row')!.focus()
    void held()
    await read(['after-box'])

    expect([document.activeElement, calls]).toEqual([document.body, []])
  })
})

describe('focusList', () => {
  // Fails without: the heading where there is no list, or one that takes no focus, and the list first where it does.
  it.each([
    ['the list', { focusList: () => place('list'), holdsFocus: () => false }, 'list'],
    ['the heading when the list takes none', { focusList: () => false, holdsFocus: () => false }, 'heading'],
    ['the heading when there is no list', null, 'heading'],
  ])('goes to %s', async (_, list, to) => {
    mounted()
    focusList(list)
    await settle()

    expect(at()).toBe(to)
  })
})
