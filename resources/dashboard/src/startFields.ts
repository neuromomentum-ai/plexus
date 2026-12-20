import { ref, watch, type Ref } from 'vue'
import { ApiError, get } from './api'
import { takenWords, typeName, type InputField, type TakenLine } from './components/fields/inputFields'
import { formFieldsOf } from './runInputForm'
import type { InputTakes, TypedName } from './types'

/**
 * What a run of a flow that starts at a record or an event is given, as the form of a list draws it. A record's run is
 * given `{record, event, key, fields, changed}`, an event's `{event, fields}`; the record's or the event's name is
 * written, never asked for.
 */

/** A record's or an event's trigger: its name, the fields its registration names and, for a record, the events it listens to. */
export interface StartSource {
  kind: 'record' | 'event'
  name: string
  named: TypedName[]
  on: string[]
  /** The read of what the flow's newest kept start of the event names failed. */
  unread?: boolean
}

const fieldOf = (typed: TypedName): InputField => ({ name: typed.name, type: typed.type, list: typed.list, required: false, values: [], fields: [] })

const text = (name: string, values: string[] = []): InputField => ({ name, type: 'string', list: false, required: false, values, fields: [] })

const fieldsGroup = (named: readonly TypedName[]): InputField => ({ name: 'fields', type: 'group', list: false, required: false, values: [], fields: named.map(fieldOf) })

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

/** The record's or the event's trigger of what a version takes; null for another trigger, or one that names no source. */
export function startOf(takes: InputTakes | null | undefined): StartSource | null {
  const kind = takes?.trigger === 'trigger.record' ? 'record' : takes?.trigger === 'trigger.event' ? 'event' : null

  if (kind === null || typeof takes?.source !== 'string') {
    return null
  }

  return { kind, name: takes.source, named: takes.named, on: kind === 'record' ? takes.on : [] }
}

/** The form's fields of such a trigger, `kept` being what the newest kept start of an event names; null where nothing does. */
export function startForm(source: StartSource, kept: readonly TypedName[]): InputField[] | null {
  return source.kind === 'record' ? recordFields(source.named, source.on) : eventFields(source.named, kept)
}

/** The input with the record's or the event's name as its first key, over any the input holds. */
export function withSource(source: StartSource, input: Record<string, unknown>): Record<string, unknown> {
  const name = { [source.kind]: source.name }

  return { ...name, ...input, ...name }
}

/** The words of what a run is given in a record trigger's and an event trigger's panel. */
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

/**
 * What the panel says a run is given, and where that is read: the name first, a group's fields as `fields › {name}`.
 * `kept` is what the flow's newest kept start of an event names, null while it is read; no note is said meanwhile.
 */
export function givenLines(source: StartSource, kept: KeptRead | null): { note: string | undefined; lines: TakenLine[] } {
  const fields = startForm(source, Array.isArray(kept) ? kept : []) ?? []
  const note =
    source.kind === 'record' ? GIVEN.record : source.named.length > 0 ? GIVEN.event : kept === null ? undefined : kept === UNREAD ? `${KEPT_UNREAD.before}${source.name}${KEPT_UNREAD.after}` : fields.length > 0 ? GIVEN.kept : GIVEN.unknown

  return {
    note,
    lines: [
      { path: source.kind, words: GIVEN.always(source.name) },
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
 * The fields a form of what a version takes draws, null for a text box, and the record or event whose name it writes;
 * the source is marked `unread` where its kept fields could not be read.
 */
export function formOfTakes(takes: InputTakes | null | undefined, kept: KeptRead): { fields: InputField[] | null; source: StartSource | null } {
  const source = startOf(takes)

  if (source === null) {
    return { fields: formFieldsOf(takes), source }
  }

  return kept === UNREAD ? { fields: startForm(source, []), source: { ...source, unread: true } } : { fields: startForm(source, kept), source }
}

/** What the flow's newest kept start of the event names, where the version's trigger is an event's that names nothing; else none. */
export async function keptFor(slug: string, takes: InputTakes | null | undefined): Promise<KeptRead> {
  const source = startOf(takes)

  return source?.kind === 'event' && source.named.length === 0 ? keptFields(slug, source.name) : []
}

/** keptFor() of what a page reads, read again when that changes: null while it is read, and an earlier read's answer dropped. */
export function useKept(slug: () => string, takes: () => InputTakes | null | undefined): Ref<KeptRead | null> {
  const kept = ref<KeptRead | null>(null)

  watch(
    takes,
    async (read) => {
      kept.value = null
      const fields = await keptFor(slug(), read)

      if (takes() === read) {
        kept.value = fields
      }
    },
    { immediate: true },
  )

  return kept
}
