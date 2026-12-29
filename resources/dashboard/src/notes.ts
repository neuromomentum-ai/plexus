import { NOTE } from './limits'
import { phpTrim } from './plain'

/** What the server says to a note past the limit (`Overruling::NOTE_TOO_LONG`). */
export const NOTE_TOO_LONG = `The note is too long: ${NOTE} characters at most.`

/** Whether a note, trimmed as PHP trims it, is longer than the server keeps, counted as `mb_strlen` counts (a character outside the first plane is one). */
export const noteTooLong = (text: string): boolean => [...phpTrim(text)].length > NOTE
