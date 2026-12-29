// @vitest-environment node
import { spawnSync } from 'node:child_process'
import { copyFileSync, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, symlinkSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  LIMITS,
  baselineTotal,
  compare,
  faults,
  fromPhp,
  fromUi,
  judge,
  lowered,
  main,
  markersIn,
  raised,
  raisedBaseline,
} from './sizes.mjs'

const ROOT = '/repo'
const PAGE = 'resources/dashboard/src/page.ts'

const said = {
  complexity: (value) => ['complexity', `Function 'x2' has a complexity of ${value}. Maximum allowed is 15.`],
  lines: (value) => ['max-lines-per-function', `Async function 'x2' has too many lines (${value}). Maximum allowed is 50.`],
  file: (value) => ['max-lines', `File has too many lines (${value}). Maximum allowed is 500.`],
  depth: (value) => ['max-depth', `Blocks are nested too deeply (${value}). Maximum allowed is 4.`],
  params: (value) => ['max-params', `Arrow function has too many parameters (${value}). Maximum allowed is 5.`],
}

/** A report of ESLint's, from [measure, value] pairs, each on a line of its own. */
function uiReport(sizes, { path = `${ROOT}/${PAGE}`, firstLine = 1 } = {}) {
  const messages = sizes.map(([measure, value], at) => {
    const [ruleId, message] = said[measure](value)
    return { ruleId, message, severity: 1, line: firstLine + at }
  })
  return [{ filePath: path, messages }]
}

/** A report of PHP_CodeSniffer's, from [source, message] pairs. */
function phpReport(pairs, path = `${ROOT}/src/Big.php`) {
  const messages = pairs.map(([source, message], at) => ({ source, message, type: 'ERROR', line: at + 1 }))
  return { files: { [path]: { messages } } }
}

const lines = (...values) => ({ [PAGE]: { lines: values } })
const measured = (...values) => fromUi(uiReport(values.map((value) => ['lines', value])), ROOT)

// The shape of a real baseline, quoted from nunomaduro/collision's; the counts are 2 and 3 here.
const NEON = String.raw`parameters:
	ignoreErrors:
		-
			message: '#^Method NunoMaduro\\Collision\\Adapters\\Laravel\\CollisionServiceProvider\:\:provides\(\) return type has no value type specified in iterable type array\.$#'
			identifier: missingType.iterableValue
			count: 2
			path: src/Adapters/Laravel/CollisionServiceProvider.php

		-
			message: '#^Parameter \#1 \$container of class NunoMaduro\\Collision\\Adapters\\Laravel\\ExceptionHandler constructor expects Illuminate\\Contracts\\Container\\Container, mixed given\.$#'
			identifier: argument.type
			count: 3
			path: src/Adapters/Laravel/CollisionServiceProvider.php
`

