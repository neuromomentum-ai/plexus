import { NOTE } from './limits'

/** What the server says to a note past the limit (`Overruling::NOTE_TOO_LONG`). */
export const NOTE_TOO_LONG = `The note is too long: ${NOTE} characters at most.`

/** PHP's `trim()`: the server trims these characters only, so a no-break space is kept, and counted. */
export const trimmed = (text: string) => text.replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '')

/** Whether a note, trimmed, is longer than the server keeps, counted as `mb_strlen` counts (a character outside the first plane is one). */
export const noteTooLong = (text: string): boolean => [...trimmed(text)].length > NOTE
