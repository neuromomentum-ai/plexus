import { describe, expect, it } from 'vitest'
import { boxed, decoded, FILE_REFUSALS, MAX_BYTES, phpTrim, readFile, refusalOfFile, refusalsOfFiles, storedBytes, storedText } from './files'

const bytesOf = (text: string): Uint8Array => new TextEncoder().encode(text)
const BOM = [0xef, 0xbb, 0xbf]

/** What `File` is to `readFile`: a name, a size and its bytes. jsdom's own `File` has no `arrayBuffer`. */
function fileOf(name: string, content: Uint8Array | number[]) {
  const bytes = Uint8Array.from(content)
  let reads = 0

  return {
    name,
    size: bytes.length,
    get reads() {
      return reads
    },
    arrayBuffer: async () => {
      reads++

      return bytes.buffer.slice(bytes.byteOffset, bytes.byteOffset + bytes.byteLength)
    },
  }
}

describe('the bound', () => {
  it('is 256 KiB', () => {
    expect(MAX_BYTES).toBe(262144)
  })
})

describe('storedText', () => {
  it('drops one leading byte-order mark, and only a leading one', () => {
    expect(storedText('\uFEFFa')).toBe('a')
    expect(storedText('\uFEFF\uFEFFa')).toBe('\uFEFFa')
    expect(storedText('a\uFEFFb')).toBe('a\uFEFFb')
  })

  it('makes Windows and old Mac line endings Unix ones', () => {
    expect(storedText('a\r\nb\rc\nd')).toBe('a\nb\nc\nd')
    expect(storedText('a\r\r\nb')).toBe('a\n\nb')
    expect(storedText('a\n\rb')).toBe('a\n\nb')
  })

  it('drops the mark before it reads the line endings', () => {
    expect(storedText('\uFEFFa\r\nb')).toBe('a\nb')
  })

  it('leaves a text that needs nothing as it is', () => {
    expect(storedText('plain\ntext')).toBe('plain\ntext')
    expect(storedText('')).toBe('')
  })
})

describe('boxed', () => {
  it('puts one more mark in front of a stored text that begins with one, so the server\'s single drop stores it as it is', () => {
    expect(boxed('\uFEFFx')).toBe('\uFEFF\uFEFFx')
    expect(boxed('\uFEFF\uFEFFx')).toBe('\uFEFF\uFEFF\uFEFFx')
    expect(boxed('\uFEFF')).toBe('\uFEFF\uFEFF')
  })

  it('leaves a text that does not begin with a mark as it is', () => {
    expect(boxed('')).toBe('')
    expect(boxed('plain')).toBe('plain')
    expect(boxed('a\uFEFFb')).toBe('a\uFEFFb')
  })

  it('is undone by the server\'s drop of one mark', () => {
    for (const stored of ['', 'x', '\uFEFFx', '\uFEFF\uFEFFx', 'a\nb']) {
      expect(storedText(boxed(stored))).toBe(stored)
    }
  })
})

describe('storedBytes', () => {
  it('counts UTF-8 bytes, not characters', () => {
    expect(storedBytes('')).toBe(0)
    expect(storedBytes('abc')).toBe(3)
    expect(storedBytes('é')).toBe(2)
    expect(storedBytes('€')).toBe(3)
    expect(storedBytes('😀')).toBe(4)
  })

  it('holds a text of four-byte characters exactly at the bound', () => {
    expect(storedBytes('😀'.repeat(MAX_BYTES / 4))).toBe(MAX_BYTES)
    expect(storedBytes('😀'.repeat(MAX_BYTES / 4) + 'a')).toBe(MAX_BYTES + 1)
  })
})