describe('reading the reports', () => {
  // Fails without: a measure read from the wrong rule, or a value taken from a name's digits.
  it('reads each size rule of the dashboard, largest first', () => {
    const report = uiReport([
      ['lines', 54],
      ['lines', 120],
      ['complexity', 16],
      ['file', 501],
      ['depth', 5],
      ['params', 6],
    ])
    expect(fromUi(report, ROOT)).toEqual({
      [PAGE]: { lines: [120, 54], complexity: [16], file: [501], depth: [5], params: [6] },
    })
  })

  // Fails without: a measure read from the wrong sniff, or a value taken from another number of the message.
  it('reads each size sniff of PHP', () => {
    const report = phpReport([
      ['SlevomatCodingStandard.Complexity.Cognitive.ComplexityTooHigh', 'Cognitive complexity for "to2fa" is 27 but has to be less than or equal to 15.'],
      ['SlevomatCodingStandard.Functions.FunctionLength.FunctionLength', 'Your function is too long. Currently using 54 lines. Can be up to 50 lines.'],
      ['SlevomatCodingStandard.Files.FileLength.FileTooLong', 'Your file is too long. Currently using 817 lines. Can be up to 500 lines.'],
      ['Generic.Metrics.NestingLevel.MaxExceeded', "Function's nesting level (5) exceeds allowed maximum of 4"],
      ['Generic.Files.LineLength.TooLong', 'Line exceeds 120 characters; contains 130 characters'],
    ])
    expect(fromPhp(report, ROOT)).toEqual({
      'src/Big.php': { complexity: [27], lines: [54], file: [817], depth: [5] },
    })
  })

  // Fails without: a tool that words a message anew reads as everything mended.
  it('stops at a size message it cannot read', () => {
    const report = [{ filePath: `${ROOT}/${PAGE}`, messages: [{ ruleId: 'max-lines', message: 'Too long.', severity: 1 }] }]
    expect(() => fromUi(report, ROOT)).toThrow('Too long.')
  })

  // Fails without: a size switched off with a comment reads as mended.
  it('reads a size switched off in the source as it reads any other', () => {
    const [{ filePath, messages }] = uiReport([['lines', 60]])
    const off = fromUi([{ filePath, messages: [], suppressedMessages: messages }], ROOT)
    expect(compare(off, lines(60))).toEqual([])
    expect(compare(off, {})).toEqual([`new: ${PAGE} lines 60 is over 50 and not on the list.`])
  })

  // Fails without: the limit itself counted as over it.
  it('does not measure a value at the limit', () => {
    const report = uiReport(Object.entries(LIMITS))
    expect(fromUi(report, ROOT)).toEqual({})
  })

  // Fails without: faults() giving a size warning, or losing an error.
  it('gives a fault for an error and nothing for a warning', () => {
    const report = [
      {
        filePath: `${ROOT}/${PAGE}`,
        messages: [
          { ruleId: 'no-control-regex', message: 'Unexpected control character.', severity: 2, line: 7 },
          { ruleId: 'max-lines', message: 'File has too many lines (924).', severity: 1, line: 1 },
        ],
      },
    ]
    expect(faults(report, ROOT)).toEqual([`fault: ${PAGE}:7 no-control-regex Unexpected control character.`])
  })

  // Fails without: an error moved into a file of suppressions, which ESLint applies with no flag, reads as mended.
  it('counts an error that a file of suppressions holds, and none that a listed comment switches off', () => {
    const error = { message: 'Unexpected var, use let or const instead.', severity: 2 }
    const report = [
      {
        filePath: `${ROOT}/${PAGE}`,
        messages: [],
        suppressedMessages: [
          { ...error, ruleId: 'no-var', line: 2, suppressions: [{ kind: 'file', justification: '' }] },
          { ...error, ruleId: 'no-var', line: 9, suppressions: [{ kind: 'directive', justification: '' }] },
        ],
      },
    ]
    expect(faults(report, ROOT)).toEqual([
      `fault: ${PAGE}:2 no-var Unexpected var, use let or const instead. A file of suppressions hides it, and it counts.`,
    ])
  })
})

describe('against the list', () => {
  // Fails without: a new place passes because the list holds nothing of its file.
  it('names a value in a file the list lacks', () => {
    expect(compare(measured(60), {})).toEqual([`new: ${PAGE} lines 60 is over 50 and not on the list.`])
  })

  // Fails without: one place more passes.
  it('names one value more than the list holds', () => {
    expect(compare(measured(60, 55), lines(60))).toEqual([`more: ${PAGE} lines has 2 over 50, the list holds 1.`])
  })

  // Fails without: a function that grew passes.
  it('names a value that grew', () => {
    expect(compare(measured(60), lines(58))).toEqual([`grew: ${PAGE} lines 60, the list says 58.`])
  })

  // Fails without: a mend stays unwritten, and the room it left can be filled again.
  it('asks for a better value to be written down', () => {
    expect(compare(measured(52), lines(58))).toEqual([`better: ${PAGE} lines is now [52]. Lower sizes.json to it.`])
    expect(compare({}, lines(58))).toEqual([`better: ${PAGE} lines is now []. Lower sizes.json to it.`])
  })

  // Fails without: the list keyed by line numbers, which every edit moves. Its known limit is written down too: a list
  // by file and order does not see one function mended and another of the same size added.
  it('says nothing when a function of the same size stands at another line, moved or written anew', () => {
    const elsewhere = fromUi(uiReport([['lines', 58]], { firstLine: 400 }), ROOT)
    expect(compare(elsewhere, lines(58))).toEqual([])
  })

  // Fails without: lowering that adds what is new or raises what grew.
  it('lowers the list and adds nothing to it', () => {
    const now = { ...measured(52), 'src/New.php': { file: [900] } }
    expect(lowered(now, lines(58, 51))).toEqual(lines(52))
    expect(lowered(measured(70, 60, 55), lines(58))).toEqual(lines(58))
  })
})

