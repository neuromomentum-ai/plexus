import type { Graph } from '../graph/edit'
import type { CheckDetail } from '../types'
import type { Rest } from './form'
import { portsOf } from './graph'
import { has, same } from '../plain'

export type CheckSaid = CheckDetail

/** A check with its options as values; `read` is the check as stored. */
export interface CheckForm {
  use: string
  options: Record<string, unknown>
  read: Rest
}

export function checkForm(read: Rest): CheckForm {
  const { use, ...options } = read

  return { use: typeof use === 'string' ? use : '', options, read }
}

/** The check chosen anew; every option stays under its name. */
export const setCheck = (check: CheckForm, use: string): CheckForm => ({ ...check, use })


/** The check as stored: `read` itself where nothing changed. An option the form holds as undefined is left out. */
export function writeCheck(check: CheckForm): Rest {
  const { use, ...read } = check.read
  const options = Object.entries(check.options).filter(([, value]) => value !== undefined)
  const unchanged = check.use === (typeof use === 'string' ? use : '') && options.length === Object.keys(read).length && options.every(([name, value]) => has(read, name) && same(read[name], value))

  if (unchanged) {
    return check.read
  }

  return { ...(check.use === '' && !('use' in check.read) ? {} : { use: check.use }), ...Object.fromEntries(options) }
}

/** The keys of the port fields of the registered check that name a node that has ports while no port is chosen. */
export function waitingPorts(check: CheckForm, registered: CheckSaid | null, graph: Graph | null): string[] {
  return (registered?.fields ?? []).flatMap((field) => {
    if (field.kind !== 'port' || field.of === undefined) {
      return []
    }

    const node = check.options[field.of]
    const port = check.options[field.key]

    return typeof node === 'string' && node !== '' && portsOf(graph, node).length > 0 && !(typeof port === 'string' && port !== '') ? [field.key] : []
  })
}

/** Whether a port field of the registered check waits for its port. */
export const checkWaits = (check: CheckForm, registered: CheckSaid | null, graph: Graph | null): boolean => waitingPorts(check, registered, graph).length > 0

/** A check not yet chosen, or chosen as `use`, with no options. */
export const newCheck = (use = ''): CheckForm => ({ use, options: {}, read: {} })

/** The options the form draws for the check, by key: a check that says fields draws those and the required ones, any other every stored option. */
export function drawnBy(check: CheckForm, said: CheckSaid | null): string[] {
  const required = said?.requires ?? []

  if (said !== null && said.fields.length > 0) {
    return [...new Set([...said.fields.map((field) => field.key), ...required])]
  }

  return [...new Set([...required, ...Object.keys(check.options)])]
}

/** The registry's account of the check called `use`; null for one it does not register. */
export const saidOf = (registry: readonly CheckSaid[], use: string): CheckSaid | null => registry.find((check) => check.name === use) ?? null

/** For each place of the form's checks: the options drawn there and the label its registry field says for one. */
export function checkPlaces(checks: () => readonly CheckForm[], registry: () => readonly CheckSaid[]): { drawn: (at: number) => string[]; optionLabel: (at: number, key: string) => string | null } {
  const checkAt = (at: number): CheckForm | null => checks()[at] ?? null

  return {
    drawn: (at) => {
      const check = checkAt(at)

      return check === null ? [] : drawnBy(check, saidOf(registry(), check.use))
    },
    optionLabel: (at, key) => saidOf(registry(), checkAt(at)?.use ?? '')?.fields.find((field) => field.key === key)?.label ?? null,
  }
}