describe('phpTrim', () => {
  it("takes space, tab, newline, carriage return, NUL and vertical tab from both ends, as PHP's trim does", () => {
    expect(phpTrim(' \t\n\r\0\x0Bword\0\x0B\r\n\t ')).toBe('word')
    expect(phpTrim(' \t\n\r\0\x0B')).toBe('')
  })

  it('leaves what PHP does not call blank: a non-breaking space, a form feed, an ideographic space, a mark', () => {
    for (const other of ['\u00A0', '\f', '\u3000', '\uFEFF', '\u2003', '\u200B']) {
      expect(phpTrim(other), JSON.stringify(other)).toBe(other)
    }

    // Which JavaScript's own trim does call blank: the two differ here, and the server's is PHP's.
    expect('\u00A0\u00A0'.trim()).toBe('')
    expect(phpTrim('\u00A0\u00A0')).toBe('\u00A0\u00A0')
  })

  it('keeps what is inside', () => {
    expect(phpTrim('  a b\nc  ')).toBe('a b\nc')
  })
})

describe('decoded', () => {
  it('reads UTF-8 as it is', () => {
    expect(decoded(bytesOf('Opening hours: 9–17, café 😀'))).toBe('Opening hours: 9–17, café 😀')
    expect(decoded(new Uint8Array())).toBe('')
  })

  it('keeps a leading byte-order mark for storedText to drop, so two marks are one text with one', () => {
    expect(decoded(Uint8Array.from([...BOM, 0x61]))).toBe('\uFEFFa')
    expect(storedText(decoded(Uint8Array.from([...BOM, ...BOM, 0x61])) ?? '')).toBe('\uFEFFa')
  })

  it('is null for bytes that are not UTF-8', () => {
    expect(decoded(Uint8Array.from([0x61, 0xff, 0x62]))).toBeNull()
    expect(decoded(Uint8Array.from([0xc3]))).toBeNull()
    // An overlong form and an encoded surrogate: forms a lenient reader mends and PHP refuses.
    expect(decoded(Uint8Array.from([0xc0, 0xaf]))).toBeNull()
    expect(decoded(Uint8Array.from([0xed, 0xa0, 0x80]))).toBeNull()
    expect(decoded(Uint8Array.from([0xf4, 0x90, 0x80, 0x80]))).toBeNull()
  })

  it('is null for UTF-16, with its mark or without', () => {
    expect(decoded(Uint8Array.from([0xff, 0xfe, 0x61, 0x00, 0x62, 0x00]))).toBeNull()
    expect(decoded(Uint8Array.from([0xfe, 0xff, 0x00, 0x61, 0x00, 0x62]))).toBeNull()
  })

  it('is null for one invalid byte at the end of a megabyte of sound ones', () => {
    const sound = new Uint8Array(1024 * 1024 + 1).fill(0x61)
    expect(decoded(sound)).not.toBeNull()
    sound[sound.length - 1] = 0xff
    expect(decoded(sound)).toBeNull()
  })

  it('keeps a NUL byte, which is UTF-8', () => {
    expect(decoded(Uint8Array.from([0x61, 0x00, 0x62]))).toBe('a\0b')
  })
})

describe('the refusals', () => {
  it('say each reason in the upload\'s words', () => {
    expect(FILE_REFUSALS).toEqual({
      kind: 'This is not a text file. Only .txt and .md files of UTF-8 text are read.',
      held: 'The base already has a document of this name. Edit that one, or rename the file.',
      empty: 'This file holds no text.',
      large: 'This file is larger than 256 KiB, the most a document may hold.',
      name: "This file's name is longer than 255 bytes: rename the file.",
      twice: 'Another of the files chosen bears this name: a base holds a name once.',
      encoding: 'This is not a text file. Only .txt and .md files of UTF-8 text are read.',
      unread: 'This file could not be read. Choose it again.',
    })
  })
})