describe('against the fork point', () => {
  // Fails without: a list raised by hand passes.
  it('names a longer list and a larger value', () => {
    expect(raised(lines(60, 55), lines(60))).toEqual([
      'raised: sizes.json holds 2 lines values, the fork point holds 1. A list is lowered, never raised.',
    ])
    expect(raised(lines(61), lines(60))).toEqual([
      'raised: sizes.json holds the lines value 61 where the fork point holds 60. A list is lowered, never raised.',
    ])
  })

  // Fails without: a mend, or code moved to another file, read as a raise.
  it('says nothing for a smaller, a removed or a moved value', () => {
    expect(raised(lines(55), lines(60))).toEqual([])
    expect(raised({}, lines(60))).toEqual([])
    expect(raised({ 'src/Moved.php': { lines: [60] } }, lines(60))).toEqual([])
  })

  // Fails without: a count inside a message added to the total.
  it('sums the counts of a PHPStan baseline', () => {
    expect(baselineTotal(NEON)).toBe(5)
    expect(baselineTotal("\t\t\tmessage: '#^Holds count: 9 here\\.$#'\n")).toBe(0)
  })

  // Fails without: a baseline written anew with more faults passes.
  it('names a baseline that counts more', () => {
    expect(raisedBaseline(NEON, NEON.replace('count: 3', 'count: 1'))).toBe(
      'raised: phpstan-baseline.neon counts 5 faults, the fork point counts 3. A list is lowered, never raised.',
    )
    expect(raisedBaseline(NEON, NEON)).toBeNull()
    expect(raisedBaseline(NEON, NEON.replace('count: 3', 'count: 4'))).toBeNull()
  })
})

describe('a run', () => {
  const read = { php: { files: { 'src/Read.php': { messages: [] } } }, ui: [{ filePath: PAGE, messages: [] }] }
  const clean = { ...read, listed: {}, listedAtFork: {}, baseline: '', baselineAtFork: '' }

  // Fails without: a report that was not written passes, or reads as everything mended.
  it('says which report was not read, and compares nothing', () => {
    expect(judge({ ...clean, php: null, listed: lines(58), listedAtFork: lines(58) })).toEqual([
      'not read: .quality/php.json. Run make quality, which writes it.',
    ])
    expect(judge({ ...clean, ui: null })).toEqual(['not read: .quality/ui.json. Run make quality, which writes it.'])
  })

  // Fails without: a file phpcs crashed on counts as mended, or a red line that names nothing to mend.
  it('names a file phpcs did not check as it stands, in the words of phpcs, and compares no size', () => {
    const php = phpReport([['Internal.LineEndings.Mixed', 'File has mixed line endings.']])
    const list = { 'src/Big.php': { lines: [58] } }
    expect(judge({ ...clean, php, listed: list, listedAtFork: list, root: ROOT })).toEqual([
      'not read: src/Big.php. phpcs says: File has mixed line endings.',
    ])
  })

  // Fails without: a report that lists no file empties that side of the list.
  it('takes a report that lists no file for one not read', () => {
    for (const php of [{ files: {} }, {}, []]) {
      expect(judge({ ...clean, php })).toEqual(['not read: .quality/php.json. Run make quality, which writes it.'])
    }
    for (const ui of [[], {}, { files: {} }]) {
      expect(judge({ ...clean, ui })).toEqual(['not read: .quality/ui.json. Run make quality, which writes it.'])
    }
  })

  // Fails without: a branch with no fork point to compare with reads as raised.
  it('skips the comparisons it has nothing for', () => {
    const run = { ...clean, ui: uiReport([['lines', 60]]), listed: lines(60), baseline: NEON, root: ROOT }
    expect(judge({ ...run, listedAtFork: null, baselineAtFork: null })).toEqual([])
    expect(judge(run)).toHaveLength(2)
  })
})

