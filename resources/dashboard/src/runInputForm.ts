import { CHAT_TRIGGER, fieldsFrom, type InputField } from './components/fields/inputFields'
import { namesInCode, type LinePart } from './lineParts'
import { has, isObject, list, removedAt, same, strings, swapped, typedNumber, without } from './plain'

/**
 * What a run is given, as the form of a list holds it: a box's text, a choice, a list's rows or ticks, a group's own
 * fields and the items of a list of groups. A group and an item keep, in `kept`, the stored keys no field names.
 */
export type FieldState =
  | { text: string }
  | { choice: string }
  | { values: string[] }
  | { ticked: string[] }
  | { group: Record<string, FieldState>; kept?: Record<string, unknown> }
  | ItemsState
export type FormState = Record<string, FieldState>

/**
 * The items of a list of groups; `kept`, where there is one, stands beside `items` place by place. An item stored as no
 * group keeps there its whole stored value.
 */
export type ItemsState = { items: Record<string, FieldState>[]; kept?: unknown[] }

/** No choice: "Not given" of an optional field, "Choose" of a required one. */
export const NOT_GIVEN = ''

/** How the form draws a field. */
export type FieldKind = 'text' | 'number' | 'any' | 'choice' | 'values' | 'ticks' | 'group' | 'items'

export function kindOf(field: InputField): FieldKind {
  if (field.type === 'group') {
    return field.list ? 'items' : 'group'
  }

  if (field.list) {
    return field.type === 'string' && field.values.length > 0 ? 'ticks' : 'values'
  }

  if (field.type === 'boolean' || field.values.length > 0) {
    return 'choice'
  }

  return field.type === 'string' ? 'text' : field.type === 'any' ? 'any' : 'number'
}

/** The problems said of `key` or of any place under it, in a map by dot path. */
export const problemsUnder = (problems: Record<string, string[]>, key: string): string[] =>
  Object.entries(problems).flatMap(([at, lines]) => (`${at}.`.startsWith(`${key}.`) ? lines : []))

/** The problems of the field at `path`: its own, and for a list of values those of each value. */
export function problemsAt(problems: Record<string, string[]>, path: readonly string[], field: InputField): string[] {
  const key = path.join('.')
  const kind = kindOf(field)

  return Object.entries(problems).flatMap(([at, lines]) => (at === key || (kind !== 'group' && kind !== 'items' && at.startsWith(`${key}.`)) ? lines : []))
}

/** The words of a yes or no choice, by the value each stands for. */
export const YES_OR_NO: readonly { value: string; label: string }[] = [
  { value: 'true', label: 'Yes' },
  { value: 'false', label: 'No' },
]

/** What `record` holds under a field's name as its own key: never a member of its prototype, such as `toString`. */
export const ownOf = <T>(record: Record<string, T>, name: string): T | undefined => (has(record, name) ? record[name] : undefined)

/** Sets `value` under `name` as an own key of `record`, `__proto__` too, where an assignment sets the prototype. */
export function put<T>(record: Record<string, T>, name: string, value: T): void {
  Object.defineProperty(record, name, { value, writable: true, enumerable: true, configurable: true })
}

const NUMBER = /^[+-]?(?:\d+(?:[.,]\d+)?|[.,]\d+)(?:[eE][+-]?\d+)?$/

/**
 * A box's text as a number where it reads as one: a whole number's digits alone, with a minus; another number with a
 * point or a comma as its decimal mark, and its exponent. Else, and where it is too large to hold, the text as typed,
 * which the server refuses.
 */
function numberOr(text: string, whole = false): number | string {
  if (whole) {
    return typedNumber(text, true)
  }

  const trimmed = text.trim()
  const read = NUMBER.test(trimmed) ? Number(trimmed.replace(',', '.')) : NaN

  return Number.isFinite(read) ? read : text
}

function textOf(value: unknown): string {
  if (value === undefined || value === null) {
    return ''
  }

  return typeof value === 'string' ? value : typeof value === 'object' ? JSON.stringify(value) : String(value)
}

