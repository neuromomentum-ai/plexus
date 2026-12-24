import type { Graph } from '../graph/edit'
import { has, isObject, same, shownText, textOrStored } from '../plain'
import type { Rest } from './form'
import { portsOf } from './graph'

export interface Step { node: string; port: string }
export interface Held { key: number; name: string; value: string }
export interface OutputForm {
  text: string
  fixed: boolean
  /** '' for "Not said". */
  ended_at: string
  /** The steps, or the stored thing where it is no list of `{node, port}`. */
  route: Step[] | { stored: unknown }
  /** The keys of the application whose values are texts. */
  holds: Held[]
  /** The other keys, as stored. */
  also: Record<string, unknown>
  /** What an earlier answer held when read, so an untouched one is written as stored. */
  read?: Rest
}
export interface ExampleForm extends OutputForm {
  /** Whether it was read as a text: written as one while only its text is said. */
  shape: 'string' | 'object'
  /** What was read where it is no object: an example whose text is as read is written as this. */
  stored?: unknown
  /** The earlier outputs, or the stored thing where it is no list of objects. */
  earlier: OutputForm[] | { stored: unknown }
  read: Rest
}

const OWN = ['text', 'fixed', 'ended_at', 'route', 'earlier']

/** The keys an output says itself, so no name of the application may take them; an earlier output has no `earlier`. */
export const ownKeys = (withEarlier: boolean): string[] => (withEarlier ? OWN : OWN.filter((key) => key !== 'earlier'))

const isSteps = (value: unknown): value is Step[] => Array.isArray(value) && value.every((step) => isObject(step) && Object.keys(step).length === 2 && typeof step.node === 'string' && typeof step.port === 'string')

function outputForm(read: Rest, withEarlier: boolean): OutputForm {
  const own = ownKeys(withEarlier)
  const others = Object.entries(read).filter(([key]) => !own.includes(key))
  const held = others.filter((entry): entry is [string, string] => typeof entry[1] === 'string')

  return {
    text: shownText(read.text),
    fixed: read.fixed === true,
    ended_at: shownText(read.ended_at),
    route: !has(read, 'route') ? [] : isSteps(read.route) ? read.route.map(({ node, port }) => ({ node, port })) : { stored: read.route },
    holds: held.map(([name, value], key) => ({ key, name, value })),
    also: Object.fromEntries(others.filter(([, value]) => typeof value !== 'string')),
  }
}

/** An output with nothing said, as an earlier answer begins. */
export const newOutput = (): OutputForm => outputForm({}, false)

export function exampleForm(read: unknown): ExampleForm {
  if (!isObject(read)) {
    return { ...outputForm({}, true), shape: 'string', text: shownText(read), stored: read, earlier: [], read: {} }
  }

  const earlier = !has(read, 'earlier') ? [] : Array.isArray(read.earlier) && read.earlier.every(isObject) ? read.earlier.map((output) => ({ ...outputForm(output, false), read: output })) : { stored: read.earlier }

  return { ...outputForm(read, true), shape: 'object', earlier, read }
}

/** What stays as read where the form still holds what it held when reading: the stored value; else the form's. */
function kept(read: Rest, key: string, formValue: unknown, readValue: unknown, said: boolean): { send: boolean; value: unknown } {
  if (has(read, key) && same(formValue, readValue)) {
    return { send: true, value: read[key] }
  }

  return { send: said || has(read, key), value: formValue }
}

function writeOutput(output: OutputForm, read: Rest): Rest {
  const written: Rest = { ...output.also }

  for (const { name, value } of output.holds) {
    if (name !== '') {
      written[name] = value
    }
  }

  const text = kept(read, 'text', output.text, shownText(read.text), output.text !== '')
  const fixed = kept(read, 'fixed', output.fixed, read.fixed === true, output.fixed)
  const ended = kept(read, 'ended_at', output.ended_at, shownText(read.ended_at), output.ended_at !== '')
  const endedAsRead = has(read, 'ended_at') && same(output.ended_at, shownText(read.ended_at))

  if (output.ended_at === '' && !endedAsRead) {
    ended.send = false
  }

  for (const [key, field] of [['text', text], ['fixed', fixed], ['ended_at', ended]] as const) {
    if (field.send) {
      written[key] = field.value
    }
  }

  if ('stored' in output.route) {
    written.route = output.route.stored
  } else if (output.route.length > 0 || has(read, 'route')) {
    written.route = has(read, 'route') && same(output.route, outputForm(read, false).route) ? read.route : output.route.map(({ node, port }) => ({ node, port }))
  }

  return written
}

/** An earlier answer as stored: the thing read itself where nothing changed. */
function writeEarlier({ read, ...output }: OutputForm): Rest {
  if (read !== undefined && same(output, outputForm(read, false))) {
    return read
  }

  return writeOutput(output, read ?? {})
}

/** The example as stored: the thing read itself where nothing changed. */
export function writeExample(example: ExampleForm): unknown {
  const untouched = (): boolean => {
    const { read: _read, ...held } = example
    const { read: _was, ...initial } = exampleForm(example.read)

    return same(held, initial)
  }

  if (example.shape === 'object' && untouched()) {
    return example.read
  }

  const written = writeOutput(example, example.read)

  if (!Array.isArray(example.earlier)) {
    written.earlier = example.earlier.stored
  } else if (example.earlier.length > 0 || has(example.read, 'earlier')) {
    written.earlier = example.earlier.map(writeEarlier)
  }

  if (example.shape === 'string' && Object.keys(written).every((key) => key === 'text')) {
    return textOrStored(example.text, example.stored)
  }

  return written
}

/** The steps an output was read with, where its route is a list of steps. */
export function storedSteps(output: OutputForm): Step[] {
  const route = output.read?.route

  return isSteps(route) ? route : []
}

/**
 * The places the example waits on. A step (`route.N`) with no node, or with no port where its node has ports, unless up
 * to it there are no more equal steps than the stored route holds. A value (`holds.N`) with no name.
 */
export function exampleWaits(example: Pick<OutputForm, 'route' | 'holds'>, graph: Graph | null, stored: Step[] = []): string[] {
  const steps = Array.isArray(example.route) ? example.route : []
  const asStored = (step: Step, index: number): boolean => {
    const same = (one: Step): boolean => one.node === step.node && one.port === step.port

    return steps.slice(0, index + 1).filter(same).length <= stored.filter(same).length
  }

  return [
    ...steps.flatMap((step, index) => (step.node === '' || (step.port === '' && portsOf(graph, step.node).length > 0 && !asStored(step, index)) ? [`route.${index}`] : [])),
    ...example.holds.flatMap((held, index) => (held.name === '' ? [`holds.${index}`] : [])),
  ]
}
