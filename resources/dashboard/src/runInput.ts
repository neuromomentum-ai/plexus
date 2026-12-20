/** What a run is given as a text, which the run reads as `{"text": …}`. Pure functions, shared by every dialog that asks for an input. */
export const RUN_INPUT = {
  label: 'What the run is given',
  asText: "Sent as the run's text.",
}

const isObject = (value: unknown): value is Record<string, unknown> => typeof value === 'object' && value !== null && !Array.isArray(value)

/** The text a box shows of a stored input: its `text` where that is a string. */
export function textOf(input: unknown): string {
  return isObject(input) && typeof input.text === 'string' ? input.text : ''
}

/** The stored keys the box does not show: every one but a `text` that is a string. */
export function notInBox(input: unknown): string[] {
  return isObject(input) ? Object.keys(input).filter((key) => key !== 'text' || typeof input.text !== 'string') : []
}

/**
 * What is sent for what is typed: the text as `text`, beside the stored keys the box does not show. An empty box sends
 * no `text`, unless the stored one was empty too or is no string.
 */
export function inputOf(text: string, stored: unknown = {}): Record<string, unknown> {
  const kept = isObject(stored) ? stored : {}
  const shown = typeof kept.text === 'string'

  if (text === '' && !(shown && kept.text === '')) {
    return shown ? Object.fromEntries(Object.entries(kept).filter(([key]) => key !== 'text')) : { ...kept }
  }

  return 'text' in kept ? { ...kept, text } : { text, ...kept }
}