describe('the markers', () => {
  let dir

  afterEach(() => {
    rmSync(dir, { recursive: true, force: true })
  })

  /** A repository's root that holds these files of source. */
  function source(files) {
    dir = mkdtempSync(join(tmpdir(), 'markers-'))
    for (const [name, text] of Object.entries(files)) {
      mkdirSync(join(dir, name, '..'), { recursive: true })
      writeFileSync(join(dir, name), text)
    }
    return dir
  }

  // Fails without: a way round a gate that no tool reports goes uncounted.
  it('finds each kind of marker by file and line, in PHP and in the dashboard', () => {
    const root = source({
      'src/Deep/One.php': ['<?php', '// @phpstan-ignore argument.type', '// phpcs:ignore', '/* phpcs:disable */'].join('\n'),
      [PAGE]: ['// jscpd:ignore-start', 'x()', '// eslint-disable-next-line no-empty', '/*eslint no-empty: off */', '/*   eslint', '*/'].join('\n'),
      'resources/dashboard/src/Quiet.vue': '// eslint.config.js holds the rules.\n/* eslintrc is gone */\n',
    })
    expect(markersIn(root)).toEqual({ 'src/Deep/One.php': [2, 3, 4], [PAGE]: [1, 3, 4, 5] })
  })

  // Fails without: a block comment opened on the line above its words switches a rule off uncounted.
  it('finds a block comment whose eslint stands on the next line, at the line of its opening', () => {
    const root = source({ [PAGE]: 'x()\n/*\n  eslint max-lines: off\n*/\n' })
    expect(markersIn(root)).toEqual({ [PAGE]: [2] })
  })

  // Fails without: the linter switched off in a test or a test helper, whose faults it reads, uncounted.
  it('finds a marker in a test and in a test helper', () => {
    const helpers = ['a.test.ts', 'testing.ts', 'pages/fixture.ts'].map((name) => `resources/dashboard/src/${name}`)
    const root = source(Object.fromEntries(helpers.map((file) => [file, '// eslint-disable\n'])))
    expect(markersIn(root)).toEqual(Object.fromEntries(helpers.map((file) => [file, [1]])))
  })

  const marked = (...linesAt) => ({ [PAGE]: linesAt })
  const run = (markers, listed, listedAtFork = null) => {
    const read = { php: { files: { 'src/Read.php': { messages: [] } } }, ui: [{ filePath: PAGE, messages: [] }] }
    return judge({ ...read, markers, listed, listedAtFork, baselineAtFork: null, root: ROOT })
  }
  const held = (count, file = PAGE) => ({ [file]: { markers: Array(count).fill(1) } })

  // Fails without: a new marker passes, or is named without the line to look at.
  it('names each marker of a file that holds more than its list', () => {
    const unlisted = (line) => `marker: ${PAGE}:${line} switches a check off and is not on the list.`
    expect(run(marked(3), {})).toEqual([unlisted(3)])
    expect(run(marked(3, 9), held(1))).toEqual([unlisted(3), unlisted(9)])
    expect(run(marked(30), held(1))).toEqual([])
    expect(run({}, held(1))).toEqual([`better: ${PAGE} markers is now []. Lower sizes.json to it.`])
  })

  // Fails without: a marker added to the list by hand passes, or one that moved with its code reads as raised.
  it('compares the number of markers with the fork point', () => {
    const moved = { ...held(1), ...held(1, 'src/Moved.php') }
    expect(run({ ...marked(1), 'src/Moved.php': [1] }, moved, held(2))).toEqual([])
    expect(run(marked(1, 2), held(2), held(1))).toEqual([
      'raised: sizes.json lists 2 lines that switch a check off, the fork point lists 1. A list is lowered, never raised.',
    ])
  })
})

