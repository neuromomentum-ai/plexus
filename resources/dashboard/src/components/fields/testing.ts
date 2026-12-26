import { press } from '../../testing'
import type { InputField } from './inputFields'
import type { Field, TypedName } from '../../types'

export const WHEN: Field = { key: 'when', label: 'Conditions', kind: 'conditions', help: 'At most ten, all of which must hold. With none, every event counts.' }

/** An order: an id that is a whole number, a status that is a text, a total whose type is not named. */
export const ORDER: TypedName[] = [
  { name: 'id', type: 'integer', list: false },
  { name: 'status', type: 'string', list: false },
  { name: 'total', type: 'any', list: false },
]

export const compareOf = (within: ParentNode): HTMLSelectElement => within.querySelector<HTMLSelectElement>('select[aria-label="How it is compared"]')!

export const valueRowOf = (within: ParentNode, at = -1): HTMLElement => [...within.querySelectorAll<HTMLElement>('[data-row]')].at(at)!

export const COMPARE_SENTENCES = ['Type the text to compare with.', 'This is not a number.', 'Choose yes or no.']

export const fieldsets = (root: HTMLElement): HTMLFieldSetElement[] => [...root.querySelectorAll('fieldset')]

export const DURATION_LIMIT: Field = { key: 'limit', label: 'Limit', kind: 'duration', units: ['hour', 'day'] }

export const MODEL: Field = { key: 'model', label: 'Model', kind: 'choice', options: 'models' }

export const inputField = (name: string, more: Partial<InputField> = {}): InputField => ({ name, type: 'string', list: false, required: false, values: [], fields: [], ...more })

/** The fields of "Run tenders now". */
export const TENDERS = [
  inputField('notice', { type: 'group', required: true, fields: [inputField('title', { required: true }), inputField('value', { type: 'number' }), inputField('above_threshold', { type: 'boolean' })] }),
  inputField('documents', { list: true }),
]

export const fieldsetAt = (root: HTMLElement, at: number): HTMLFieldSetElement => fieldsets(root).at(at)!

export type Step = (root: HTMLElement) => Promise<void>

export const valueAdded: Step = (root) => press(fieldsetAt(root, -1), 'Add a value')

/** The four texts of a mail, as the registry hands them with each mailbox. */
export const MAIL_FIELDS: TypedName[] = ['from', 'to', 'subject', 'text'].map((name) => ({ name, type: 'string', list: false }))

/** What the four are filled with in a test. */
export const MAIL = { from: 'anna@example.com', to: 'support@example.com', subject: 'Invoice 1042 is wrong', text: 'It lists two chairs.' }
