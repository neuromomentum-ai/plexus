import { describe, expect, it } from 'vitest'
import { ApiError } from './api'
import { useSaveState } from './saveState'

describe('useSaveState', () => {
  // Fails without: a form starts with a request in flight, an alert or a stale refusal.
  it('starts idle', () => {
    const state = useSaveState()

    expect([state.alert.value, state.busy.value, state.stale.value, state.overwriting.value]).toEqual([null, false, false, false])
  })

  // Fails without: a refused read of the thing to overwrite leaves the form busy, or takes the stale way away for a failure that is not a 404.
  it('frees the form after a refused read and keeps the stale ways unless the answer was a 404', () => {
    const state = useSaveState()
    state.busy.value = true
    state.overwriting.value = true
    state.stale.value = true

    const failed = state.readRefused(new ApiError(500, null, { message: 'down' }))

    expect(failed).toEqual({ status: 500, body: { message: 'down' } })
    expect([state.busy.value, state.overwriting.value, state.stale.value]).toEqual([false, false, true])

    state.readRefused(new ApiError(404))

    expect(state.stale.value).toBe(false)
  })

  // Fails without: an error that is not an API answer breaks the refused read instead of saying status 0.
  it('says status 0 of an error that is no API answer', () => {
    expect(useSaveState().readRefused(new Error('offline'))).toEqual({ status: 0, body: null })
  })

  // Fails without: a settled save keeps the form busy or overwriting, or does not set whether the stale ways stand.
  it('settles a save: frees the form and sets the stale ways from the outcome', () => {
    const state = useSaveState()
    state.busy.value = true
    state.overwriting.value = true

    state.settled(true)

    expect([state.busy.value, state.overwriting.value, state.stale.value]).toEqual([false, false, true])

    state.settled(false)

    expect(state.stale.value).toBe(false)
  })
})
