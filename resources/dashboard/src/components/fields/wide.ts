/** What the wide view of a field says, apart from the component, so each sentence is tested alone. */
import { count } from '../../format'

/** The heading of the wide view: the node, then the field. */
export function wideHeading(nodeId: string, label: string): string {
  return `${nodeId}: ${label}`
}

/** How long a text is, in characters and lines; two passes over the text, so a text of fifty thousand characters costs nothing noticeable. */
export function counted(text: string): string {
  let lines = 1

  for (let at = text.indexOf('\n'); at !== -1; at = text.indexOf('\n', at + 1)) {
    lines++
  }

  // By code point, so a picture is one character and not the two units it is stored as.
  let characters = 0
  for (const _character of text) {
    characters++
  }

  return `${count(characters, 'character', 'characters')}, ${count(lines, 'line', 'lines')}`
}