/** The stored keys of `stored` that none of `fields` names. */
function keptOf(fields: readonly InputField[], stored: Record<string, unknown>): Record<string, unknown> {
  return without(stored, fields.map((field) => field.name))
}

function fieldStateFrom(field: InputField, stored: unknown): FieldState {
  switch (kindOf(field)) {
    case 'choice':
      return { choice: field.type === 'boolean' ? (typeof stored === 'boolean' ? String(stored) : NOT_GIVEN) : typeof stored === 'string' ? stored : NOT_GIVEN }
    case 'values':
      return { values: Array.isArray(stored) ? stored.map(textOf) : [] }
    case 'ticks':
      return { ticked: strings(stored) }
    case 'group': {
      const own = isObject(stored) ? stored : {}
      const kept = keptOf(field.fields, own)

      return { group: stateFrom(field.fields, own), ...(Object.keys(kept).length > 0 ? { kept } : {}) }
    }
    case 'items': {
      const given = list(stored)
      const kept = given.map((item) => (isObject(item) ? keptOf(field.fields, item) : item))

      return {
        items: given.map((item) => stateFrom(field.fields, isObject(item) ? item : {})),
        ...(kept.some((one) => !isObject(one) || Object.keys(one).length > 0) ? { kept } : {}),
      }
    }
    default:
      return { text: textOf(stored) }
  }
}

/** The form's state for a stored input: a field it does not hold starts empty, a choice with nothing chosen. */
export function stateFrom(fields: readonly InputField[], stored: Record<string, unknown>): FormState {
  return Object.fromEntries(fields.map((field) => [field.name, fieldStateFrom(field, ownOf(stored, field.name))]))
}

/** Whether the state is one of these fields: each of them, by name, held as the form draws it, and no other. */
function fits(fields: readonly InputField[], state: FormState): boolean {
  return Object.keys(state).length === fields.length && fields.every((field) => {
    const given = ownOf(state, field.name)

    if (given === undefined || !Object.keys(fieldStateFrom(field, undefined)).every((part) => part in given)) {
      return false
    }

    return 'group' in given ? fits(field.fields, given.group) : !('items' in given) || given.items.every((item) => fits(field.fields, item))
  })
}

/** A form kept earlier: as it was `left` where its state is still one of these fields (a text's box, where none is named, has none), else made of what it would have `sent`. */
export function leftOrSent<T>(fields: readonly InputField[] | null, state: FormState, left: () => T, sent: () => T): T {
  return (fields === null ? Object.keys(state).length === 0 : fits(fields, state)) ? left() : sent()
}

/** The fields the person changed, by what they give `now` and gave as read: a field changed and changed back is no edit. */
export const changedStill = (touched: string[], now: unknown, asRead: unknown): string[] => (same(now, asRead) ? [] : touched)

/** Whether a box, a choice, a list or the fields of a group or an item are left empty, with no kept key. */
function blank(fields: readonly InputField[], state: FormState, kept: Record<string, unknown> = {}): boolean {
  return Object.keys(kept).length === 0 && fields.every((field) => {
    const given = ownOf(state, field.name)

    if (given === undefined) {
      return true
    }

    if ('text' in given) {
      return (kindOf(field) === 'text' ? given.text : given.text.trim()) === ''
    }

    if ('choice' in given) {
      return given.choice === NOT_GIVEN
    }

    if ('values' in given || 'ticked' in given) {
      return ('values' in given ? given.values : given.ticked).length === 0
    }

    return 'group' in given ? blank(field.fields, given.group, given.kept) : given.items.every((item, at) => itemOf(field.fields, item, given.kept?.[at]) === undefined)
  })
}

