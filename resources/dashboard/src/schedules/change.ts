import { computed, ref } from 'vue'
import type { AskSend, AskWords } from '../components/AskFirst.vue'
import { deleteTimeWords, saidOf, switched, without } from '../triggerWrite'
import type { InputTakes } from '../types'
import { saveTimes } from './save'
import type { Entry } from './write'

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
  alert: string | null
}

interface TimesPage {
  /** The times of a flow as the page holds them; null when it does not know them, and then nothing is written. */
  timesOf: (slug: string) => TimesRead | null
  /** Reads the page again, quietly. */
  reread: () => Promise<unknown>
  say: (sentence: string) => void
  /** Puts the question of a delete, with what it sends. */
  ask: (words: AskWords, send: AskSend) => void
  /** How the page calls a time in what it says: by its name alone, or with its flow. */
  called?: (slug: string, name: string) => string
  /** The flow whose page it is, where it is one flow's: what a write sent from another flow's page answers is not said. */
  flow?: () => string
}

/**
 * The switch and the delete of a time: each saves its flow's whole list, with its stamp, as the page had it when the
 * button was pressed. `writeAtOnce` and `writeAsked` do any other write of the page in the same order, one at a time.
 */
export function useTimeChanges({ timesOf, reread, say, ask, called = (_, name) => name, flow }: TimesPage) {
  const writing = ref(false)
  /** How many reads after a write are on their way. */
  const settling = ref(0)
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

  /**
   * Done or stale, it answers once the page has read again. Any other refusal it answers at once: the read that one may
   * ask for holds the page, not whoever waits for the answer.
   */
  async function write(save: () => Promise<Outcome>): Promise<Outcome> {
    writing.value = true
    alert.value = null
    const outcome = await save()

    writing.value = false

    if (outcome.done || outcome.stale) {
      await settle(reread)
    } else if (outcome.readAgain) {
      void settle(reread)
    }

    return outcome
  }

  /**
   * A write made at the press, none while the page is busy: the page says `said` of it, or whatever refuses it is the
   * alert. It answers what the write's answer means, and null where nothing was written.
   */
  async function writeAtOnce(save: () => Promise<Outcome>, said: string): Promise<Outcome | null> {
    if (busy.value) {
      return null
    }

    const from = flow?.()
    const outcome = await write(save)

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
   * A write for a question to send, also while the page is read again after its last refusal. The page says `said` once
   * the question has closed. Stale ends the question and is the alert; any other refusal is the question's to say.
   */
  function writeAsked(save: () => Promise<Outcome>, said: string): AskSend {
    return async () => {
      const from = flow?.()
      const outcome = await write(save)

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

    await writeAtOnce(() => saveTimes(slug, switched(read.entries, name), read.stamp), saidOf(entry.on ? 'off' : 'on', called(slug, name)))
  }

  function deleteTime(slug: string, name: string): void {
    // Taken before the question: a read that comes while it stands does not move what is deleted from.
    const read = timesOf(slug)

    if (read === null || busy.value) {
      return
    }

    const time = called(slug, name)

    ask(deleteTimeWords(time), writeAsked(() => saveTimes(slug, without(read.entries, name), read.stamp), saidOf('deleted', time)))
  }

  return { writing, busy, alert, settle, writeAtOnce, writeAsked, switchTime, deleteTime }
}
