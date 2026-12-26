import { isObject } from '../plain'

/** The only form of an entry of a sub-flow's `input` that is no text, with what it holds; null where it has none. */
export function entryForm(entry: unknown): { form: 'path' | 'value' | 'fields'; held: unknown } | null {
  const [form, ...others] = isObject(entry) ? Object.keys(entry) : []

  return others.length === 0 && (form === 'path' || form === 'value' || form === 'fields') ? { form, held: (entry as Record<string, unknown>)[form] } : null
}
