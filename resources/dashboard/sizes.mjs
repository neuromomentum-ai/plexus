// Judges a run of the size checks against sizes.json, a list of what is over a limit that may only shrink.
import { existsSync, readdirSync, readFileSync, realpathSync, statSync, writeFileSync } from 'node:fs'
import { dirname, isAbsolute, join, relative, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

export const LIMITS = { complexity: 15, lines: 50, file: 500, depth: 4, params: 5 }

/** What the list holds: the sizes, and one value for each line that switches a check off, none of which is allowed. */
const LISTED = { ...LIMITS, markers: 0 }

/** Matched against a file's whole text: a block comment may open on the line above its words. */
const MARKER = /@phpstan-ignore|jscpd:ignore|eslint-disable|phpcs:ignore|phpcs:disable|\/\*\s*eslint(?!\S)/g

/** The folders the gates read, with the files of each that they do. The linter reads the dashboard's tests too. */
const MARKED = [
  ['src', /\.php$/],
  ['resources/dashboard/src', /./],
]

/** The repository's root, two folders above this script. */
const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '../..')

const PHP_SIZES = [
  ['SlevomatCodingStandard.Complexity.Cognitive.', 'complexity', /" is (\d+) but/],
  ['SlevomatCodingStandard.Functions.FunctionLength.', 'lines', /Currently using (\d+) lines/],
  ['SlevomatCodingStandard.Files.FileLength.', 'file', /Currently using (\d+) lines/],
  ['Generic.Metrics.NestingLevel.', 'depth', /nesting level \((\d+)\)/],
]

const NEVER_RAISED = 'A list is lowered, never raised.'

const BRACKETED = /\((\d+)\)\. Maximum allowed/

const UI_SIZES = {
  complexity: ['complexity', /complexity of (\d+)\./],
  'max-lines-per-function': ['lines', BRACKETED],
  'max-lines': ['file', BRACKETED],
  'max-depth': ['depth', BRACKETED],
  'max-params': ['params', BRACKETED],
}

const fromRoot = (path, root) => (isAbsolute(path) ? relative(root, path) : path)

const largestFirst = (values) => [...values].sort((a, b) => b - a)

/** Each line once, however many markers it holds. */
function markedLines(path) {
  const text = readFileSync(path, 'utf8')

  return [...new Set([...text.matchAll(MARKER)].map(({ index }) => text.slice(0, index).split('\n').length))]
}

/** The numbers of the lines that switch a check off, by file from the root. */
export function markersIn(root) {
  const files = MARKED.filter(([folder]) => existsSync(join(root, folder))).flatMap(([folder, read]) =>
    readdirSync(join(root, folder), { recursive: true })
      .filter((name) => read.test(name) && statSync(join(root, folder, name)).isFile())
      .map((name) => `${folder}/${name}`),
  )

  return Object.fromEntries(files.map((file) => [file, markedLines(join(root, file))]).filter(([, lines]) => lines.length > 0))
}

function valueIn(message, pattern) {
  const found = pattern.exec(message)
  if (!found) {
    // A tool that words a message anew must not read as everything mended.
    throw new Error(`no size read in: ${message}`)
  }

  return Number(found[1])
}

/** The values over their limits, of [file, measure, value] triples, by file and measure. */
function overLimits(sizes) {
  const measured = {}
  for (const [file, measure, value] of sizes) {
    if (value > LIMITS[measure]) {
      measured[file] ??= {}
      measured[file][measure] = largestFirst([...(measured[file][measure] ?? []), value])
    }
  }

  return measured
}

export function fromPhp(report, root = ROOT) {
  const sizes = Object.entries(report.files ?? {}).flatMap(([path, { messages }]) =>
    messages.flatMap(({ source, message }) => {
      const [, measure, pattern] = PHP_SIZES.find(([sniff]) => source.startsWith(sniff)) ?? []

      return measure ? [[fromRoot(path, root), measure, valueIn(message, pattern)]] : []
    }),
  )

  return overLimits(sizes)
}

export function fromUi(report, root = ROOT) {
  // A size switched off with a comment in the source is still a size.
  const sizes = report.flatMap(({ filePath, messages, suppressedMessages = [] }) =>
    [...messages, ...suppressedMessages]
      .filter(({ ruleId, severity }) => severity === 1 && Object.hasOwn(UI_SIZES, ruleId))
      .map(({ ruleId, message }) => {
        const [measure, pattern] = UI_SIZES[ruleId]

        return [fromRoot(filePath, root), measure, valueIn(message, pattern)]
      }),
  )

  return overLimits(sizes)
}

const HIDDEN = ' A file of suppressions hides it, and it counts.'

/** Whether a file of suppressions took the message out of the report; a comment that did is a marker on the list. */
const inFile = ({ suppressions = [] }) => suppressions.some(({ kind }) => kind === 'file')

export function faults(report, root = ROOT) {
  return report.flatMap(({ filePath, messages, suppressedMessages = [] }) =>
    [...messages.map((message) => [message, '']), ...suppressedMessages.filter(inFile).map((message) => [message, HIDDEN])]
      .filter(([{ severity }]) => severity === 2)
      // A file ESLint cannot parse has no rule.
      .map(([{ line, ruleId, message }, note]) => `fault: ${fromRoot(filePath, root)}:${line} ${ruleId ?? 'parse'} ${message}${note}`),
  )
}

/** Every [file, measure] that either side holds, in the order of their names. */
function places(measured, listed) {
  const files = [...new Set([...Object.keys(measured), ...Object.keys(listed)])].sort()

  return files.flatMap((file) =>
    Object.keys(LISTED)
      .filter((measure) => measured[file]?.[measure] || listed[file]?.[measure])
      .map((measure) => [file, measure]),
  )
}

/** The lines of one measure of one file, both sides largest first. */
function judgePlace(file, measure, now, held, markedAt) {
  const limit = LISTED[measure]
  if (measure === 'markers' && now.length > held.length) {
    // The list holds no line numbers, so each marker of the file is named.
    return markedAt.map((line) => `marker: ${file}:${line} switches a check off and is not on the list.`)
  }
  if (now.length > held.length) {
    return held.length === 0
      ? now.map((value) => `new: ${file} ${measure} ${value} is over ${limit} and not on the list.`)
      : [`more: ${file} ${measure} has ${now.length} over ${limit}, the list holds ${held.length}.`]
  }
  const grown = now.flatMap((value, at) =>
    value > held[at] ? [`grew: ${file} ${measure} ${value}, the list says ${held[at]}.`] : [],
  )
  if (grown.length > 0 || (now.length === held.length && now.every((value, at) => value === held[at]))) {
    return grown
  }

  return [`better: ${file} ${measure} is now [${now.join(', ')}]. Lower sizes.json to it.`]
}

export function compare(measured, listed, markers = {}) {
  return places(measured, listed).flatMap(([file, measure]) =>
    judgePlace(file, measure, measured[file]?.[measure] ?? [], largestFirst(listed[file]?.[measure] ?? []), markers[file]),
  )
}

export function lowered(measured, listed) {
  const list = {}
  for (const [file, measure] of places({}, listed)) {
    const now = measured[file]?.[measure] ?? []
    const kept = largestFirst(listed[file][measure])
      .slice(0, now.length)
      .map((value, at) => Math.min(value, now[at]))
    if (kept.length > 0) {
      list[file] ??= {}
      list[file][measure] = kept
    }
  }

  return list
}

const allOf = (list, measure) => largestFirst(Object.values(list).flatMap((measures) => measures[measure] ?? []))

export function raised(listed, atFork) {
  return Object.keys(LISTED).flatMap((measure) => {
    const now = allOf(listed, measure)
    const before = allOf(atFork, measure)
    const lines = []
    if (now.length > before.length) {
      lines.push(
        measure === 'markers'
          ? `raised: sizes.json lists ${now.length} lines that switch a check off, the fork point lists ${before.length}. ${NEVER_RAISED}`
          : `raised: sizes.json holds ${now.length} ${measure} values, the fork point holds ${before.length}. ${NEVER_RAISED}`,
      )
    }
    const at = before.findIndex((value, place) => now[place] > value)
    if (at >= 0) {
      lines.push(`raised: sizes.json holds the ${measure} value ${now[at]} where the fork point holds ${before[at]}. ${NEVER_RAISED}`)
    }

    return lines
  })
}

const COUNT = /^\s*count:\s*(\d+)\s*$/gm

export function baselineTotal(neon) {
  return [...neon.matchAll(COUNT)].reduce((total, [, count]) => total + Number(count), 0)
}

/** Whether an entry has no count: PHPStan then ignores any number of its faults. */
const holdsUncounted = (neon) => [...neon.matchAll(/^[ \t]*-(?=\s|$)/gm)].length > [...neon.matchAll(COUNT)].length

export function raisedBaseline(neon, atFork) {
  const now = baselineTotal(neon)
  const before = baselineTotal(atFork)

  return now > before
    ? `raised: phpstan-baseline.neon counts ${now} faults, the fork point counts ${before}. ${NEVER_RAISED}`
    : null
}

const FORK_LIST = '.quality/sizes.fork.json'
const FORK_BASELINE = '.quality/baseline.fork.neon'
const LIST_THERE = 'not written: sizes.json is there. Lower it with --lower.'
const NO_LIST = 'not written: sizes.json is not there. Write it with --first.'
const FAULTY = 'not written: the linter reports faults. Mend them, then lower the list.'

const NO_COUNT = 'not read: phpstan-baseline.neon holds an entry with no count. Write it with --generate-baseline.'

const notRead = (path) => `not read: ${path}. Run make quality, which writes it.`

/** A line for each file phpcs says it did not check as it stands, whose sizes the report may then lack. */
const unchecked = (php, root) =>
  Object.entries(php.files).flatMap(([path, { messages }]) =>
    messages
      .filter(({ source }) => source.startsWith('Internal.'))
      .map(({ message }) => `not read: ${fromRoot(path, root)}. phpcs says: ${message}`),
  )

/** A real report lists every file it read, so one that lists none was not read. */
const readPhp = (php) => Object.keys(php?.files ?? {}).length > 0

const readUi = (ui) => Array.isArray(ui) && ui.length > 0

/** A line for each report, or file of one, that was not read. */
function missing({ php, ui, root = ROOT }) {
  return [
    ...(readPhp(php) ? unchecked(php, root) : [notRead('.quality/php.json')]),
    ...(readUi(ui) ? [] : [notRead('.quality/ui.json')]),
  ]
}

function measuredOf({ php, ui, markers = {}, root }) {
  const measured = { ...fromPhp(php, root), ...fromUi(ui, root) }
  for (const [file, lines] of Object.entries(markers)) {
    measured[file] = { ...measured[file], markers: lines.map(() => 1) }
  }

  return measured
}

export function judge(run) {
  const { ui, listed, listedAtFork, unreadAtFork = [], baseline, baselineAtFork, root = ROOT } = run
  const unread = missing(run)
  // With a report missing, what the list holds of it would read as mended.
  const sizes = unread.length > 0 ? [] : compare(measuredOf(run), listed, run.markers)
  const raisedCount = baselineAtFork === null ? null : raisedBaseline(baseline ?? '', baselineAtFork)

  return [
    ...unread,
    ...unreadAtFork.map(notRead),
    ...(holdsUncounted(baseline ?? '') ? [NO_COUNT] : []),
    ...(readUi(ui) ? faults(ui, root) : []),
    ...sizes,
    ...(listedAtFork === null ? [] : raised(listed, listedAtFork)),
    ...(raisedCount === null ? [] : [raisedCount]),
  ]
}

const textOf = (path) => (existsSync(path) ? readFileSync(path, 'utf8') : null)

/** A file's text, or null where there is none to be had. */
function readable(path) {
  try {
    return readFileSync(path, 'utf8') || null
  } catch {
    return null
  }
}

/** A file's JSON, or null where a tool did not write it whole. */
function jsonOf(path) {
  try {
    return JSON.parse(readFileSync(path, 'utf8'))
  } catch {
    return null
  }
}

function readRun(dir, wrote = '') {
  const list = textOf(join(dir, 'sizes.json'))
  // A fork copy that is absent is nothing to compare with, unless the recipe says it wrote it; one that is there holds something.
  const atFork = { [FORK_LIST]: jsonOf(join(dir, FORK_LIST)), [FORK_BASELINE]: readable(join(dir, FORK_BASELINE)) }
  const written = wrote.split(' ')

  return {
    root: dir,
    php: jsonOf(join(dir, '.quality/php.json')),
    ui: jsonOf(join(dir, '.quality/ui.json')),
    markers: markersIn(dir),
    // A broken list stops the program, so that it is never written over.
    listed: list === null ? {} : JSON.parse(list),
    listedAtFork: atFork[FORK_LIST],
    unreadAtFork: Object.keys(atFork).filter((path) => atFork[path] === null && (written.includes(path) || existsSync(join(dir, path)))),
    baseline: textOf(join(dir, 'phpstan-baseline.neon')),
    baselineAtFork: atFork[FORK_BASELINE],
  }
}

/** Writes a list in the one order of its files and measures, whichever made it. */
function writeList(dir, list) {
  const sorted = {}
  for (const [file, measure] of places(list, {})) {
    sorted[file] ??= {}
    sorted[file][measure] = list[file][measure]
  }
  writeFileSync(join(dir, 'sizes.json'), `${JSON.stringify(sorted, null, 4)}\n`)
}

export function main(argv, env, dir) {
  const listThere = existsSync(join(dir, 'sizes.json'))
  const first = argv.includes('--first')
  if (first ? listThere : argv.includes('--lower') && !listThere) {
    console.log(first ? LIST_THERE : NO_LIST)

    return 1
  }
  const run = readRun(dir, env.QUALITY_AT_FORK)
  const writes = first || argv.includes('--lower')
  if (writes && missing(run).length === 0) {
    // A file the linter cannot parse has no sizes, and would leave the list.
    if (!first && faults(run.ui, dir).length > 0) {
      console.log(FAULTY)

      return 1
    }
    const measured = measuredOf(run)
    writeList(dir, first ? measured : lowered(measured, run.listed))

    return 0
  }
  const lines = writes ? missing(run) : judge(run)
  lines.forEach((line) => console.log(line))
  const counted = env.QUALITY_RAISE === '1' ? lines.filter((line) => !line.startsWith('raised: ')) : lines

  return counted.length > 0 ? 1 : 0
}

const isProgram = (path) => existsSync(path) && realpathSync(path) === realpathSync(fileURLToPath(import.meta.url))

if (process.argv[1] && isProgram(process.argv[1])) {
  process.exitCode = main(process.argv.slice(2), process.env, ROOT)
}
