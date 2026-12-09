/**
 * What a file is to the library, read in the browser as the server will store it (`KnowledgeLibrary::text()` and
 * `problemsOfDocument()`): a leading byte-order mark dropped, line endings made Unix ones, and only then counted, in UTF-8
 * bytes. A file is read once, here, for "Fill from a file" and for the upload alike; the server asks all of it again.
 */

/** The most a document may hold, as stored (the engine's `MAX_BYTES`). */
export const MAX_BYTES = 256 * 1024

/** The longest a document's name may be, in bytes, after PHP's trim. */
const MAX_NAME_BYTES = 255

const encoder = new TextEncoder()

/**
 * A text as the server stores it: one leading byte-order mark dropped, then `\r\n` and a lone `\r` made `\n`. The mark goes
 * first, as `text()` does, so a file that began with two keeps one.
 */
export function storedText(text: string): string {
  return (text.startsWith('\uFEFF') ? text.slice(1) : text).replace(/\r\n?/g, '\n')
}

/**
 * A stored text as a box or a request must hold it so that the server's single drop of a leading mark stores it as it is: one
 * more mark in front when it begins with one. The reverse of the drop `storedText` makes.
 */
export function boxed(stored: string): string {
  return stored.startsWith('\uFEFF') ? `\uFEFF${stored}` : stored
}

/** The UTF-8 bytes of a text as it stands: the engine's `strlen` of what it stores. */
export function storedBytes(text: string): number {
  return encoder.encode(text).length
}

/**
 * PHP's `trim`: space, tab, newline, carriage return, NUL and vertical tab, from both ends, and nothing else. JavaScript's
 * own `trim` also takes a non-breaking space, a form feed and a mark, which the server does not call blank.
 */
export function phpTrim(text: string): string {
  return text.replace(/^[ \t\n\r\0\x0B]+/, '').replace(/[ \t\n\r\0\x0B]+$/, '')
}

// A mark is kept (`ignoreBOM`), not eaten by the decoder: `storedText` drops exactly one, as the server does.
const strict = new TextDecoder('utf-8', { fatal: true, ignoreBOM: true })

/** Bytes read as strict UTF-8: null when they are not, UTF-16 with its mark among them. */
export function decoded(bytes: Uint8Array): string | null {
  try {
    return strict.decode(bytes)
  } catch {
    return null
  }
}

export type FileRefusal = 'kind' | 'large' | 'encoding' | 'empty' | 'name' | 'held' | 'twice' | 'unread'

/** Each reason a file is refused, in the words of the upload's list. */
export const FILE_REFUSALS: Record<FileRefusal, string> = {
  kind: 'This is not a text file. Only .txt and .md files of UTF-8 text are read.',
  encoding: 'This is not a text file. Only .txt and .md files of UTF-8 text are read.',
  held: 'The base already has a document of this name. Edit that one, or rename the file.',
  empty: 'This file holds no text.',
  large: 'This file is larger than 256 KiB, the most a document may hold.',
  name: "This file's name is longer than 255 bytes: rename the file.",
  twice: 'Another of the files chosen bears this name: a base holds a name once.',
  // A file whose read failed (gone since the choice, a placeholder offline): said apart from one that was read and is not UTF-8.
  unread: 'This file could not be read. Choose it again.',
}

const KIND = /\.(txt|md)$/i

/**
 * Why a file alone is refused, in the order the page weighs it, or null. `text` is the file as stored (see `readFile`), or
 * null when it was not read: because it is too large to fit, or because its bytes are not UTF-8. A file whose size is over
 * twice the bound and three cannot fit whatever its line endings (each pair of bytes `\r\n` is one stored, and a mark is three),
 * so it is refused by its size and never read.
 */
export function refusalOfFile(file: { name: string; size: number }, text: string | null): FileRefusal | null {
  // The ending of the name as the server stores it, which trims it: a name that ends in a blank still ends as it was named.
  if (!KIND.test(phpTrim(file.name))) {
    return 'kind'
  }

  if (file.size > 2 * MAX_BYTES + 3) {
    return 'large'
  }

  if (text === null) {
    return 'encoding'
  }

  if (storedBytes(text) > MAX_BYTES) {
    return 'large'
  }

  if (phpTrim(text) === '') {
    return 'empty'
  }

  if (storedBytes(phpTrim(file.name)) > MAX_NAME_BYTES) {
    return 'name'
  }

  return null
}

/** What a file is to `readFile`: its name, its size and its bytes. A `File` is that. */
export interface ReadableFile {
  name: string
  size: number
  arrayBuffer(): Promise<ArrayBuffer>
}

/**
 * A file read as the server will store it. `text` is the stored text, or null when the file was not read: a file of another
 * kind or too large to fit is refused by its name and size alone, and one that is not UTF-8 has no text to give.
 */
export async function readFile(file: ReadableFile): Promise<{ name: string; size: number; text: string | null; refusal: FileRefusal | null }> {
  const { name, size } = file
  const before = refusalOfFile({ name, size }, '')

  // Of the wrong kind, or too large whatever its line endings: said from its name and size, and never read.
  if (before === 'kind' || before === 'large') {
    return { name, size, text: null, refusal: before }
  }

  const read = decoded(new Uint8Array(await file.arrayBuffer()))
  const text = read === null ? null : storedText(read)

  return { name, size, text, refusal: refusalOfFile({ name, size }, text) }
}

/**
 * What each file of a list is refused for, weighed together against the names the base holds: its own reason first, else the
 * base has a document of its name, else another file listed bears it (said of each of them). A name is trimmed as PHP trims it
 * and compared by its characters, as the server compares: `A.txt` and `a.txt` are two, and so are two forms of one letter.
 */
export function refusalsOfFiles(files: readonly { name: string; refusal: FileRefusal | null }[], held: readonly string[]): (FileRefusal | null)[] {
  const taken = new Set(held)
  const times = new Map<string, number>()

  for (const file of files) {
    const name = phpTrim(file.name)

    times.set(name, (times.get(name) ?? 0) + 1)
  }

  return files.map((file) => {
    if (file.refusal !== null) {
      return file.refusal
    }

    const name = phpTrim(file.name)

    return taken.has(name) ? 'held' : (times.get(name) ?? 0) > 1 ? 'twice' : null
  })
}