/** What the run is given for a field; undefined where it is given nothing. */
function valueOf(field: InputField, state: FieldState | undefined): unknown {
  const kind = kindOf(field)
  const given = state ?? fieldStateFrom(field, undefined)

  if ('text' in given) {
    if (kind === 'text') {
      return given.text === '' && field.chatText !== true ? undefined : given.text
    }

    return given.text.trim() === '' ? undefined : numberOr(given.text, field.type === 'integer')
  }

  if ('choice' in given) {
    if (given.choice === NOT_GIVEN) {
      return undefined
    }

    return field.type === 'boolean' ? (given.choice === 'true' ? true : given.choice === 'false' ? false : given.choice) : given.choice
  }

  if ('values' in given) {
    if (given.values.length === 0) {
      return field.required ? [] : undefined
    }

    return given.values.map((value) => (field.type === 'string' ? value : field.type === 'boolean' ? (value === 'true' ? true : value === 'false' ? false : value) : numberOr(value, field.type === 'integer')))
  }

  if ('ticked' in given) {
    return [...given.ticked]
  }

  if ('group' in given) {
    return blank(field.fields, given.group, given.kept) && !field.required ? undefined : objectFrom(field.fields, given.group, given.kept ?? {})
  }

  const items = given.items.flatMap((item, at) => {
    const value = itemOf(field.fields, item, given.kept?.[at])

    return value === undefined ? [] : [value]
  })

  return items.length === 0 && !field.required ? undefined : items
}

/**
 * What the run is given for an item; undefined for an item left empty. An item stored as no group goes as stored while
 * its fields are left empty, so the server refuses it.
 */
function itemOf(fields: readonly InputField[], item: FormState, kept: unknown): unknown {
  if (kept !== undefined && !isObject(kept)) {
    return blank(fields, item) ? kept : objectFrom(fields, item, {})
  }

  const own = isObject(kept) ? kept : {}

  return blank(fields, item, own) ? undefined : objectFrom(fields, item, own)
}

/** The fields' values, then the stored keys no field names, as they were. */
function objectFrom(fields: readonly InputField[], state: FormState, kept: Record<string, unknown>): Record<string, unknown> {
  const written: Record<string, unknown> = {}

  for (const field of fields) {
    const value = valueOf(field, ownOf(state, field.name))

    if (value !== undefined) {
      put(written, field.name, value)
    }
  }

  return { ...written, ...keptOf(fields, kept) }
}

/** What the run is given for the form's state; every key of `stored` that no field names goes with it as it was. */
export function inputFrom(fields: readonly InputField[], state: FormState, stored: Record<string, unknown> = {}): Record<string, unknown> {
  return objectFrom(fields, state, stored)
}

/** Whether each item stands where it stood: none of them is another's state moved to its place. */
const inPlace = (was: readonly FormState[], now: readonly FormState[]): boolean =>
  was.length === now.length && now.every((item, at) => same(item, was[at]) || !was.some((other, place) => place !== at && same(other, item)))

/** The paths whose state changed: inside a group, and inside an item kept in place, each field's own; else the field's name. */
export function changedPaths(before: FormState, after: FormState, prefix = ''): string[] {
  return Object.keys(after).flatMap((name) => {
    const was = ownOf(before, name)
    const now = ownOf(after, name)
    const path = `${prefix}${name}`

    if (same(was, now)) {
      return []
    }

    if (was !== undefined && now !== undefined && 'group' in was && 'group' in now) {
      return changedPaths(was.group, now.group, `${path}.`)
    }

    if (was !== undefined && now !== undefined && 'items' in was && 'items' in now && inPlace(was.items, now.items)) {
      return now.items.flatMap((item, at) => changedPaths(was.items[at]!, item, `${path}.${at}.`))
    }

    return [path]
  })
}

/** `written` with each field the person has not touched, judged by path, as `read` holds it. */
export function untouchedAsRead(fields: readonly InputField[], written: Record<string, unknown>, read: Record<string, unknown>, touched: readonly string[], prefix = ''): void {
  for (const field of fields) {
    const path = `${prefix}${field.name}`
    const inside = touched.filter((one) => one.startsWith(`${path}.`))
    const now = ownOf(written, field.name)
    const was = ownOf(read, field.name)

    if (touched.includes(path)) {
      continue
    }

    if (inside.length === 0) {
      if (has(read, field.name)) {
        put(written, field.name, was)
      } else {
        delete written[field.name]
      }
    } else if (!field.list && isObject(now) && isObject(was)) {
      untouchedAsRead(field.fields, now, was, touched, `${path}.`)
    } else if (field.list && Array.isArray(now) && Array.isArray(was) && now.length === was.length) {
      now.forEach((item, at) => {
        const own = `${path}.${at}.`

        if (!touched.some((one) => one.startsWith(own))) {
          now[at] = was[at]
        } else if (isObject(item) && isObject(was[at])) {
          untouchedAsRead(field.fields, item, was[at], touched, own)
        }
      })
    }
  }
}

