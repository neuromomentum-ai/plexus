import { day, figure, needs, rate } from '../format'
import { NOTE_TOO_LONG, noteTooLong } from '../notes'
import type { GateGroup, OverruleEntry, OverruleForesight, PlayDetail } from '../types'
import { endedWords, told, writeRefusal } from '../api'
import { phpTrim } from '../plain'

/**
 * What the evaluation's page hands to a play's panel so that it hears a press whose panel has gone from the page (another
 * play was chosen before the answer came): called, with the evaluation and the play the press was for, and what the
 * panel would have said: the sentence of what was done, or of the refusal.
 */
export type PressBehind = (evaluation: number, play: Pick<PlayDetail, 'id' | 'case_id' | 'run_index'>, said: string) => void

const EMPTY = "Say why the judge's flag is set aside."
const FORBIDDEN = 'You may not overrule the judge.'
const GONE = 'The play is no longer there: reload the page.'

const named = (name: string | null) => (name === null || name === '' ? 'someone not named' : name)
const on = (iso: string | null) => (day(iso) === '' ? '' : ` on ${day(iso)}`)

/**
 * A play's withdrawn overrules, oldest first as the API gives them: a sentence each, of who overruled it and who
 * withdrew it, on which day (UTC), and its note as written, for a line of its own; null when it has none.
 */
export function historyLines(history: OverruleEntry[]): { said: string; note: string | null }[] {
  return history.map((entry) => ({
    said: `Overruled by ${named(entry.by)}${on(entry.at)}, and withdrawn by ${named(entry.withdrawn_by)}${on(entry.withdrawn_at)}.`,
    note: entry.note === null || entry.note === '' ? null : entry.note,
  }))
}

const groupLine = (group: GateGroup) =>
  `${group.name} ${figure(group.passed)} of ${figure(group.total)} (${rate(group.rate)}, needs ${needs(group.threshold)})`

/**
 * What an overrule, or its withdrawal, would change: each group whose count would change, as it would then be; then
 * what the evaluation and the version would come to, in the server's own sentences. Nothing for a refusal; only the
 * sentences when the gates could not be drawn.
 */
export function foresightLines(foresight: OverruleForesight): string[] {
  if (foresight.refusal !== null) {
    return []
  }

  const before = new Map((foresight.gate?.before.groups ?? []).map((group) => [group.name, group]))
  const groups = (foresight.gate?.after.groups ?? [])
    .filter((group) => {
      const was = before.get(group.name)

      return was === undefined || was.passed !== group.passed || was.total !== group.total
    })
    .map(groupLine)
  const sentences = [foresight.evaluation, foresight.version].filter((line): line is string => line !== null && line !== '')

  return [...groups, ...sentences]
}

/** The server's sentence for a result that is already overruled (`src/Evaluation/Overruling.php` says it for the 409), said by the page when its own read finds so before anything is sent. */
export const ALREADY = 'That result is already overruled.'

/** Said under the button when the foresight, read again at the press, would show something else than the form shows: nothing was sent. For a panel still in the page, which shows the new lines above. */
export const CHANGED = 'This would now change something else. Nothing is recorded: read it above and press again.'
/** Said by the page for a press whose panel has left it, where there is nothing above to read: nothing was sent. */
export const CHANGED_BEHIND = 'This would now change something else. Nothing is recorded.'

/**
 * Everything the form shows of a foresight: the name it would be recorded under, and its lines, in order. Two foresights
 * give the same string exactly when the form would show the same; a group whose counts do not change is not shown, so it
 * does not count. An array's JSON cannot give one string for two different sets of lines.
 */
export function shownOf(foresight: OverruleForesight): string {
  return JSON.stringify([foresight.by, foresightLines(foresight)])
}

/**
 * What the server would say of a note: one empty once trimmed, or longer than 2000 characters, counted as `mb_strlen`
 * counts them (a character outside the first plane is one, not two halves). Null when the server would take it.
 */
export function noteProblem(text: string): string | null {
  const note = phpTrim(text)

  if (note === '') {
    return EMPTY
  }

  return noteTooLong(note) ? NOTE_TOO_LONG : null
}

/**
 * What the page says of an overrule, or a withdrawal (`does`), that was not recorded: a 409's and a 422's own sentence
 * (a rule's refusal, a name that cannot be read, the note's problem); an ended session, a refused permission and a play
 * that is gone in the page's own words; no answer as one that may have been recorded; anything else as not recorded.
 */
export function refusalWords(status: number, body: unknown, does: 'overrule' | 'withdraw' = 'overrule'): string {
  const failed = does === 'overrule' ? 'The overrule could not be recorded.' : 'The withdrawal could not be recorded.'

  return writeRefusal(status, {
    forbidden: does === 'overrule' ? FORBIDDEN : 'You may not withdraw an overrule.',
    ended: endedWords(does === 'overrule' ? 'overrule' : 'withdraw the overrule'),
    gone: GONE,
    failed: told(status, body) ?? failed,
    lost: `No answer came: the ${does === 'overrule' ? 'overrule' : 'withdrawal'} may have been recorded. This page reads it again.`,
  })
}
