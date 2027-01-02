import { typedNumber } from '../plain'
import type { ToolLimitValues } from './types'
import { LIMITS } from './words'

/** The form of a tool's limits: what its window holds, what is wrong with it and what a save sends. */
export interface LimitsForm {
  most_calls: string
  call_usd: string
  evaluated: boolean
  instead: string
}

const text = (value: string | number | null | undefined): string => (value === null || value === undefined ? '' : String(value))

export const limitsForm = (limits: ToolLimitValues | null): LimitsForm => ({
  most_calls: text(limits?.most_calls),
  call_usd: text(limits?.call_usd),
  evaluated: limits?.evaluated ?? true,
  instead: text(limits?.instead),
})

/** A number as it is sent, null for an empty box, and the text itself where it is no number. */
const sent = (typed: string, whole: boolean): number | string | null => (typed.trim() === '' ? null : typedNumber(typed, whole))

/** Whether a box holds no number from `least`, an empty one being sound. */
const unsound = (typed: string, whole: boolean, least: number): boolean => {
  const number = sent(typed, whole)

  return number !== null && (typeof number === 'string' || number < least)
}

/** What is wrong with what is typed, by its field, in the order of the window. */
export function limitFaults(form: LimitsForm): Record<string, string[]> {
  return {
    ...(unsound(form.most_calls, true, 1) ? { most_calls: [LIMITS.callsFault] } : {}),
    ...(unsound(form.call_usd, false, 0) ? { call_usd: [LIMITS.usdFault] } : {}),
    ...(!form.evaluated && form.instead.trim() === '' ? { instead: [LIMITS.insteadFault] } : {}),
  }
}

/** What a save sends of a form without faults: the text only while the tool is not called. */
export const limitsBody = (form: LimitsForm): Record<keyof LimitsForm, unknown> => ({
  most_calls: sent(form.most_calls, true),
  call_usd: sent(form.call_usd, false),
  evaluated: form.evaluated,
  instead: form.evaluated ? null : form.instead,
})
