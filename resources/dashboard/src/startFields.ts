import type { Ref } from 'vue'
import { ApiError, get } from './api'
import { takenWords, typeName, type InputField, type TakenLine } from './components/fields/inputFields'
import { SOURCES, sourceKey, type SourceKind } from './graph/listens'
import { useLatest } from './latest'
import { formFieldsOf } from './runInputForm'
import type { InputTakes, ReturnedType, TypedName } from './types'

/**
 * What a run of a flow that starts at a record, an event, the end of a flow's run or a mail is given, as the form of a
 * list draws it: `{record, event, key, fields, changed}`, `{event, fields}`, `{flow, run, status, failure, fields}` or
 * `{mailbox, fields}`. The name of the source is written, never asked for.
 */

/**
 * What a version that starts at a record, an event, a flow's end or a mail listens to: its name, the fields that go into
 * a run, a flow's by their paths, and the record's events or the flow's endings.
 */
export interface StartSource {
  kind: SourceKind
  name: string
  named: TypedName[]
  on: string[]
  /** The read of what the flow's newest kept start of the event names failed. */
  unread?: boolean
}

/** A record, an event or a mailbox as the application registers it. */
export type RegisteredSource = StartSource & { kind: 'record' | 'event' | 'mail' }

/** A flow trigger: the flow it names, the ticked fields by their paths, a group among them, and the endings it listens to. */
export interface FlowSource {
  kind: 'flow'
  name: string
  named: { name: string; type: ReturnedType; list: boolean }[]
  on: string[]
  /** What the flow returns is being read: the types of the ticked fields are not known yet. */
  reading: boolean
}

/** What a trigger's panel shows as chosen. */
export type PanelSource = RegisteredSource | FlowSource

const fieldOf = (typed: FlowSource['named'][number]): InputField => ({ name: typed.name, type: typed.type, list: typed.list, required: false, values: [], fields: [] })

const text = (name: string, values: string[] = []): InputField => ({ name, type: 'string', list: false, required: false, values, fields: [] })

const group = (name: string, fields: InputField[]): InputField => ({ name, type: 'group', list: false, required: false, values: [], fields })

const fieldsGroup = (named: readonly TypedName[]): InputField => group('fields', named.map(fieldOf))

export function recordFields(named: readonly TypedName[], on: readonly string[]): InputField[] {
  return [
    text('event', [...on]),
    text('key'),
    fieldsGroup(named),
    { ...text('changed', named.map((field) => field.name)), list: true },
  ]
}

/** The fields the registration names where it names any, else those of the newest kept start; null for neither. */
export function eventFields(holds: readonly TypedName[], kept: readonly TypedName[]): InputField[] | null {
  const named = holds.length > 0 ? holds : kept

  return named.length === 0 ? null : [fieldsGroup(named)]
}

/** What a run is given of the run that ended, beside its fields. */
const endedFields = (on: readonly string[]): InputField[] => [{ ...text('run'), type: 'integer' }, text('status', [...on]), text('failure')]

/** Fields by their paths, as a run holds them: a path's names but the last are groups. */
function nested(named: readonly TypedName[]): InputField[] {
  const fields: InputField[] = []

  for (const typed of named) {
    const names = typed.name.split('.')
    const last = names.pop()!
    let among = fields

    for (const name of names) {
      const held = among.find((field) => field.name === name) ?? group(name, [])

      if (!among.includes(held)) {
        among.push(held)
      }

      among = held.fields
    }

    among.push(fieldOf({ ...typed, name: last }))
  }

  return fields
}

/** The source of what a version takes; null for a trigger that does not listen, or one that names no source. */
export function startOf(takes: InputTakes | null | undefined): StartSource | null {
  const kind = SOURCES[takes?.trigger ?? '']?.kind

  if (kind === undefined || typeof takes?.source !== 'string') {
    return null
  }

  return { kind, name: takes.source, named: takes.named, on: kind === 'event' ? [] : takes.on }
}

/** The form's fields of such a trigger, `kept` being what the newest kept start of an event names; null where nothing does. */
export function startForm(source: StartSource, kept: readonly TypedName[]): InputField[] | null {
  switch (source.kind) {
    case 'record':
      return recordFields(source.named, source.on)
    case 'event':
      return eventFields(source.named, kept)
    case 'flow':
      return [...endedFields(source.on), group('fields', nested(source.named))]
    case 'mail':
      return [fieldsGroup(source.named)]
  }
}

/** The input with the name of its source as its first key, over any the input holds. */
export function withSource(source: StartSource, input: Record<string, unknown>): Record<string, unknown> {
  const name = { [sourceKey(source.kind)]: source.name }

  return { ...name, ...input, ...name }
}

/** The words of what a run is given in the panel of a trigger that listens. */
export const GIVEN = {
  heading: 'What a run is given',
  record: 'Named where your application registers the record, and read here.',
  event: 'Named where your application registers the event, and read here.',
  kept: 'Read from the newest start this flow has kept.',
  unknown: 'Nothing says which fields it holds yet.',
  always: (name: string): string => `Text, always ${name}`,
}

/** A field's line in such a panel: a list's values are what is ticked among, and not said. */
const lineOf = (field: InputField, path: string): TakenLine => ({ path, words: field.list ? typeName(field.type, true) : takenWords(field) })