describe('refusalOfFile', () => {
  it('lets a sound file through, whatever the case of its ending', () => {
    expect(refusalOfFile({ name: 'Parking.md', size: 10 }, 'text')).toBeNull()
    expect(refusalOfFile({ name: 'NOTES.TXT', size: 10 }, 'text')).toBeNull()
    expect(refusalOfFile({ name: 'a.Md', size: 10 }, 'text')).toBeNull()
  })

  it('refuses another ending as of the wrong kind, before anything else', () => {
    expect(refusalOfFile({ name: 'plan.pdf', size: 412 * 1024 }, null)).toBe('kind')
    expect(refusalOfFile({ name: 'plan.pdf', size: 3 * 1024 * 1024 * 1024 }, null)).toBe('kind')
    expect(refusalOfFile({ name: 'notes', size: 1 }, 'text')).toBe('kind')
    expect(refusalOfFile({ name: 'notes.txt.bak', size: 1 }, 'text')).toBe('kind')
    expect(refusalOfFile({ name: '.txt.', size: 1 }, 'text')).toBe('kind')
  })

  it('tests the ending on the name as the server stores it, trimmed as PHP trims: a trailing blank does not hide it', () => {
    expect(refusalOfFile({ name: 'notes.txt ', size: 1 }, 'text')).toBeNull()
    expect(refusalOfFile({ name: 'notes.md\t\n', size: 1 }, 'text')).toBeNull()
    expect(refusalOfFile({ name: ' notes.txt', size: 1 }, 'text')).toBeNull()
    // PHP's trim leaves a non-breaking space, so the ending is not one the server would see.
    expect(refusalOfFile({ name: 'notes.txt\u00A0', size: 1 }, 'text')).toBe('kind')
  })

  it('refuses a file too big to fit whatever its line endings, and never needs its text', () => {
    expect(refusalOfFile({ name: 'a.txt', size: 2 * MAX_BYTES + 4 }, null)).toBe('large')
    expect(refusalOfFile({ name: 'a.txt', size: 2 * 1024 * 1024 * 1024 }, null)).toBe('large')
  })

  it('does not refuse by size alone a file that may fit once its line endings are Unix ones', () => {
    // 2 * MAX + 3 bytes of CRLF, preceded by a mark, are MAX bytes stored: the text decides, not the size.
    expect(refusalOfFile({ name: 'a.txt', size: 2 * MAX_BYTES + 3 }, 'a'.repeat(MAX_BYTES))).toBeNull()
    expect(refusalOfFile({ name: 'a.txt', size: MAX_BYTES + 1 }, 'a'.repeat(MAX_BYTES))).toBeNull()
  })

  it('refuses a text over the bound as stored, by one byte', () => {
    expect(refusalOfFile({ name: 'a.txt', size: MAX_BYTES + 1 }, 'a'.repeat(MAX_BYTES + 1))).toBe('large')
    expect(refusalOfFile({ name: 'a.txt', size: MAX_BYTES }, '😀'.repeat(MAX_BYTES / 4))).toBeNull()
    expect(refusalOfFile({ name: 'a.txt', size: MAX_BYTES + 1 }, '😀'.repeat(MAX_BYTES / 4) + 'a')).toBe('large')
  })

  it('names an unread text of a small file as not UTF-8', () => {
    expect(refusalOfFile({ name: 'a.txt', size: 12 }, null)).toBe('encoding')
  })

  it('refuses a text that PHP calls blank, and only that', () => {
    expect(refusalOfFile({ name: 'a.txt', size: 0 }, '')).toBe('empty')
    expect(refusalOfFile({ name: 'a.txt', size: 5 }, ' \t\r\n\0\x0B')).toBe('empty')
    // Non-breaking spaces alone: the server stores it, so the page lets it through.
    expect(refusalOfFile({ name: 'a.txt', size: 4 }, '\u00A0\u00A0')).toBeNull()
  })

  it('weighs the name in bytes after the trim: 255 pass, 256 do not', () => {
    const ending = '.txt'
    const letters = (n: number) => 'é'.repeat(n)
    const two = letters(125) + ending // 250 + 4 = 254 bytes
    expect(storedBytes(two)).toBe(254)
    expect(refusalOfFile({ name: `${two}`, size: 1 }, 't')).toBeNull()
    expect(refusalOfFile({ name: `a${two}`, size: 1 }, 't')).toBeNull() // 255
    expect(refusalOfFile({ name: `aa${two}`, size: 1 }, 't')).toBe('name') // 256
    expect(refusalOfFile({ name: `${letters(126)}${ending}`, size: 1 }, 't')).toBe('name') // 256
    // Characters, not bytes, would let this through.
    expect(letters(126).length + ending.length).toBeLessThan(255)
  })

  it('weighs a name after PHP trims it, not before', () => {
    const name = `${'a'.repeat(251)}.txt`
    expect(refusalOfFile({ name: `\0 ${name}`, size: 1 }, 't')).toBeNull()
    expect(refusalOfFile({ name: `\u00A0${name}`, size: 1 }, 't')).toBe('name')
  })

  it('gives the first reason in the order kind, large, encoding, empty, name', () => {
    expect(refusalOfFile({ name: 'x'.repeat(300) + '.pdf', size: 2 * MAX_BYTES + 10 }, null)).toBe('kind')
    expect(refusalOfFile({ name: 'x'.repeat(300) + '.txt', size: 2 * MAX_BYTES + 10 }, null)).toBe('large')
    expect(refusalOfFile({ name: 'x'.repeat(300) + '.txt', size: 5 }, null)).toBe('encoding')
    expect(refusalOfFile({ name: 'x'.repeat(300) + '.txt', size: 0 }, '')).toBe('empty')
    expect(refusalOfFile({ name: 'x'.repeat(300) + '.txt', size: 3 }, 'abc')).toBe('name')
  })
})

