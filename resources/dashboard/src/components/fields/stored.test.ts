import { describe, expect, it } from 'vitest'
import { useStored } from './stored'

describe('useStored', () => {
  // Fails without: the field stays drawn as stored after a restart, or a restart empties nothing.
  it('is stored as it starts, and a restart draws the field again and empties it once', () => {
    const emptied: string[] = []
    const { stored, restart } = useStored(true, () => emptied.push('emptied'))

    expect(stored.value).toBe(true)

    restart()

    expect(stored.value).toBe(false)
    expect(emptied).toEqual(['emptied'])
  })

  // Fails without: a value the field can draw is shown as stored from the start.
  it('is not stored when the field can draw the value', () => {
    expect(useStored(false, () => undefined).stored.value).toBe(false)
  })
})
