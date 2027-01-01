import { FROM_LIBRARY, GONE_FROM_LIBRARY, stringValues } from './knowledge/words'
import { CANNOT_BE_USED, NOT_IN_LIBRARY } from './skills/words'
import type { Field, GraphEdge, GraphNode, HeldBase, Registry, RegistryNode, Section } from './types'
import { compare, isObject, isStrings } from './plain'

export interface Option {
  value: string
  label: string
}

/** What a field's choices are drawn from: the registry (once it has arrived), the version's knowledge and skills, and the graph itself. */
export interface OptionContext {
  registry: Registry | null
  knowledge: string[]
  skills: string[]
  /** The version's skills, with how each copy stands to the library: a name the library lists and cannot use is said so. */
  heldSkills?: readonly { name: string; library: string }[]
  /** What the open version holds of each knowledge base, with how its copy stands to the library: the labels of its names. */
  heldKnowledge?: readonly HeldBase[]
  /** The graph as the canvas holds it: its edges where the caller gives them. */
  graph: { nodes: GraphNode[]; edges?: GraphEdge[] }
  /** Where a field of the kind `node` stands: the heading and the words of a stored id the graph lacks, and whether the output nodes come first. */
  places?: { stored: string; lacking: string; outputsFirst: boolean }
  /** The node's config as the form holds it: a choice of the node's own classes reads them here. */
  config?: Record<string, unknown>
}

const nodeOf = (registry: Registry | null, type: string): RegistryNode | undefined =>
  registry?.nodes.find((node) => node.type === type)

/** The form of a node type; none for a type the registry does not hold (a host's, or before it has arrived). */
export function fieldsOf(registry: Registry | null, type: string): Field[] {
  return nodeOf(registry, type)?.form ?? []
}

/** The fields of what a failed step of a type does; none for a type the registry does not hold. */
export function failureFieldsOf(registry: Registry | null, type: string): Field[] {
  return nodeOf(registry, type)?.failure ?? []
}

/** What a type says it does; null for a type that says nothing or that the registry does not hold. */
export function saysOf(registry: Registry | null, type: string): string | null {
  return nodeOf(registry, type)?.says ?? null
}

/** The groups of a type's form; none for a type that names none or that the registry does not hold. */
export function sectionsOf(registry: Registry | null, type: string): Section[] {
  return nodeOf(registry, type)?.sections ?? []
}

/**
 * The settings a new node of the type starts with: the default model, when one is chosen and the type's form has the
 * Model field (`key` model, its choices drawn from the models); none otherwise, and none before the registry has arrived.
 */
export function startingConfig(registry: Registry | null, type: string): Record<string, unknown> {
  const model = registry?.default_model ?? null
  const hasModelField = fieldsOf(registry, type).some((field) => field.key === 'model' && field.options === 'models')

  return model === null || !hasModelField ? {} : { model }
}

/** What `optionsOf` is given for a field that offers fixed words alone, so nothing of a registry or a graph is read. */
export const FIXED_WORDS_CONTEXT: OptionContext = { registry: null, knowledge: [], skills: [], graph: { nodes: [] } }

export function optionsOf(field: Field, context: OptionContext): Option[] {
  const options = field.options

  if (options === undefined) {
    return []
  }

  if (Array.isArray(options)) {
    return options.map((value) => ({ value, label: value }))
  }

  if (typeof options === 'object') {
    return listed(options)
  }

  const beside = listed(field.also ?? [])
  const offered = new Set(beside.map((option) => option.value))

  return [...beside, ...namesOf(options, context).filter((name) => !offered.has(name)).map((name) => ({ value: name, label: labelOf(options, name, context) }))]
}

/**
 * A name as it is offered: itself, except a skill the version holds that the library (once the registry has arrived)
 * does not offer: one it lists and cannot use (it has a problem) is said so, any other is not in it. Its copy is the
 * version's, and a save keeps it, so another agent of the version may still be given it.
 */
function labelOf(source: string, name: string, context: OptionContext): string {
  if (source === 'knowledge') {
    return knowledgeLabel(name, context)
  }

  const library = context.registry?.skills
  if (source !== 'skills' || library === undefined || library.some((skill) => skill.name === name)) {
    return name
  }

  return `${name} ${context.heldSkills?.some((skill) => skill.name === name && skill.library === 'unusable') === true ? CANNOT_BE_USED : NOT_IN_LIBRARY}`
}

/**
 * A knowledge name as it is offered: a base the version holds is said by how its copy stands (the library's, whether it
 * is behind or not, or one the library no longer has); one it does not hold is offered by the library. A held base that
 * is not the library's is its name alone.
 */
function knowledgeLabel(name: string, context: OptionContext): string {
  if (!context.knowledge.includes(name)) {
    return `${name} ${FROM_LIBRARY}`
  }

  const state = context.heldKnowledge?.find((base) => base.name === name)?.library

  return state === 'same' || state === 'behind' ? `${name} ${FROM_LIBRARY}` : state === 'gone' ? `${name} ${GONE_FROM_LIBRARY}` : name
}

/**
 * Whether an agent of the graph other than node `id` names the skill in its `skills`: a save keeps a version's copy of
 * a skill while any node names it. Read as a save reads it: an agent's `skills` that is a list of names, nothing else.
 */
export function namedByAnother(nodes: readonly GraphNode[], id: string, name: string): boolean {
  return nodes.some((node) => {
    const skills = node.config.skills

    return (
      node.id !== id &&
      node.type === 'agent' &&
      isStrings(skills) &&
      skills.includes(name)
    )
  })
}

/**
 * Whether a node other than the one open lists the knowledge base in its `knowledge`, of whatever type: a save keeps a
 * copy of the library's while any node of the graph as it is being edited names it, as it counts the nodes that do.
 */
export function knowledgeNamedByAnother(nodes: readonly GraphNode[], id: string, name: string): boolean {
  return nodes.some((node) => node.id !== id && stringValues(node.config.knowledge).includes(name))
}

function listed(values: string[] | Record<string, string>): Option[] {
  return Array.isArray(values)
    ? values.map((value) => ({ value, label: value }))
    : Object.entries(values).map(([value, label]) => ({ value, label }))
}

function namesOf(source: string, context: OptionContext): string[] {
  const { registry, knowledge } = context

  switch (source) {
    case 'models':
      return registry?.models ?? []
    case 'providers':
      return registry?.providers ?? []
    case 'flows':
      return (registry?.flows ?? []).map((flow) => flow.slug)
    case 'tools':
      return registry?.tools ?? []
    case 'guards':
      return registry?.guards ?? []
    case 'histories':
      return registry?.histories ?? []
    case 'knowledge':
      // The version's own names as given, then the library's the version does not hold, as the registry lists them.
      return [...knowledge, ...(registry?.knowledge ?? []).map((base) => base.name).filter((name) => !knowledge.includes(name))]
    case 'records':
      return (registry?.records ?? []).map((record) => record.name)
    case 'events':
      return registry?.events ?? []
    case 'mailboxes':
      return (registry?.mailboxes ?? []).map((mailbox) => mailbox.name)
    case 'classes': {
      const classes = context.config?.classes

      return isObject(classes) ? Object.keys(classes) : []
    }
    case 'skills':
      // The library's and the version's own, each once, sorted as the registry sorts them.
      return [...new Set([...(registry?.skills.map((skill) => skill.name) ?? []), ...context.skills])].sort(compare)
    default:
      return []
  }
}