/** What a run started at the end of a flow's run is given: a ticked field by its whole path, none while they are read. */
const flowLines = ({ name, named, on, reading }: FlowSource): TakenLine[] => [
  { path: 'flow', words: GIVEN.always(name) },
  ...endedFields(on).map((field) => lineOf(field, field.name)),
  ...(reading ? [] : named.map((typed) => lineOf(fieldOf(typed), ['fields', ...typed.name.split('.')].join(' › ')))),
]

/**
 * What the panel says a run is given, and where that is read: the name first, a group's fields as `fields › {name}`.
 * `kept` is what the flow's newest kept start of an event names, null while it is read; no note is said meanwhile.
 */
export function givenLines(source: PanelSource, kept: KeptRead | null): { note: string | undefined; lines: TakenLine[] } {
  if (source.kind === 'flow') {
    return { note: undefined, lines: flowLines(source) }
  }

  const fields = startForm(source, Array.isArray(kept) ? kept : []) ?? []
  const eventNote = (): string | undefined =>
    source.named.length > 0 ? GIVEN.event : kept === null ? undefined : kept === UNREAD ? `${KEPT_UNREAD.before}${source.name}${KEPT_UNREAD.after}` : fields.length > 0 ? GIVEN.kept : GIVEN.unknown
  // A mail's four fields are the same for every mailbox, so nothing is said of where they are named.
  const note = source.kind === 'record' ? GIVEN.record : source.kind === 'mail' ? undefined : eventNote()

  return {
    note,
    lines: [
      { path: sourceKey(source.kind), words: GIVEN.always(source.name) },
      ...fields.flatMap((field) => (field.type === 'group' ? field.fields.map((inner) => lineOf(inner, `${field.name} › ${inner.name}`)) : [lineOf(field, field.name)])),
    ],
  }
}

/** A read of what the flow's newest kept start names that failed otherwise than by a refusal or a missing flow. */
export const UNREAD = 'unread'

/** What the flow's newest kept start of an event names, or UNREAD. */
export type KeptRead = TypedName[] | typeof UNREAD

/** The names and types of the fields of the newest start the flow kept of the event; none where it kept none or the read is refused. */
export async function keptFields(slug: string, event: string): Promise<KeptRead> {
  try {
    const answer = await get<{ fields?: unknown }>(`flows/${encodeURIComponent(slug)}/event-fields/${encodeURIComponent(event)}`)

    return Array.isArray(answer.fields) ? (answer.fields as TypedName[]) : []
  } catch (error) {
    return error instanceof ApiError && (error.status === 403 || error.status === 404) ? [] : UNREAD
  }
}

/** What "Run now" says in the place of its form where nothing names the fields of the event, split at the event's name. */
export const NOTHING_NAMED = {
  before: 'Nothing says which fields the event ',
  after: " holds: your application's code does not name them, and none has been caught yet. Name them where the event is registered, or run this once one has been caught.",
}

/**
 * What Run now, a case's turn and the event trigger's panel say where the read of the event's kept fields failed, split
 * at the event's name.
 */
export const KEPT_UNREAD = { before: 'The fields of the event ', after: ' could not be read: try once more, or reload the page.' }

/**
 * The fields a form of what a version takes draws, null for a text box, and the source whose name it
 * writes; the source is marked `unread` where its kept fields could not be read.
 */
export function formOfTakes(takes: InputTakes | null | undefined, kept: KeptRead): { fields: InputField[] | null; source: StartSource | null } {
  const source = startOf(takes)

  if (source === null) {
    return { fields: formFieldsOf(takes), source }
  }

  return kept === UNREAD ? { fields: startForm(source, []), source: { ...source, unread: true } } : { fields: startForm(source, kept), source }
}

/** The field a run is given by a version that names none. */
const TEXT: InputField = text('text')

/**
 * formOfTakes() as rows to read or to write: the one text where the version names no field, and none, `unshown`, where
 * it names fields that rows cannot draw.
 */
export function rowsOfTakes(takes: InputTakes, kept: KeptRead): ReturnType<typeof formOfTakes> & { from: 'version' | 'text' | 'unshown' } {
  const form = formOfTakes(takes, kept)

  if (form.fields !== null || form.source !== null) {
    return { ...form, from: 'version' }
  }

  return (takes.fields ?? []).length > 0 ? { ...form, from: 'unshown' } : { ...form, fields: [TEXT], from: 'text' }
}

/** What stands in the place of the rows of an `unshown` version. */
export const unshownWords = (version: number, flow: string): string => `This form cannot show the fields version ${version} of ${flow} names.`

/** The event whose newest kept start is read: one whose registration names no fields; null for any other source. */
const unnamedEvent = (source: StartSource | FlowSource | null): string | null => (source?.kind === 'event' && source.named.length === 0 ? source.name : null)

/** What the flow's newest kept start of the event names, where the version's trigger is an event's that names nothing; else none. */
export async function keptFor(slug: string, takes: InputTakes | null | undefined): Promise<KeptRead> {
  const event = unnamedEvent(startOf(takes))

  return event === null ? [] : keptFields(slug, event)
}

/** keptFor() of what a page reads, read again when that changes: null while it is read. */
export const useKept = (slug: () => string, takes: () => InputTakes | null | undefined): Ref<KeptRead | null> => useLatest(takes, (read) => keptFor(slug(), read))

/** The same of the event a trigger's panel shows as chosen; null for any other source too, and with no slug. */
export const useKeptOf = (slug: () => string | undefined, source: () => PanelSource | null): Ref<KeptRead | null> =>
  useLatest(
    () => (slug() === undefined ? null : unnamedEvent(source())),
    (event) => (event === null ? null : keptFields(slug()!, event)),
  )
