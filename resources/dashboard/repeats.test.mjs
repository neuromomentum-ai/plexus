// @vitest-environment node
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { classStrings, compare, lowered, main, raised, repeatsIn, sentences } from './repeats.mjs'

const BOX = 'm-0 min-w-0 rounded-lg border border-line px-3'
const PAGES = 'resources/dashboard/src/pages'
const GONE = 'Not found.'

const texts = (found) => found.map(({ text }) => text)

describe('a class string', () => {
  // Fails without: the bound of six class names, or a text read from one kind of quote only.
  it('is a quoted text of six class names or more, in any quote', () => {
    const source = [
      `<div class="${BOX}">`,
      `const row = '${BOX} pb-3'`,
      `const head = \`${BOX}   pt-1\``,
      '<p class="m-0 min-w-0 rounded-lg border px-3">',
    ].join('\n')

    expect(classStrings(source)).toEqual([
      { text: BOX, line: 1 },
      { text: `${BOX} pb-3`, line: 2 },
      { text: `${BOX} pt-1`, line: 3 },
    ])
  })

  // Fails without: a sentence of six words on a page read as classes, or a template string with a value in it.
  it('is no sentence and holds no value', () => {
    const source = [
      "const said = 'No answer came from the server.'",
      "const note = 'The check-in of a run is late again.'",
      'const box = `m-0 min-w-0 rounded-lg border border-line ${wide}`',
    ].join('\n')

    expect(classStrings(source)).toEqual([])
  })
})

describe('a sentence', () => {
  // Fails without: the capital, the period or the two words that make a sentence of a text.
  it('begins with a capital, ends with a period and has two words', () => {
    const php = ["['message' => 'Not found.']", "'Not found'", "'Done.'", "'not found here.'", "'The flow has no active version.'"].join('\n')

    expect(sentences(php)).toEqual([
      { text: GONE, line: 1 },
      { text: 'The flow has no active version.', line: 5 },
    ])
  })

  // Fails without: an apostrophe written with its stroke read as the end of the text, or a text with a value read as fixed.
  it('is read whole from either quote, unless a value stands in it', () => {
    const php = [String.raw`'The flow\'s set.'`, '"The run is gone."', '"The run $id is gone."', '"The run {$run->id} is gone."'].join('\n')

    expect(texts(sentences(php))).toEqual(["The flow's set.", 'The run is gone.'])
  })

  // Fails without: a comment's words read as code, or a comment's apostrophe opening a text that swallows the next one.
  it('is not read from a comment, and a comment opens no text', () => {
    const php = [
      "// It answers 'Not found.' then.",
      "/** The flow's answer is 'Not found.' here. */",
      "# 'Not found.'",
      "$said = 'Not found.'; // the flow's own",
      "#[Help('Not found.')]",
    ].join('\n')

    expect(sentences(php)).toEqual([
      { text: GONE, line: 4 },
      { text: GONE, line: 5 },
    ])
  })
})

describe('a tree', () => {
  let dir

  afterEach(() => rmSync(dir, { recursive: true, force: true }))

  function tree(files) {
    dir = mkdtempSync(join(tmpdir(), 'repeats-'))
    for (const [name, text] of Object.entries(files)) {
      mkdirSync(dirname(join(dir, name)), { recursive: true })
      writeFileSync(join(dir, name), text)
    }

    return dir
  }

  // Fails without: the places of a text gathered over files, a test's text left out, or the order of classes kept.
  it('names each text that stands in more than one place, with its places', () => {
    const found = repeatsIn(
      tree({
        [`${PAGES}/Runs.vue`]: `<div class="${BOX}">\n<p class="px-3 ${BOX}">`,
        [`${PAGES}/Flows.vue`]: `\n<div class="${BOX}">`,
        [`${PAGES}/Flows.test.ts`]: `'${BOX}'\n'px-3 ${BOX}'`,
        'resources/dashboard/src/style.ts': `export const turned = 'px-3 border-line border rounded-lg min-w-0 m-0'`,
        'src/Http/A.php': "<?php return ['Not found.', 'Not found.', 'The run is gone.'];",
        'src/Http/B.php': "<?php\n// 'The run is gone.'\nreturn 'Not found.';",
        'tests/C.php': "<?php return 'The run is gone.';",
      }),
    )

    expect(found).toEqual({
      classes: { [BOX]: [`${PAGES}/Flows.vue:2`, `${PAGES}/Runs.vue:1`] },
      sentences: { [GONE]: ['src/Http/A.php:1', 'src/Http/A.php:1', 'src/Http/B.php:3'] },
    })
  })
})

