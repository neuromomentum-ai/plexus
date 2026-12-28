import { ref, watch, type Ref } from 'vue'

/** The name of the flow the alert is of, which `name` gives as the alert is said: a question asked after it is of another. */
export function useRefusedOf(alert: Ref<string | null>, name: () => string): Ref<string> {
  const refusedOf = ref('')

  watch(
    alert,
    (is) => {
      if (is !== null) {
        refusedOf.value = name()
      }
    },
    { flush: 'sync' },
  )

  return refusedOf
}