describe('the program', () => {
  let dir

  afterEach(() => {
    vi.restoreAllMocks()
    rmSync(dir, { recursive: true, force: true })
  })

  /** A repository's root with one function of 52 lines, a list that says 58, and nothing at a fork point. */
  function repository(files = {}) {
    dir = mkdtempSync(join(tmpdir(), 'sizes-'))
    mkdirSync(join(dir, '.quality'))
    const written = {
      '.quality/php.json': JSON.stringify({ files: { 'src/Read.php': { messages: [] } } }),
      '.quality/ui.json': JSON.stringify(uiReport([['lines', 52]], { path: join(dir, PAGE) })),
      'sizes.json': JSON.stringify(lines(58)),
      ...files,
    }
    for (const [name, text] of Object.entries(written)) {
      if (text !== null) {
        writeFileSync(join(dir, name), text)
      }
    }
    const said = []
    vi.spyOn(console, 'log').mockImplementation((line) => said.push(line))
    return said
  }

  const list = () => JSON.parse(readFileSync(join(dir, 'sizes.json'), 'utf8'))

  // Fails without: a red run that ends as a green one.
  it('prints the lines of a red run and answers 1', () => {
    const said = repository()
    expect(main([], {}, dir)).toBe(1)
    expect(said).toEqual([`better: ${PAGE} lines is now [52]. Lower sizes.json to it.`])
  })

  // Fails without: --lower that leaves the run red.
  it('writes the lowered list, after which the run is green', () => {
    const said = repository()
    expect(main(['--lower'], {}, dir)).toBe(0)
    expect(list()).toEqual(lines(52))
    expect(main([], {}, dir)).toBe(0)
    expect(said).toEqual([])
  })

  // Fails without: --lower drops what the list holds of a file the linter could not parse.
  it('writes no lowered list while the linter reports faults', () => {
    const messages = [{ ruleId: null, message: 'Parsing error: Unexpected token.', severity: 2, line: 3 }]
    const said = repository({ '.quality/ui.json': JSON.stringify([{ filePath: join('/', PAGE), messages }]) })
    expect(main(['--lower'], {}, dir)).toBe(1)
    expect(list()).toEqual(lines(58))
    expect(said).toEqual(['not written: the linter reports faults. Mend them, then lower the list.'])
  })

  // Fails without: no way to write the first list.
  it('writes what was measured as the first list', () => {
    repository({ 'sizes.json': null })
    expect(main(['--first'], {}, dir)).toBe(0)
    expect(list()).toEqual(lines(52))
  })

  // Fails without: --first writes over the list, which raises it without a word.
  it('writes no first list over one that stands', () => {
    const said = repository()
    const before = readFileSync(join(dir, 'sizes.json'), 'utf8')
    expect(main(['--first'], {}, dir)).toBe(1)
    expect(main(['--lower', '--first'], {}, dir)).toBe(1)
    expect(readFileSync(join(dir, 'sizes.json'), 'utf8')).toBe(before)
    expect(said).toEqual(Array(2).fill('not written: sizes.json is there. Lower it with --lower.'))
  })

  // Fails without: --lower with no list writes an empty one, which --first then refuses to write over.
  it('writes nothing with --lower where there is no list, and points to --first', () => {
    const said = repository({ 'sizes.json': null })
    expect(main(['--lower'], {}, dir)).toBe(1)
    expect(existsSync(join(dir, 'sizes.json'))).toBe(false)
    expect(said).toEqual(['not written: sizes.json is not there. Write it with --first.'])
  })

  // Fails without: the markers of a file taking the place of its sizes, or a new one passing with QUALITY_RAISE.
  it('lists the markers beside the sizes, and stays red at a new one whatever may be raised', () => {
    const said = repository({ 'sizes.json': null })
    mkdirSync(join(dir, PAGE, '..'), { recursive: true })
    writeFileSync(join(dir, PAGE), '// eslint-disable-next-line\n')
    expect(main(['--first'], {}, dir)).toBe(0)
    expect(list()).toEqual({ [PAGE]: { lines: [52], markers: [1] } })
    expect(main([], {}, dir)).toBe(0)
    writeFileSync(join(dir, PAGE), '// eslint-disable-next-line\n// jscpd:ignore-start\n')
    expect(main(['--lower'], {}, dir)).toBe(0)
    expect(list()).toEqual({ [PAGE]: { lines: [52], markers: [1] } })
    expect(main([], { QUALITY_RAISE: '1' }, dir)).toBe(1)
    expect(said).toHaveLength(2)
  })

  // Fails without: a first list written from half a run.
  it('writes no first list when a report is missing', () => {
    repository({ 'sizes.json': null, '.quality/ui.json': null })
    expect(main(['--first'], {}, dir)).toBe(1)
    expect(existsSync(join(dir, 'sizes.json'))).toBe(false)
  })

  // Fails without: --lower drops one side of the list on a report of the wrong shape.
  it('writes no list when a report lists no file', () => {
    repository({ '.quality/ui.json': '[]' })
    expect(main(['--lower'], {}, dir)).toBe(1)
    expect(list()).toEqual(lines(58))
  })

  // Fails without: the same reports give two lists that differ in the order of their keys.
  it('writes a list in one order, the first time and after', () => {
    repository({ 'sizes.json': null })
    const report = uiReport([['lines', 52], ['complexity', 16]], { path: join(dir, PAGE) })
    writeFileSync(join(dir, '.quality/ui.json'), JSON.stringify(report))
    const written = () => readFileSync(join(dir, 'sizes.json'), 'utf8')
    expect(main(['--first'], {}, dir)).toBe(0)
    const first = written()
    expect(main(['--lower'], {}, dir)).toBe(0)
    expect(written()).toBe(first)
  })

  // Fails without: an empty copy of the fork point's baseline turns the comparison off in silence.
  it('says that an empty or unreadable fork baseline was not read', () => {
    const said = repository({ 'sizes.json': JSON.stringify(lines(52)), '.quality/baseline.fork.neon': '' })
    expect(main([], {}, dir)).toBe(1)
    rmSync(join(dir, '.quality/baseline.fork.neon'))
    mkdirSync(join(dir, '.quality/baseline.fork.neon'))
    expect(main([], {}, dir)).toBe(1)
    expect(said).toEqual(Array(2).fill('not read: .quality/baseline.fork.neon. Run make quality, which writes it.'))
  })

  // Fails without: the script reached through a link does nothing and answers 0.
  it('runs when it is reached through a symlink', () => {
    dir = mkdtempSync(join(tmpdir(), 'sizes-'))
    mkdirSync(join(dir, 'a/b'), { recursive: true })
    copyFileSync(join(import.meta.dirname, 'sizes.mjs'), join(dir, 'a/b/sizes.mjs'))
    symlinkSync(join(dir, 'a/b/sizes.mjs'), join(dir, 'link.mjs'))
    const run = spawnSync(process.execPath, [join(dir, 'link.mjs')], { encoding: 'utf8' })
    expect(run.stdout).toContain('not read: .quality/ui.json.')
    expect(run.status).toBe(1)
  })

  // Fails without: a missing report empties the list.
  it('writes no list when a report is missing', () => {
    const said = repository({ '.quality/ui.json': null })
    expect(main(['--lower'], {}, dir)).toBe(1)
    expect(list()).toEqual(lines(58))
    expect(said[0]).toBe('not read: .quality/ui.json. Run make quality, which writes it.')
  })

  // Fails without: --lower drops what the list holds of a file phpcs crashed on.
  it('writes no list when phpcs crashed on a file', () => {
    const crashed = JSON.stringify(phpReport([['Internal.Exception', 'An error occurred during processing.']], 'src/Big.php'))
    const said = repository({ '.quality/php.json': crashed })
    expect(main(['--lower'], {}, dir)).toBe(1)
    expect(list()).toEqual(lines(58))
    expect(said[0]).toBe('not read: src/Big.php. phpcs says: An error occurred during processing.')
  })

  // Fails without: a report cut short passes.
  it('says that a report which is not JSON was not read', () => {
    const said = repository({ '.quality/php.json': '{' })
    expect(main([], {}, dir)).toBe(1)
    expect(said[0]).toBe('not read: .quality/php.json. Run make quality, which writes it.')
  })

  // Fails without: a broken copy of the fork point's list turns the comparison off in silence.
  it('says that a fork point copy which cannot be read was not read', () => {
    const said = repository({ 'sizes.json': JSON.stringify(lines(52)), '.quality/sizes.fork.json': '{' })
    expect(main([], {}, dir)).toBe(1)
    expect(said).toEqual(['not read: .quality/sizes.fork.json. Run make quality, which writes it.'])
  })

  // Fails without: a copy that another run in the same checkout took away turns the comparison off in silence.
  it('says that a fork point copy the recipe wrote and that is gone was not read', () => {
    const said = repository({ 'sizes.json': JSON.stringify(lines(52)), '.quality/baseline.fork.neon': NEON })
    const wrote = ' .quality/sizes.fork.json .quality/baseline.fork.neon'
    expect(main([], { QUALITY_AT_FORK: wrote }, dir)).toBe(1)
    expect(said).toEqual(['not read: .quality/sizes.fork.json. Run make quality, which writes it.'])
  })

  // Fails without: a baseline entry with no count, which hides any number of faults, passes.
  it('is red at a baseline entry with no count, whatever stands at the fork point and whatever may be raised', () => {
    const said = repository({
      'sizes.json': JSON.stringify(lines(52)),
      'phpstan-baseline.neon': NEON.replace('\t\t\tcount: 3\n', ''),
    })
    expect(main([], { QUALITY_RAISE: '1' }, dir)).toBe(1)
    writeFileSync(join(dir, '.quality/baseline.fork.neon'), NEON)
    expect(main([], {}, dir)).toBe(1)
    expect(said).toEqual(
      Array(2).fill('not read: phpstan-baseline.neon holds an entry with no count. Write it with --generate-baseline.'),
    )
  })

  // Fails without: the way to raise a list on purpose, by QUALITY_RAISE.
  it('prints a raise and does not count it where QUALITY_RAISE is 1', () => {
    const said = repository({
      'sizes.json': JSON.stringify(lines(52)),
      'phpstan-baseline.neon': NEON,
      '.quality/sizes.fork.json': '{}',
      '.quality/baseline.fork.neon': NEON.replace('count: 3', 'count: 1'),
    })
    expect(main([], {}, dir)).toBe(1)
    expect(said).toHaveLength(2)
    expect(main([], { QUALITY_RAISE: '1' }, dir)).toBe(0)
    expect(said).toHaveLength(4)
    const more = uiReport([['lines', 60]], { path: join(dir, 'resources/dashboard/src/new.ts') })
    const both = [...uiReport([['lines', 52]], { path: join(dir, PAGE) }), ...more]
    writeFileSync(join(dir, '.quality/ui.json'), JSON.stringify(both))
    expect(main([], { QUALITY_RAISE: '1' }, dir)).toBe(1)
  })
})
