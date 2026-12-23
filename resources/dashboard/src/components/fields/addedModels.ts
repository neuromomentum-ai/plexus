import { computed, ref } from 'vue'
import { withSetting } from '../../graph/edit'
import type { ModelDetail, Registry } from '../../types'
import { followsModel, providerFor } from './model'

type Config = Record<string, unknown>

/**
 * A model's choice with the models added beside it, held as models of Settings until the registry read again holds
 * them. `following` says whether the provider was set by following a model; a provider chosen by hand ends it.
 */
export function useAddedModels(registry: () => Registry | null, following: { followed: boolean }) {
  const added = ref<ModelDetail[]>([])
  /** The models added that the registry does not list yet. */
  const heldModels = computed(() => added.value.filter((one) => !(registry()?.models ?? []).includes(one.model)))
  const withAdded = computed<Registry | null>(() => {
    const listed = registry()

    if (listed === null || heldModels.value.length === 0) {
      return listed
    }

    const details = (listed.model_details ?? []).filter((detail) => !heldModels.value.some((one) => one.model === detail.model))

    return { ...listed, models: [...listed.models, ...heldModels.value.map((one) => one.model)], model_details: [...details, ...heldModels.value] }
  })

  function hold(model: string, provider: string): void {
    added.value = [...added.value.filter((one) => one.model !== model), { model, provider, temperature: null, by_sdk: false, off: false }]
  }

  /** `next`, which is `config` with `model` chosen, with the provider that follows the model (`providerFor`). */
  function withProvider(config: Config, next: Config, model: unknown): Config {
    const details = withAdded.value?.model_details ?? []
    const was = { provider: config.provider, was: typeof config.model === 'string' ? config.model : null, followed: following.followed }
    const provider = providerFor(model, details, withAdded.value?.providers ?? [], was)

    following.followed = followsModel(details, was)

    return provider === 'keep' ? next : withSetting(next, 'provider', provider)
  }

  const modelTakesTemperature = (model: unknown): boolean => (withAdded.value?.model_details?.find((detail) => detail.model === model)?.temperature ?? null) !== null

  return { heldModels, withAdded, hold, withProvider, modelTakesTemperature }
}
