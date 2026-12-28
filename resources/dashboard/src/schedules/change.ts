import { computed, ref } from 'vue'
import type { LostWords } from '../api'
import type { AskSend, AskWords } from '../components/AskFirst.vue'
import { deleteTimeWords, saidOf, switched, TIMES_LOST, withoutTime } from '../triggerWrite'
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

/** How a write that got no answer is looked for once the page has read again, and what is said of it. */
interface LookAgain {
  words: LostWords
  /** Whether that reading has the write made; null where the page does not hold what would show it. */
  wasMade: () => boolean | null
}

interface TimesPage {
  /** The times of a flow as the page holds them; null when it does not know them, and then nothing is written. */
  timesOf: (slug: string) => TimesRead | null
  /** Reads the page again, quietly, and answers whether it came back. */
  reread: () => Promise<boolean>
  /** Says what was done; null empties what was said last. */
  say: (sentence: string | null) => void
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
export async function foundMade(read: () => Promise<boolean> | null, wasMade: () => boolean | null): Promise<boolean> {
  return (await read()) === true && wasMade() === true
}

/** What a write with no answer came to, by what the page read again shows of it: done, not in it, or not known. */
function lookedAgain(outcome: Outcome, words: LostWords, made: boolean | null): Outcome {
  if (made === true) {
    return { done: true, stale: false, alert: null }
  }

  return { ...outcome, alert: made === null ? words.unread : words.unshown }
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
  /** The sentence of the reading that follows a write at once with no answer, and the flow whose page sent that write. */
  const lost = ref<{ from: string | undefined; reading: string } | null>(null)
  /** What the page says while it reads again to find out whether such a write was made; null while it does not. */
  const readingAgain = computed(() => (lost.value !== null && lost.value.from === flow?.() ? lost.value.reading : null))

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
   * ask for holds the page. With `again`, one that does not say `refused` waits for that read too, which `tell` is told of
   * while it lasts, and what the read shows is its answer where the page is still the flow's.
   */
  async function write(save: () => Promise<Outcome>, again?: LookAgain, tell: (sentence: string | null) => void = () => {}): Promise<Outcome> {
    const from = flow?.()
    writing.value = true
    alert.value = null
    const outcome = await save()

    writing.value = false

    if (outcome.done || outcome.stale) {
      await readAfter()
    } else if (outcome.readAgain && again !== undefined && outcome.refused !== true) {
      tell(again.words.reading)

      try {
        const came = await readAfter()

        if (flow?.() === from) {
          return lookedAgain(outcome, again.words, came ? again.wasMade() : null)
        }
      } finally {
        tell(null)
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
  async function writeAtOnce(save: () => Promise<Outcome>, said: string, again?: LookAgain): Promise<Outcome | null> {
    if (busy.value) {
      return null
    }

    const from = flow?.()
    const outcome = await write(save, again, (sentence) => {
      if (sentence !== null) {
        // What was done before it would else stand again beside the alert, as if it were new.
        say(null)
      }

      lost.value = sentence === null ? null : { from, reading: sentence }
    })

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
   * After `writeAtOnce` with no `again`, whose refusal is said before the page has read again: where that reading has the
   * write made, the alert is taken back and the page says `said`. It answers whether it did.
   */
  async function saidIfMade(outcome: Outcome | null, said: string, wasMade: () => boolean | null): Promise<boolean> {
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
   * the question has closed. Stale ends the question and is the alert; any other refusal is the question's to say,
   * and so is the reading after no answer.
   */
  function writeAsked(save: () => Promise<Outcome>, said: string, again?: LookAgain): AskSend {
    return async (says) => {
      const from = flow?.()
      const outcome = await write(save, again, says)

      if (outcome.stale && flow?.() === from) {
        alert.value = outcome.alert
      }

      return { done: outcome.done || outcome.stale, alert: outcome.alert, closed: outcome.done ? () => say(said) : undefined }
    }
  }

  /** What a flow's times show as the page holds them now; null where it does not know them. */
  function entriesNow(slug: string, show: (entries: Entry[]) => boolean): boolean | null {
    const now = timesOf(slug)

    return now === null ? null : show(now.entries)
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
      { words: TIMES_LOST, wasMade: () => entriesNow(slug, (entries) => entries.find((one) => one.name === name)?.on === !entry.on) },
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
    const wasMade = (): boolean | null => {
      deleteFromTheReading()

      return entriesNow(slug, (entries) => entries.every((one) => one.name !== name))
    }

    ask(deleteTimeWords(time), writeAsked(() => saveTimes(slug, withoutTime(from.entries, name), from.stamp), deletedSentence(time), { words: TIMES_LOST, wasMade }))
  }

  return { writing, busy, alert, readingAgain, settle, writeAtOnce, saidIfMade, writeAsked, lastRead: () => reading, switchTime, deleteTime }
}
