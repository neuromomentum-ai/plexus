import { computed, type ComputedRef, type Ref } from 'vue'
import { SUBFLOW } from '../graph/calls'
import { sentence } from '../plain'
import { useResource, type ResourceState } from '../resource'
import type { FlowShown, VersionDetail } from '../types'
import { approvalNodes } from './approvals'
import { NO_NODES, type CaseNodes } from './form'

/** What a version asks a case at: `approvals` are its own, `called` those of the versions it calls. */
type Asked = CaseNodes & { called: CaseNodes['approvals'] }

const NONE: Asked = { ...NO_NODES, called: [] }

function askedBy(version: VersionDetail): Asked {
  const names = new Map((version.calls ?? []).map((call) => [call.node, call.flow?.name]))

  return {
    approvals: approvalNodes(version.graph).map((id) => ({ id, flow: null })),
    called: (version.called_approvals ?? []).map(({ node, flow }) => ({ id: node, flow: flow.name })),
    subflows: (version.graph?.nodes ?? []).flatMap((node) => {
      // The slug stands for the name of a flow that is not here; a node that names no flow calls none.
      const name = node.type === SUBFLOW ? (names.get(node.id) ?? sentence(node.config.flow)) : null

      return name === null ? [] : [{ id: node.id, name }]
    }),
  }
}

/** What the version of this id asks at: null until it is read, and nothing with no id or a version that cannot be read. */
function useAskedBy(id: ComputedRef<number | null>): ComputedRef<Asked | null> {
  const { data, state } = useResource<{ version: VersionDetail }>(() => (id.value === null ? null : `versions/${id.value}`))

  return computed(() => {
    if (id.value === null) {
      return NONE
    }

    if (data.value?.version.id === id.value) {
      return askedBy(data.value.version)
    }

    // Ready without this version is a read that has not started yet.
    return state.value === 'loading' || state.value === 'ready' ? null : NONE
  })
}

/** Each id once, as the first node of it is. */
const once = <Node extends { id: string }>(nodes: Node[]): Node[] => nodes.filter((node, at) => nodes.findIndex((one) => one.id === node.id) === at)

/**
 * The nodes a case is asked at: those of a flow's active version, then those of its newest one that the active one lacks,
 * and the approvals of the versions these call after the flow's own. Null until both are read; a version there is not, or
 * that cannot be read, gives none. Nothing is read while they are not `wanted`.
 */
export function useCaseNodes(flow: Ref<FlowShown | null>, flowState: Ref<ResourceState>, wanted: () => boolean): ComputedRef<CaseNodes | null> {
  const shown = computed(() => (wanted() && flowState.value === 'ready' ? (flow.value?.flow ?? null) : null))
  const active = computed(() => shown.value?.active_version?.id ?? null)
  const newest = computed(() => {
    const id = shown.value?.latest_version?.id ?? null

    return id === active.value ? null : id
  })
  const ofActive = useAskedBy(active)
  const ofNewest = useAskedBy(newest)

  return computed(() => {
    if (!wanted()) {
      return NO_NODES
    }

    if (flowState.value === 'loading' || ofActive.value === null || ofNewest.value === null) {
      return null
    }

    const both = [ofActive.value, ofNewest.value]

    return {
      approvals: once([...both.flatMap((asked) => asked.approvals), ...both.flatMap((asked) => asked.called)]),
      subflows: once(both.flatMap((asked) => asked.subflows)),
    }
  })
}
