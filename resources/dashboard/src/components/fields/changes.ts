import { nextTick } from 'vue'

/** A change of settings: what they are to be, made from what they are. */
export type Change<T> = (now: T) => T

/**
 * Makes each change from the settings of now: those the holder was given, with every change it made of them since. A form
 * is given its changes back only once it is drawn again, and another change may come before that.
 */
export function changesOf<T>(given: () => T): (change: Change<T>) => T {
  let ahead: { of: T; now: T } | null = null

  return (change) => {
    const of = given()
    const mine = { of, now: change(ahead !== null && ahead.of === of ? ahead.now : of) }

    ahead = mine
    // A holder may be given nothing back: then the settings are again those it holds.
    void nextTick(() => {
      ahead = ahead === mine ? null : ahead
    })

    return mine.now
  }
}
