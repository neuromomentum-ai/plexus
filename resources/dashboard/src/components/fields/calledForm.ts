import { computed, type ComputedRef } from 'vue'
import { formOfTakes, UNREAD, useKept, type StartSource } from '../../startFields'
import type { NodeCall } from '../../types'
import type { InputField } from './inputFields'
import { keepIfSame } from './values'

/** What a called flow's version takes, as the form of a sub-flow node's `input` draws it. */
export interface CalledForm {
  flow: string
  version: number
  /** The fields to draw, one text where the version names none; null where nothing names those of its event, they are being read, or the form cannot show them. */
  fields: InputField[] | null
  /** The record, the event, the flow or the mailbox whose name the run is given. */
  source: StartSource | null
  /** Where the fields come from: the version, no field named by it, fields it names that the form cannot show, the newest start the called flow kept, or a read under way. */
  from: 'version' | 'text' | 'unshown' | 'kept' | 'reading'
}

/** The fields the called version says it takes; null where it says none, as while they are read, and where a kept start infers them. */
export const fieldsSaid = (called: CalledForm | null): InputField[] | null => (called === null || called.from === 'kept' ? null : called.fields)

/** What is said of a filled field the called version does not name; null where it does not say its fields. */
export const notTakenWords = (called: CalledForm | null): string | null => (fieldsSaid(called) === null ? null : `Version ${called!.version} of ${called!.flow} does not take it.`)

/** The field a run is given by a version that names none. */
const TEXT: InputField = { name: 'text', type: 'string', list: false, required: false, values: [], fields: [] }

/** The form of what a node's call takes, the same for as long as the call says the same; null with no version to name. */
export function useCalledForm(call: () => NodeCall | undefined): ComputedRef<CalledForm | null> {
  let before: { slug: string; flow: string; version: number; takes: NonNullable<NodeCall['takes']> } | null = null

  const held = computed(() => {
    const { flow = null, version = null, takes = null } = call() ?? {}

    before = flow === null || version === null || takes === null ? null : keepIfSame(before, { slug: flow.slug, flow: flow.name, version: version.number, takes })

    return before
  })

  const kept = useKept(
    () => held.value?.slug ?? '',
    () => held.value?.takes,
  )

  return computed(() => {
    if (held.value === null) {
      return null
    }

    const { flow, version, takes } = held.value
    const { fields, source } = formOfTakes(takes, kept.value ?? [])

    if (source === null) {
      const named = (takes.fields ?? []).length > 0

      return { flow, version, fields: fields ?? (named ? null : [TEXT]), source, from: fields !== null ? 'version' : named ? 'unshown' : 'text' }
    }

    const unnamed = source.kind === 'event' && source.named.length === 0
    const from = !unnamed ? 'version' : kept.value === null ? 'reading' : 'kept'

    return { flow, version, fields: from === 'kept' && kept.value === UNREAD ? null : fields, source, from }
  })
}