/** The paths of the stored keys no field names, inside a group and an item too, in the order they are stored. */
export function unshown(fields: readonly InputField[], stored: Record<string, unknown>, prefix = ''): string[] {
  const named = new Map(fields.map((field) => [field.name, field]))

  return Object.entries(stored).flatMap(([key, value]) => {
    const field = named.get(key)

    if (field === undefined) {
      return [`${prefix}${key}`]
    }

    if (field.type !== 'group') {
      return []
    }

    if (!field.list) {
      return isObject(value) ? unshown(field.fields, value, `${prefix}${key}.`) : []
    }

    return Array.isArray(value) ? value.flatMap((item, at) => (isObject(item) ? unshown(field.fields, item, `${prefix}${key}.${at}.`) : [])) : []
  })
}

/** The items with an empty one after them. */
export function itemAdded(field: InputField, state: ItemsState): ItemsState {
  const empty = stateFrom(field.fields, {})

  return { items: [...state.items, empty], ...(state.kept !== undefined ? { kept: [...state.kept, {}] } : {}) }
}

/** The items with the one at `index` moved by one place, its kept keys with it; the same items where it cannot move. */
export function itemMoved(state: ItemsState, index: number, by: -1 | 1): ItemsState {
  const target = index + by

  if (target < 0 || target >= state.items.length) {
    return state
  }

  return { items: swapped(state.items, index, by), ...(state.kept !== undefined ? { kept: swapped(state.kept, index, by) } : {}) }
}

/** The items without the one at `index`, nor its kept keys. */
export function itemRemoved(state: ItemsState, index: number): ItemsState {
  return { items: removedAt(state.items, index), ...(state.kept !== undefined ? { kept: removedAt(state.kept, index) } : {}) }
}

/**
 * Whether a problem's path names a place the form draws: a field, a list's value, a group's field, an item or an
 * item's field. A problem of no such place is said below the form.
 */
export function placed(fields: readonly InputField[], state: FormState, path: string): boolean {
  const [name, ...rest] = path.split('.')
  const field = fields.find((one) => one.name === name)

  if (field === undefined) {
    return false
  }

  const kind = kindOf(field)

  if (rest.length === 0 || (kind !== 'group' && kind !== 'items')) {
    return true
  }

  const given = ownOf(state, field.name)

  if (kind === 'group') {
    return given !== undefined && 'group' in given && placed(field.fields, given.group, rest.join('.'))
  }

  const at = Number(rest[0])
  const items = given !== undefined && 'items' in given ? given.items : []

  return /^\d+$/.test(rest[0]!) && at < items.length && (rest.length === 1 || placed(field.fields, items[at]!, rest.slice(1).join('.')))
}

/** The other keys' line, under a text box or a form that does not show every key the run is given. */
export const ALSO_GIVEN = { before: 'The run is also given ', box: ', which this box does not show.', form: ', which this form does not show.' }

/** The line naming `keys`, each in the code face; null for no key. */
export function alsoGivenParts(keys: readonly string[], place: 'box' | 'form'): LinePart[] | null {
  return keys.length === 0 ? null : [ALSO_GIVEN.before, ...namesInCode(keys), ALSO_GIVEN[place]]
}

/**
 * The fields a form draws for what a version takes, a chat trigger's own text marked; null where it names none or they
 * cannot be read, and a text box is drawn.
 */
export function formFieldsOf(takes: { fields: unknown[] | null; trigger?: string | null } | null | undefined): InputField[] | null {
  const fields = takes === null || takes === undefined || takes.fields === null ? null : fieldsFrom(takes.fields)

  if (fields === null || fields.length === 0) {
    return null
  }

  return takes!.trigger === CHAT_TRIGGER && fields[0]!.name === 'text' ? [{ ...fields[0]!, chatText: true }, ...fields.slice(1)] : fields
}
