import { describe, expect, it } from 'vitest'
import { keptText, partOfCheck, partOfJudge, partOfNode } from './keptText'
import { inputField } from './testing'
import { BAD_INPUT, heldText } from './unsent'
import type { Field, Registry } from '../../types'

const registry = { nodes: [{ type: 't', form: [{ key: 'kind', label: 'Kind', kind: 'text' }, { key: 'limits', label: 'Limits', kind: 'group', fields: [{ key: 'most', label: 'Most', kind: 'text' }] }] }], model_details: [{ model: 'm', provider: null, temperature: 2, by_sdk: false, off: false }], model_settings: [{ key: 'seed', label: 'Seed', kind: 'number', path: ['seed'], models: ['m'] }] } as unknown as Registry
const node = { id: 'a', type: 't', config: { model: 'm' } }
const CALLED = [inputField('order', { type: 'integer' }), inputField('notice', { type: 'group', fields: [inputField('title', { type: 'number' })] })]
const gone = (name: string): string => `This node no longer has the field "${name}". You had typed:`

describe('keptText', () => {
  // Fails without: a text without a box named as a person knows it, a field that still stands by its label, and shown as typed with none of what the page keeps beside it.
  it.each<[string, string, string, string | null]>([
    ['temperature', '3', gone('temperature'), '3'],
    ['model-settings--field-1', '3', gone('temperature'), '3'],
    ['model-settings--setting-top_k', '900', gone('top_k'), '900'],
    ['others', '["a", "b"', 'The field "Other settings" does not show this text now. You had typed:', '["a", "b"'],
    ['retries', BAD_INPUT, 'This node no longer has the field "retries". You had typed something that is not a number.', null],
    ['wait', heldText(['0', 'hour']), gone('wait'), '0 hour'],
    ['wait', heldText([BAD_INPUT, 'hour']), 'This node no longer has the field "wait". You had typed something that is not a number.', null],
    ['steps', heldText([{ item: { say: 'hello', key: 1 }, start: {}, added: true }]), gone('steps'), '[\n  {\n    "say": "hello",\n    "key": 1\n  }\n]'],
    ['steps--row-1--field-price', '3', gone('steps › item 2 › price'), '3'],
    ['cases-0-value', heldText(['number', 'ten', '', true]), gone('cases › item 1'), 'ten'],
    ['guard-options--options--option-0-value', '3', gone('most'), '3'],
    ['guard-options--options--option-4-value', '3', gone('option 5'), '3'],
    ['limits--field-least', '3', gone('Limits › least'), '3'],
    ['limits--field-most', '3', 'The field "Limits › Most" does not show this text now. You had typed:', '3'],
    ['kind', '3', 'The field "Kind" does not show this text now. You had typed:', '3'],
    ['model-settings--setting-seed', '3', 'The field "Seed" does not show this text now. You had typed:', '3'],
  ])('says %s and %j', (path, text, sentence, typed) => {
    const beside = new Map([['guard-options--options', heldText([{ key: 0, name: 'most', kind: 'Number', added: true }])]])

    expect(keptText(path, text, beside, partOfNode(node, registry))).toMatchObject({ sentence, typed })
  })

  // Fails without: the sentence naming the check or the judge, and their own paths read to the field they lead to.
  it.each<[string, string, string]>([
    ['-field-least', 'check', 'This check no longer has the field "least".'],
    ['-field-most', 'check', 'The field "Most" does not show this text now.'],
    ['-field-steps--row-1--field-price', 'check', 'This check no longer has the field "steps › item 2 › price".'],
    ['-options--option-0-value', 'check', 'This check no longer has the field "own".'],
    ['settings--setting-top_k', 'judge', 'The judge no longer has the field "top_k".'],
    ['settings--setting-seed', 'judge', 'The field "Seed" does not show this text now.'],
    ['temperature', 'judge', 'The field "Temperature" does not show this text now.'],
    ['max_tokens', 'judge', 'The field "Max tokens" does not show this text now.'],
    ['timeout', 'judge', 'The judge no longer has the field "timeout".'],
  ])('says %s of a %s', (path, whose, sentence) => {
    const beside = new Map([['-options', heldText([{ key: 0, name: 'own', kind: 'Number', added: true }])]])
    const check = partOfCheck([{ key: 'most', label: 'Most', kind: 'number' }], false)
    const judge = partOfJudge([{ key: 'max_tokens', label: 'Max tokens', kind: 'number' }], 'm', registry)

    expect(keptText(path, '3', beside, whose === 'check' ? check : judge).sentence).toBe(`${sentence} You had typed:`)
  })

  // Fails without: the key in the place of a label that is an empty text, of a field and of one inside it.
  it.each([['bare', 'bare'], ['set--field-in', 'set › in']])('names %s, whose label is empty, by its key', (path, name) => {
    const form: Field[] = [{ key: 'bare', label: '', kind: 'number' }, { key: 'set', label: '', kind: 'group', fields: [{ key: 'in', label: '', kind: 'number' }] }]

    expect(keptText(`-field-${path}`, '3', new Map(), partOfCheck(form, false)).sentence).toBe(`The field "${name}" does not show this text now. You had typed:`)
  })

  // Fails without: the names under a sub-flow's input looked for in the fields its called version takes, a level a part, or a name called gone while no version is read.
  it.each<[string, string, string]>([
    ['order', 'a version', 'The field "Input › order" does not show this text now.'],
    ['notice--field-title', 'a version', 'The field "Input › notice › title" does not show this text now.'],
    ['total', 'a version', 'This node no longer has the field "Input › total".'],
    ['notice--field-city', 'a version', 'This node no longer has the field "Input › notice › city".'],
    ['notice--field-city', 'no version', 'The field "Input › notice › city" does not show this text now.'],
  ])('names the field %s of what a sub-flow gives, with %s read', (path, read, sentence) => {
    const part = partOfNode({ type: 'subflow', config: {} }, { nodes: [{ type: 'subflow', form: [{ key: 'input', label: 'Input', kind: 'given' }] }] } as unknown as Registry, read === 'a version' ? CALLED : null)

    expect(keptText(`input--field-${path}`, '12x', new Map(), part).sentence).toBe(`${sentence} You had typed:`)
  })

  // Fails without: a setting of the judge left unsaid to be gone while the settings of the models could not be read.
  it('says of no setting that it is gone while the models are not read', () => {
    expect(keptText('settings--setting-seed', '3', new Map(), partOfJudge([], 'm', null)).sentence).toBe('The field "seed" does not show this text now. You had typed:')
  })

  // Fails without: the rows of an option, a class or a field shown without the keys the page gives them.
  it('shows held rows without the marks of the page', () => {
    const rows = heldText([{ key: 4, name: 'a', labels: [{ name: 'x', meaning: '', back: 'x' }], fields: [{ key: 5, name: 'b', fields: [] }], added: true }])

    expect(JSON.parse(keptText('k', rows, new Map(), partOfNode(node, registry)).typed!)).toEqual([{ name: 'a', labels: [{ name: 'x', meaning: '' }], fields: [{ name: 'b', fields: [] }] }])
  })
})