describe('against the list', () => {
  const found = { classes: { [BOX]: ['a.vue:1', 'b.vue:2', 'c.vue:3'] }, sentences: { [GONE]: ['A.php:1', 'B.php:2'] } }

  // Fails without: a text as listed passing, or a new one, one in more places and one in fewer each named.
  it('is quiet for what is listed and names what is new, more and better', () => {
    expect(compare(found, { classes: { [BOX]: 3 }, sentences: { [GONE]: 2 } })).toEqual([])
    expect(compare(found, { classes: { [BOX]: 2, 'gone-a gone-b': 4 }, sentences: {} })).toEqual([
      'better: the class string "gone-a gone-b" stands in one place or none, the list says 4. Lower repeats.json to it.',
      `more: the class string "${BOX}" stands in 3 places, the list says 2: a.vue:1 b.vue:2 c.vue:3.`,
      `new: the sentence "${GONE}" stands in 2 places and is not on the list: A.php:1 B.php:2. Write it once.`,
    ])
    expect(compare(found, { classes: { [BOX]: 5 }, sentences: { [GONE]: 2 } })).toEqual([
      `better: the class string "${BOX}" stands in 3 places, the list says 5. Lower repeats.json to it.`,
    ])
  })

  // Fails without: a list lowered to what stands, with nothing added and no number raised.
  it('is lowered to what stands, and never raised', () => {
    const listed = { classes: { [BOX]: 2, 'gone-a gone-b': 4 }, sentences: { 'The run is gone.': 3 } }

    expect(lowered(found, listed)).toEqual({ classes: { [BOX]: 2 }, sentences: {} })
    expect(lowered(found, { classes: { [BOX]: 7 }, sentences: {} })).toEqual({ classes: { [BOX]: 3 }, sentences: {} })
  })

  // Fails without: a text added to the list, or its number raised, on a branch.
  it('holds no text and no number that the fork point does not', () => {
    const atFork = { classes: { [BOX]: 3 }, sentences: {} }

    expect(raised({ classes: { [BOX]: 2 }, sentences: {} }, atFork)).toEqual([])
    expect(raised({ classes: { [BOX]: 4 }, sentences: { [GONE]: 2 } }, atFork)).toEqual([
      `raised: repeats.json lists the class string "${BOX}" in 4 places, the fork point in 3. A list is lowered, never raised.`,
      `raised: repeats.json lists the sentence "${GONE}", the fork point does not. A list is lowered, never raised.`,
    ])
  })
})

describe('the program', () => {
  let dir

  afterEach(() => {
    vi.restoreAllMocks()
    rmSync(dir, { recursive: true, force: true })
  })

  /** A repository's root where one sentence stands twice, with the files given beside it. */
  function repository(files = {}) {
    dir = mkdtempSync(join(tmpdir(), 'repeats-'))
    const written = { 'src/A.php': "<?php return ['Not found.', 'Not found.'];", [`${PAGES}/Runs.vue`]: '<template />', ...files }
    for (const [name, text] of Object.entries(written)) {
      mkdirSync(dirname(join(dir, name)), { recursive: true })
      writeFileSync(join(dir, name), text)
    }
    const said = []
    vi.spyOn(console, 'log').mockImplementation((line) => said.push(line))

    return said
  }

  const list = () => JSON.parse(readFileSync(join(dir, 'repeats.json'), 'utf8'))
  const listing = (sentencesListed) => JSON.stringify({ classes: {}, sentences: sentencesListed })

  // Fails without: a red run that ends as a green one, or a first list that holds what stands.
  it('names an unlisted text and answers 1, and writes the first list on request', () => {
    const said = repository()

    expect(main([], {}, dir)).toBe(1)
    expect(said).toEqual([`new: the sentence "${GONE}" stands in 2 places and is not on the list: src/A.php:1 src/A.php:1. Write it once.`])
    expect(main(['--first'], {}, dir)).toBe(0)
    expect(list()).toEqual({ classes: {}, sentences: { [GONE]: 2 } })
    expect(main([], {}, dir)).toBe(0)
    expect(main(['--first'], {}, dir)).toBe(1)
  })

  // Fails without: --lower writing what stands, or a list written anew where there was none to lower.
  it('lowers the list on request, and only a list that is there', () => {
    const said = repository({ 'repeats.json': listing({ [GONE]: 5, 'The run is gone.': 2 }) })

    expect(main(['--lower'], {}, dir)).toBe(0)
    expect(list()).toEqual({ classes: {}, sentences: { [GONE]: 2 } })
    rmSync(join(dir, 'repeats.json'))
    expect(main(['--lower'], {}, dir)).toBe(1)
    expect(said).toEqual(['not written: repeats.json is not there. Write it with --first.'])
  })

  // Fails without: a folder of sources that is not there read as every text mended.
  it('reads nothing as mended where a folder of sources is missing', () => {
    const said = repository({ 'repeats.json': listing({ [GONE]: 2 }) })
    rmSync(join(dir, 'src'), { recursive: true })

    expect(main([], {}, dir)).toBe(1)
    expect(main(['--lower'], {}, dir)).toBe(1)
    expect(said).toEqual(['not read: src.', 'not read: src.'])
    expect(list()).toEqual({ classes: {}, sentences: { [GONE]: 2 } })
  })

  // Fails without: the fork point's list read, a copy the recipe wrote and that cannot be read named, or the owner's raise let through.
  it('compares the list with the fork point, where the recipe wrote its copy', () => {
    const copy = '.quality/repeats.fork.json'
    const line = `raised: repeats.json lists the sentence "${GONE}", the fork point does not. A list is lowered, never raised.`
    const said = repository({ 'repeats.json': listing({ [GONE]: 2 }), [copy]: listing({}) })

    expect(main([], {}, dir)).toBe(1)
    expect(main([], { QUALITY_RAISE: '1' }, dir)).toBe(0)
    rmSync(join(dir, copy))
    expect(main([], {}, dir)).toBe(0)
    expect(main([], { QUALITY_AT_FORK: ` .quality/sizes.fork.json ${copy}` }, dir)).toBe(1)
    expect(said).toEqual([line, line, `not read: ${copy}. Run make quality, which writes it.`])
  })
})
