/** Where the focus goes after an Undo or a Redo asked from inside a field, which draws the form again. */

/** The editor a step was asked from: the field's own, or the one in its wide view. */
export type Place = 'field' | 'wide'

/** The field that asked, by node and key, its text before the step and its place; kept till the form is drawn again. */
let asked: { node: string; key: string; text: string; place: Place } | null = null

export function askedFrom(node: string, key: string, text: string, place: Place): void {
  asked = { node, key, text, place }
  setTimeout(() => {
    asked = null
  })
}

/** The text before the step and the place it was asked from, where this field asked for it; it is taken once. */
export function takenBack(node: string, key: string): { text: string; place: Place } | null {
  const found = asked !== null && asked.node === node && asked.key === key ? { text: asked.text, place: asked.place } : null

  if (found !== null) {
    asked = null
  }

  return found
}

/** Where the text changed from one to the other: the end of the part that differs, in the second. */
export function changedAt(before: string, after: string): number {
  let start = 0

  while (start < before.length && start < after.length && before[start] === after[start]) {
    start++
  }

  let end = 0

  while (end < before.length - start && end < after.length - start && before[before.length - 1 - end] === after[after.length - 1 - end]) {
    end++
  }

  return after.length - end
}
