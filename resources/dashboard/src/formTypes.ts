/** The types of a type's form, as the registry gives them (`Node::form()`, `says()` and `sections()`). */

/** The names a choice or a list of names may draw from. */
export type OptionSource = 'models' | 'tools' | 'guards' | 'histories' | 'knowledge' | 'skills' | 'records' | 'events' | 'mailboxes' | 'providers' | 'classes' | 'flows'

/** One setting of a node type, as `Node::form()` describes it. */
export interface Field {
  key: string
  label: string
  kind: 'text' | 'long_text' | 'number' | 'choice' | 'names' | 'toggle' | 'json' | 'schema' | 'fields' | 'arguments' | 'values' | 'cases' | 'conditions' | 'list' | 'duration' | 'pattern' | 'node' | 'port' | 'group' | 'rows' | 'classes' | 'returns' | 'given' | 'shaped' | 'value'
  help?: string
  /** Only on a `choice` and on `names`: a source's name, a fixed list of values, or values with their labels. */
  options?: OptionSource | string[] | Record<string, string>
  /** Only when `options` is a source: values offered beside the source's names, as a list or with labels. */
  also?: string[] | Record<string, string>
  /** Only on a `long_text` whose text is a template, which takes values. */
  template?: true
  /** Beside `template`, the template the node reads when the setting is left empty; on a `choice`, the value it stands on then. */
  default?: string
  /** On a `list`, `pattern` when each row is a pattern; on a `port`, the key of the `node` field whose node's ports it offers; on `returns`, the key of the flow whose fields are ticked. */
  of?: string
  /** Only on a `duration`: the units offered. */
  units?: ('minute' | 'hour' | 'day')[]
  /** Only on a `node`: the node types it offers. */
  types?: string[]
  /** Only on a `node`: the words of choosing no node. */
  none?: string
  /** A field that must be filled. */
  required?: true
  /** Only on a `group` and on `rows`: the fields each holds. */
  fields?: Field[]
  /** Only on a `list` and on `rows`: the words of the button that adds a row. */
  add?: string
  /** Only on a `value`: a list is taken and no other value. */
  only?: 'list'
  /** Only on a `value`: what is offered is what the loop gives an item and what its steps give. */
  from?: 'loop'
  /** The name of the group of `sections()` the field stands in. */
  section?: string
  /** What holds when the field is left empty, where a line may say it. */
  when_empty?: string | number
}

/** A group of a type's form, as `sections()` gives it; `when_empty` is what it says closed with nothing set. */
export interface Section {
  name: string
  title: string
  says: string
  when_empty?: string
}

export interface RegistryNode {
  type: string
  trigger: boolean
  calls_model: boolean
  form: Field[]
  /** The fields of what a failed step does, those the type shows; absent from an older server. */
  failure?: Field[]
  /** What the step does, in a sentence; null for a type that says none, absent from an older server. */
  says?: string | null
  /** The groups of the form; absent from an older server. */
  sections?: Section[]
}

