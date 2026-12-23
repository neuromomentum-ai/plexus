import { describe, expect, it } from 'vitest'
import { nextTick, ref } from 'vue'
import { useRereads } from './rereads'

/** A value given to a field and the rereads its field made of it. */
function given(first: unknown) {
  const value = ref<unknown>(first)
  const heard: unknown[] = []
  const sent = useRereads(() => value.value, (now) => heard.push(now))

  return { value, heard, sent }
}

describe('useRereads', () => {
  // Fails without: an undone edit, a value that is not the one this field sent, is not read into the field again.
  it('rereads a value that this field did not send', async () => {
    const { value, heard } = given({ a: 1 })

    value.value = { a: 2 }
    await nextTick()

    expect(heard).toEqual([{ a: 2 }])
  })

  // Fails without: the value this field sent comes back and is read into the rows again, taking the person's own text away.
  it('leaves the value this field sent alone', async () => {
    const { value, heard, sent } = given({ a: 1 })

    sent({ a: 2 })
    value.value = { a: 2 }
    await nextTick()

    expect(heard).toEqual([])
  })

  // Fails without: a value that arrives again as it was (another field changed) is read into the field again.
  it('leaves a value that arrives again as it was alone', async () => {
    const { value, heard } = given({ a: 1 })

    value.value = { a: 1 }
    await nextTick()

    expect(heard).toEqual([])
  })

  // Fails without: after a reread the value sent before is still said to be this field's own, so a later undo to it is not read.
  it('forgets what was sent once it rereads', async () => {
    const { value, heard, sent } = given({ a: 1 })

    sent({ a: 2 })
    value.value = { a: 3 }
    await nextTick()
    value.value = { a: 2 }
    await nextTick()

    expect(heard).toEqual([{ a: 3 }, { a: 2 }])
  })
})
