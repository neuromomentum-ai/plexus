import { computed, type ComputedRef } from 'vue'
import { useResource } from '../resource'
import type { ModelEffort, Registry } from '../types'

/**
 * The efforts the registry names, which say a case set's judge's effort in words; undefined until it is read, and where it
 * is not, so the page reads without them. Nothing is read while they are not `wanted`.
 */
export function useEfforts(wanted: () => boolean = () => true): ComputedRef<ModelEffort[] | undefined> {
  const { data } = useResource<Registry>(() => (wanted() ? 'registry' : null))

  return computed(() => data.value?.model_efforts)
}
