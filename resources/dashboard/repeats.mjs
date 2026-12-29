// Judges the texts written in more than one place against repeats.json, a list that may only shrink.
import { existsSync, readdirSync, readFileSync, realpathSync, statSync, writeFileSync } from 'node:fs'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

/** The fewest class names that make a class string. */
export const CLASSES = 6

/** The repository's root, two folders above this script. */
const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '../..')

/** A text between two quotes of one kind, on one line. */
const QUOTED = /"([^"]*)"|'([^']*)'|`([^`]*)`/g

const CLASS_NAME = /^[a-z0-9!\-[\]:/.%()_&>*#,+='"~@]+$/i

/** Words that are all class names, one of the first three with a hyphen; a sentence's period ends none. */
const areClasses = (words) =>
  words.length >= CLASSES &&
  words.every((word) => CLASS_NAME.test(word)) &&
  words.slice(0, 3).some((word) => word.includes('-')) &&
  !words.at(-1).endsWith('.')

/** The class strings of a page's or a script's source, each with its line. */
export function classStrings(source) {
  return source.split('\n').flatMap((line, at) =>
    [...line.matchAll(QUOTED)].flatMap(([, ...parts]) => {
      const words = (parts.find(Boolean) ?? '').split(/\s+/).filter(Boolean)

      return areClasses(words) ? [{ text: words.join(' '), line: at + 1 }] : []
    }),
  )
}

/** A comment or a quoted text of PHP. The comment is matched first, so that an apostrophe in it opens no text. */
const PHP_PIECE = /\/\*[\s\S]*?\*\/|\/\/[^\n]*|#(?!\[)[^\n]*|'((?:[^'\\]|\\[\s\S])*)'|"((?:[^"\\]|\\[\s\S])*)"/g

/** A value written into a text between double quotes. */
const VALUE = /[${]/

const isSentence = (text) => /^[A-Z]/.test(text) && text.endsWith('.') && !text.includes('\n') && text.split(/\s+/).length >= 2

/** The text a quoted piece of PHP holds, or null where a value stands in it. */
function textOf(single, double) {
  if (single !== undefined) {
    return single.replace(/\\(['\\])/g, '$1')
  }

  return VALUE.test(double) ? null : double.replace(/\\(["\\])/g, '$1')
}

/** The sentences a PHP source holds in quotes, outside its comments, each with its line. */
export function sentences(php) {
  return [...php.matchAll(PHP_PIECE)].flatMap(({ 1: single, 2: double, index }) => {
    const text = single === undefined && double === undefined ? null : textOf(single, double)

    return text !== null && isSentence(text) ? [{ text, line: php.slice(0, index).split('\n').length }] : []
  })
}

/** What is read: the kind's key in the list, its name in a line, its folder, its files and its finder. */
const READ = [
  ['classes', 'class string', 'resources/dashboard/src', (name) => /\.(vue|ts)$/.test(name) && !/\.(test|spec)\./.test(name), classStrings],
  ['sentences', 'sentence', 'src', (name) => name.endsWith('.php'), sentences],
]

const filesOf = (root, folder, read) =>
  readdirSync(join(root, folder), { recursive: true })
    .filter((name) => read(name) && statSync(join(root, folder, name)).isFile())
    .map((name) => `${folder}/${name}`)
    .sort()

/** The places of each text of one kind that stands in more than one, by text. */
function repeatsOf(root, folder, read, find) {
  const places = new Map()
  for (const file of filesOf(root, folder, read)) {
    for (const { text, line } of find(readFileSync(join(root, file), 'utf8'))) {
      places.set(text, [...(places.get(text) ?? []), `${file}:${line}`])
    }
  }

  return Object.fromEntries([...places].filter(([, at]) => at.length > 1))
}

/** Every text that stands in more than one place, by kind, with its places as file:line from the root. */
export function repeatsIn(root) {
  return Object.fromEntries(READ.map(([kind, , folder, read, find]) => [kind, repeatsOf(root, folder, read, find)]))
}

const NEVER_RAISED = 'A list is lowered, never raised.'

/** The lines of one text: none where it stands in as many places as the list says. */
function judgeText(name, text, places, held) {
  const count = places.length
  if (count === held) {
    return []
  }
  if (count < held) {
    const now = count > 1 ? `${count} places` : 'one place or none'

    return [`better: the ${name} "${text}" stands in ${now}, the list says ${held}. Lower repeats.json to it.`]
  }
  const where = places.join(' ')

  return held === 0
    ? [`new: the ${name} "${text}" stands in ${count} places and is not on the list: ${where}. Write it once.`]
    : [`more: the ${name} "${text}" stands in ${count} places, the list says ${held}: ${where}.`]
}

const held = (list, kind, text) => (Object.hasOwn(list[kind] ?? {}, text) ? list[kind][text] : undefined)

export function compare(found, listed) {
  return READ.flatMap(([kind, name]) => {
    const texts = [...new Set([...Object.keys(found[kind] ?? {}), ...Object.keys(listed[kind] ?? {})])].sort()

    return texts.flatMap((text) => judgeText(name, text, held(found, kind, text) ?? [], held(listed, kind, text) ?? 0))
  })
}

/** A list of one kind in the order of its texts, without those that stand once. */
const sorted = (counts) => Object.fromEntries(counts.filter(([, count]) => count > 1).sort(([a], [b]) => (a < b ? -1 : 1)))

export function lowered(found, listed) {
  return Object.fromEntries(
    READ.map(([kind]) => [
      kind,
      sorted(Object.entries(listed[kind] ?? {}).map(([text, count]) => [text, Math.min(count, (held(found, kind, text) ?? []).length)])),
    ]),
  )
}

export function raised(listed, atFork) {
  return READ.flatMap(([kind, name]) =>
    Object.entries(listed[kind] ?? {}).flatMap(([text, count]) => {
      const before = held(atFork, kind, text)
      if (before === undefined) {
        return [`raised: repeats.json lists the ${name} "${text}", the fork point does not. ${NEVER_RAISED}`]
      }

      return count > before
        ? [`raised: repeats.json lists the ${name} "${text}" in ${count} places, the fork point in ${before}. ${NEVER_RAISED}`]
        : []
    }),
  )
}

const FORK_LIST = '.quality/repeats.fork.json'
const LIST_THERE = 'not written: repeats.json is there. Lower it with --lower.'
const NO_LIST = 'not written: repeats.json is not there. Write it with --first.'

/** A file's JSON, or null where it is not there or not whole. */
function jsonOf(path) {
  try {
    return JSON.parse(readFileSync(path, 'utf8'))
  } catch {
    return null
  }
}

/** The lines of the list against the fork point's. A copy that is absent is nothing to compare with, unless the recipe says it wrote it. */
function againstFork(dir, wrote, listed) {
  const atFork = jsonOf(join(dir, FORK_LIST))
  if (atFork !== null) {
    return raised(listed, atFork)
  }

  return wrote.split(' ').includes(FORK_LIST) || existsSync(join(dir, FORK_LIST))
    ? [`not read: ${FORK_LIST}. Run make quality, which writes it.`]
    : []
}

const counts = (found) => Object.fromEntries(READ.map(([kind]) => [kind, sorted(Object.entries(found[kind]).map(([text, at]) => [text, at.length]))]))

function judged(dir, env, write) {
  // With a folder missing, what the list holds of it would read as mended.
  const unread = READ.filter(([, , folder]) => !existsSync(join(dir, folder))).map(([, , folder]) => `not read: ${folder}.`)
  if (unread.length > 0) {
    return unread
  }
  const found = repeatsIn(dir)
  const list = join(dir, 'repeats.json')
  // A broken list stops the program, so that it is never written over.
  const listed = existsSync(list) ? JSON.parse(readFileSync(list, 'utf8')) : {}
  if (write) {
    writeFileSync(list, `${JSON.stringify(write === '--first' ? counts(found) : lowered(found, listed), null, 4)}\n`)

    return []
  }

  return [...compare(found, listed), ...againstFork(dir, env.QUALITY_AT_FORK ?? '', listed)]
}

export function main(argv, env, dir) {
  const listThere = existsSync(join(dir, 'repeats.json'))
  const write = ['--first', '--lower'].find((flag) => argv.includes(flag))
  if (write === '--first' ? listThere : write && !listThere) {
    console.log(write === '--first' ? LIST_THERE : NO_LIST)

    return 1
  }
  const lines = judged(dir, env, write)
  lines.forEach((line) => console.log(line))
  const counted = env.QUALITY_RAISE === '1' ? lines.filter((line) => !line.startsWith('raised: ')) : lines

  return counted.length > 0 ? 1 : 0
}

const isProgram = (path) => existsSync(path) && realpathSync(path) === realpathSync(fileURLToPath(import.meta.url))

if (process.argv[1] && isProgram(process.argv[1])) {
  process.exitCode = main(process.argv.slice(2), process.env, ROOT)
}
