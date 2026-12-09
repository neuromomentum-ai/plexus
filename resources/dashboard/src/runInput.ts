/** What a run is given: a text, which the run reads as `{"text": …}`, or a JSON object as it stands. Pure functions, shared by every dialog that asks for an input. */
export type InputMode = 'text' | 'json'

export const RUN_INPUT = {
  label: 'What the run is given',
  asText: "Sent as the run's text.",
  toJson: 'Give a JSON object instead',
  asJson: "Sent as the run's input, as it stands.",
  toText: 'Give a text instead',
}

const isObject = (value: unknown): value is Record<string, unknown> => typeof value === 'object' && value !== null && !Array.isArray(value)

/** How a stored input is shown: `{}` and a lone text as a text, any other object as JSON, and what is no object as JSON with nothing typed. */
export function modeOf(input: unknown): { mode: InputMode; text: string } {
  if (!isObject(input)) {
    return { mode: 'json', text: '' }
  }

  const keys = Object.keys(input)

  if (keys.length === 0) {
    return { mode: 'text', text: '' }
  }

  if (keys.length === 1 && typeof input.text === 'string' && input.text !== '') {
    return { mode: 'text', text: input.text }
  }

  return { mode: 'json', text: JSON.stringify(input, null, 2) }
}

/** What is sent for what is typed: the text as typed, or the JSON object; a problem, in words, when the JSON is none. */
export function inputOf(mode: InputMode, text: string): { input: Record<string, unknown> } | { problem: string } {
  if (mode === 'text') {
    return { input: text === '' ? {} : { text } }
  }

  try {
    const parsed: unknown = JSON.parse(text)

    if (isObject(parsed)) {
      return { input: parsed }
    }
  } catch {
    // Said below, as for any other text that is no object.
  }

  return { problem: 'This is not a JSON object.' }
}
