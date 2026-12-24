import type { Ref } from 'vue'
import { useResource } from '../resource'
import type { Registry } from '../types'

/**
 * The registry, whose models a case set's judge's effort and temperature are said by; null until it is read, and where it
 * is not, so the page reads without it. Nothing is read while it is not `wanted`.
 */
export function useModels(wanted: () => boolean = () => true): Ref<Registry | null> {
  return useResource<Registry>(() => (wanted() ? 'registry' : null)).data
}