describe('readFile', () => {
  it('gives the text as the server will store it: mark dropped, line endings Unix ones', async () => {
    const file = fileOf('Hours.txt', [...BOM, ...bytesOf('Mon\r\nTue\rWed\n')])
    expect(await readFile(file)).toEqual({ name: 'Hours.txt', size: file.size, text: 'Mon\nTue\nWed\n', refusal: null })
  })

  it('reads a file named by its ending in any case', async () => {
    const read = await readFile(fileOf('NOTES.MD', bytesOf('# Notes')))
    expect(read.text).toBe('# Notes')
    expect(read.refusal).toBeNull()
  })

  it('reads a file whose name ends in a blank after its ending', async () => {
    const read = await readFile(fileOf('notes.txt ', bytesOf('Hello')))
    expect(read).toMatchObject({ text: 'Hello', refusal: null })
  })

  it('does not read a file of the wrong kind, nor one too big to fit', async () => {
    const pdf = fileOf('plan.pdf', bytesOf('%PDF'))
    expect(await readFile(pdf)).toEqual({ name: 'plan.pdf', size: 4, text: null, refusal: 'kind' })
    expect(pdf.reads).toBe(0)

    const big = { name: 'big.txt', size: 2 * 1024 * 1024 * 1024, arrayBuffer: async () => Promise.reject(new Error('read')) }
    expect(await readFile(big)).toEqual({ name: 'big.txt', size: 2 * 1024 * 1024 * 1024, text: null, refusal: 'large' })
  })

  it('refuses bytes that are not UTF-8, with no text', async () => {
    expect(await readFile(fileOf('a.txt', [0x61, 0xff]))).toEqual({ name: 'a.txt', size: 2, text: null, refusal: 'encoding' })
    expect((await readFile(fileOf('u.txt', [0xff, 0xfe, 0x61, 0x00]))).refusal).toBe('encoding')
  })

  it('refuses an empty file, and one of blanks, but keeps its text for the page to know', async () => {
    expect((await readFile(fileOf('a.txt', []))).refusal).toBe('empty')
    expect((await readFile(fileOf('a.txt', bytesOf(' \r\n\t')))).refusal).toBe('empty')
    expect((await readFile(fileOf('a.txt', bytesOf('\u00A0')))).refusal).toBeNull()
  })

  it('refuses a file one byte over the bound that stays over as stored, and takes one that falls under it', async () => {
    const over = await readFile(fileOf('a.txt', new Uint8Array(MAX_BYTES + 1).fill(0x61)))
    expect(over.refusal).toBe('large')

    // MAX_BYTES - 1 letters and one CRLF: MAX_BYTES + 1 bytes on disk, MAX_BYTES stored.
    const crlf = Uint8Array.from([...new Uint8Array(MAX_BYTES - 1).fill(0x61), 0x0d, 0x0a])
    const read = await readFile(fileOf('a.txt', crlf))
    expect(read.size).toBe(MAX_BYTES + 1)
    expect(read.refusal).toBeNull()
    expect(storedBytes(read.text ?? '')).toBe(MAX_BYTES)
  })

  it('refuses a name over 255 bytes', async () => {
    expect((await readFile(fileOf(`${'a'.repeat(252)}.txt`, bytesOf('t')))).refusal).toBe('name')
    expect((await readFile(fileOf(`${'a'.repeat(251)}.txt`, bytesOf('t')))).refusal).toBeNull()
  })

  it('reads the same file again each time it is asked', async () => {
    const file = fileOf('a.txt', bytesOf('same'))
    await readFile(file)
    await readFile(file)
    expect(file.reads).toBe(2)
  })
})

