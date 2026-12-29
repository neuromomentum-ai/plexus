import type { Graph } from '../../graph/edit'
import type { Field, TypedName } from '../../types'

/** What a field that edits a setting's stored value is given: the setting, the value, and the node it stands on. */
export interface ValueFieldProps {
  field: Field
  value: unknown
  id: string
  describedBy: string
  nodeId: string
  help: string | null
  changed: string | null
}

/** What a field that reads the graph is given besides: the graph, its problems and the typed names kept. */
export interface GraphFieldProps extends ValueFieldProps {
  graph: Graph
  problems: string[]
  kept?: TypedName[]
  readOnly?: boolean
}
