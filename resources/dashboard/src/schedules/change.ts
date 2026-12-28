import { computed, ref } from 'vue'
import type { AskSend, AskWords } from '../components/AskFirst.vue'
import { deleteTimeWords, saidOf, switched, withoutTime } from '../triggerWrite'
import type { InputTakes } from '../types'
import { saveTimes } from './save'
import type { Entry } from './write'
import { deletedSentence } from '../writing'

/** A flow's times as a page read them: the list a save sends whole, and the stamp it is made from. */
export interface TimesRead {
  entries: Entry[]
  stamp: string
  /** What the flow's newest version takes, and the number of the active one, for the form of a time. */
  takes?: InputTakes | null
  runsNow?: number | null
}

/** What the answer of a write means: done, or stale, or else refused with the sentence to say. */
export interface Outcome {
  done: boolean
  stale: boolean
  /** A refusal that is not stale, after which the page is read again too. */
  readAgain?: boolean
  /** The answer itself says that nothing was written, so a question that waits for it is told at once. */
  refused?: boolean
  alert: string | null
}

interface TimesPage {
  /** The times of a flow as the page holds them; null when it does not know them, and then nothing is written. */
  timesOf: (slug: string) => TimesRead | null
  /** Reads the page again, quietly, and answers whether it came back. */
  reread: () => Promise<boolean>
  say: (sentence: string) => void
  /** Puts the question of a delete, with what it sends. */
  ask: (words: AskWords, send: AskSend) => void
  /** How the page calls a time in what it says: by its name alone, or with its flow. */
  called?: (slug: string, name: string) => string
  /** The flow whose page it is, where it is one flow's: what a write sent from another flow's page answers is not said. */
  flow?: () => string
}

/**
 * Whether a write that got no answer, or a refusal, is found made once the page has read again: `read` answers whether
 * there is a reading to look in, and `wasMade` is asked only then.
 */
export async function foundMade(read: () => Promise<boolean> | null, wasMade: () => boolean): Promise<boolean> {
  return (await read()) === true && wasMade()
}

/**
 * The switch and the delete of a time: each saves its flow's whole list, with its stamp, as the page had it at the press;
 * a delete sent again after one that got no answer, as the page read it since. `writeAtOnce` and `writeAsked` do any
 * other write of the page in the same order, one at a time.
 */
export function useTimeChanges({ timesOf, reread, say, ask, called = (_, name) => name, flow }: TimesPage) {
  const writing = ref(false)
  /** How many reads after a write are on their way. */
  const settling = ref(0)
  /** The read after the last write that asked for one. */
  let reading: Promise<boolean> | null = null
  const busy = computed(() => writing.value || settling.value > 0)
  const alert = ref<string | null>(null)

  /** Keeps the page busy over a read that follows a write or that a question waits for: what it holds until then is old. */
  async function settle<T>(read: () => Promise<T>): Promise<T> {
    settling.value++

    try {
      return await read()
    } finally {
      settling.value--
    }
  }

  function readAfter(): Promise<boolean> {
    reading = settle(reread)

    return reading
  }

  /**
   * Done or stale, it answers once the page has read again. Any other refusal it answers at once, though the read it may
   * ask for holds the page. With `wasMade`, one that does not say `refused` waits for that read too, and is done where
   * `wasMade`, asked only if the read came and the page is still the flow's, finds the write in it.
   */
  async function write(save: () => Promise<Outcome>, wasMade?: () => boolean): Promise<Outcome> {
    const from = flow?.()
    writing.value = true
    alert.value = null
    const outcome = await save()

    writing.value = false

    if (outcome.done || outcome.stale) {
      await readAfter()
    } else if (outcome.readAgain && wasMade !== undefined && outcome.refused !== true) {
      if (await foundMade(readAfter, () => flow?.() === from && wasMade())) {
        return { done: true, stale: false, alert: null }
      }
    } else if (outcome.readAgain) {
      void readAfter()
    }

    return outcome
  }

  /**
   * A write made at the press, none while the page is busy: the page says `said` of it, or whatever refuses it is the
   * alert. It answers what the write's answer means, and null where nothing was written.
   */
  async function writeAtOnce(save: () => Promise<Outcome>, said: string, wasMade?: () => boolean): Promise<Outcome | null> {
    if (busy.value) {
      return null
    }

    const from = flow?.()
    const outcome = await write(save, wasMade)

    if (flow?.() !== from) {
      return outcome
    }

    if (outcome.done) {
      say(said)
    } else {
      alert.value = outcome.alert
    }

    return outcome
  }

  /**
   * After `writeAtOnce` with no `wasMade`, whose refusal is said before the page has read again: where that reading has the
   * write made, the alert is taken back and the page says `said`. It answers whether it did.
   */
  async function saidIfMade(outcome: Outcome | null, said: string, wasMade: () => boolean): Promise<boolean> {
    const unknown = outcome !== null && !outcome.done && !outcome.stale && outcome.readAgain === true

    if (!unknown || !(await foundMade(() => reading, wasMade))) {
      return false
    }

    alert.value = null
    say(said)

    return true
  }

  /**
   * A write for a question to send, also while the page is read again after its last refusal. The page says `said` once
   * the question has closed. Stale ends the question and is the alert; any other refusal is the question's to say.
   */
  function writeAsked(save: () => Promise<Outcome>, said: string, wasMade?: () => boolean): AskSend {
    return async () => {
      const from = flow?.()
      const outcome = await write(save, wasMade)

      if (outcome.stale && flow?.() === from) {
        alert.value = outcome.alert
      }

      return { done: outcome.done || outcome.stale, alert: outcome.alert, closed: outcome.done ? () => say(said) : undefined }
    }
  }

  async function switchTime(slug: string, name: string): Promise<void> {
    const read = timesOf(slug)
    const entry = read?.entries.find((one) => one.name === name)

    if (read === null || entry === undefined || busy.value) {
      return
    }

    await writeAtOnce(
      () => saveTimes(slug, switched(read.entries, name), read.stamp),
      saidOf(entry.on ? 'off' : 'on', called(slug, name)),
      () => timesOf(slug)?.entries.find((one) => one.name === name)?.on === !entry.on,
    )
  }

  function deleteTime(slug: string, name: string): void {
    // Taken before the question: a read that comes while it stands does not move what is deleted from.
    const read = timesOf(slug)

    if (read === null || busy.value) {
      return
    }

    const time = called(slug, name)
    let from = read
    /** Has the next press delete from the list read after one that got no answer: from the old one it would be stale. */
    const deleteFromTheReading = (): void => {
      from = timesOf(slug) ?? from
    }
    const isGone = (): boolean => timesOf(slug)?.entries.every((one) => one.name !== name) ?? false
    const wasMade = (): boolean => {
      deleteFromTheReading()

      return isGone()
    }

    ask(deleteTimeWords(time), writeAsked(() => saveTimes(slug, withoutTime(from.entries, name), from.stamp), deletedSentence(time), wasMade))
  }

  return { writing, busy, alert, settle, writeAtOnce, saidIfMade, writeAsked, lastRead: () => reading, switchTime, deleteTime }
}
