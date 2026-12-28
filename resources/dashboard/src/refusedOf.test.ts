import { expect, it } from 'vitest'
import { ref } from 'vue'
import { useRefusedOf } from './refusedOf'

// Fails without: the name taken as the refusal is said, kept over a later press for another flow and once the refusal is taken back.
it('keeps the name a refusal is of until the next refusal', () => {
  const alert = ref<string | null>(null)
  let changing = 'Daily news'
  const refusedOf = useRefusedOf(alert, () => changing)
  expect(refusedOf.value).toBe('')

  alert.value = 'No.'
  changing = 'Stock check'
  expect(refusedOf.value).toBe('Daily news')
  alert.value = null
  expect(refusedOf.value).toBe('Daily news')
  alert.value = 'No.'
  expect(refusedOf.value).toBe('Stock check')
})