describe('refusalsOfFiles', () => {
  const sound = (name: string) => ({ name, refusal: null })

  it('leaves a file with a name of its own alone', () => {
    expect(refusalsOfFiles([sound('Parking.md'), sound('Fees 2027.txt')], ['Contact.txt'])).toEqual([null, null])
  })

  it("refuses a name the base holds, by the base's own bytes", () => {
    expect(refusalsOfFiles([sound('Parking.md'), sound('Contact.txt')], ['Contact.txt'])).toEqual([null, 'held'])
  })

  it('says twice of each of two files of one name, and of each of three', () => {
    expect(refusalsOfFiles([sound('A.txt'), sound('B.txt'), sound('A.txt')], [])).toEqual(['twice', null, 'twice'])
    expect(refusalsOfFiles([sound('A.txt'), sound('A.txt'), sound('A.txt')], [])).toEqual(['twice', 'twice', 'twice'])
  })

  it('keeps the reason a file has of itself over a name it also bears', () => {
    expect(
      refusalsOfFiles(
        [
          { name: 'Contact.txt', refusal: 'empty' },
          { name: 'Other.pdf', refusal: 'kind' },
        ],
        ['Contact.txt'],
      ),
    ).toEqual(['empty', 'kind'])
    expect(refusalsOfFiles([{ name: 'A.txt', refusal: 'encoding' }, sound('A.txt')], [])).toEqual(['encoding', 'twice'])
  })

  it('keeps a name that differs only in its case, or in its Unicode form, apart', () => {
    expect(refusalsOfFiles([sound('A.txt'), sound('a.txt')], [])).toEqual([null, null])
    expect(refusalsOfFiles([sound('A.txt')], ['a.txt'])).toEqual([null])
    expect(refusalsOfFiles([sound('Café.txt'), sound('Cafe\u0301.txt')], [])).toEqual([null, null])
  })

  it('weighs a name as PHP trims it, as the server does before it compares', () => {
    expect(refusalsOfFiles([sound(' Contact.txt ')], ['Contact.txt'])).toEqual(['held'])
    expect(refusalsOfFiles([sound(' A.txt'), sound('A.txt ')], [])).toEqual(['twice', 'twice'])
    // A non-breaking space is not blank to PHP: it is part of the name.
    expect(refusalsOfFiles([sound('\u00A0A.txt'), sound('A.txt')], [])).toEqual([null, null])
  })

  it('answers none for none', () => {
    expect(refusalsOfFiles([], ['Contact.txt'])).toEqual([])
  })
})
