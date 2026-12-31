import { computed, ref } from 'vue'
import { type LostWords, wordsAfterReading } from './api'
import type { AskSend } from './components/AskFirst.vue'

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
export interface LookAgain {
  words: LostWords
  /** Whether that reading has the write made; null where the page does not hold what would show it. */
  wasMade: () => boolean | null
}

interface WritingPage {
  /** Reads the page again, quietly, and answers whether it came back. */
  reread: () => Promise<boolean>
  /** The flow whose page it is, where it is one flow's: the answer of a write sent from another's is not said. */
  flow?: () => string
}

/** What a write with no answer came to, by what the page read again shows of it: done, not in it, or not known. */
function lookedAgain<Said extends Outcome>(outcome: Said, words: LostWords, made: boolean | null): Said {
  const alert = wordsAfterReading(words, made)

  return alert === null ? { ...outcome, done: true, stale: false, alert } : { ...outcome, alert }
}

/** The writes of a page, one at a time, each with the reading after it: if they hold the page, and the last alert. */
export function usePageWrites({ reread, flow }: WritingPage) {
  const writing = ref(false)
  /** How many reads after a write are on their way. */
  const settling = ref(0)
  /** The read after the last write that asked for one. */
  let reading: Promise<boolean> | null = null
  const busy = computed(() => writing.value || settling.value > 0)
  const alert = ref<string | null>(null)

  /** Keeps the page busy over a read after a write or before a question: what it holds until then is old. */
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
   * Done or stale, it answers once the page has read again. Any other refusal it answers at once, though the read it
   * may ask for holds the page. With `again`, one that does not say `refused` waits for that read too, which `tell` is
   * told of while it lasts, and what the read shows is its answer where the page is still the flow's.
   */
  async function write<Said extends Outcome>(save: () => Promise<Said>, again?: LookAgain, tell: (sentence: string | null) => void = () => {}): Promise<Said> {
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

  return { writing, busy, alert, settle, write, lastRead: () => reading }
}

/**
 * A write for a question to send, also while the page is read again after its last refusal. `say` is given `said` once
 * the question has closed. Stale ends the question and is the alert; any other refusal is the question's to say,
 * and so is the reading after no answer.
 */
export function askedWrites({ write, alert }: Pick<ReturnType<typeof usePageWrites>, 'write' | 'alert'>, say: (sentence: string) => void, flow?: () => string) {
  return (save: () => Promise<Outcome>, said: string, again?: LookAgain): AskSend =>
    async (says) => {
      const from = flow?.()
      const outcome = await write(save, again, says)

      if (outcome.stale && flow?.() === from) {
        alert.value = outcome.alert
      }

      return { done: outcome.done || outcome.stale, alert: outcome.alert, closed: outcome.done ? () => say(said) : undefined }
    }
}
