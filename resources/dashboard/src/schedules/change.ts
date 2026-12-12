import { computed, ref } from 'vue'
import type { AskSend, AskWords } from '../components/AskFirst.vue'
import { deleteTimeWords, saidOf, switched, without } from '../triggerWrite'
import { saveTimes } from './save'
import type { Entry } from './write'

/** A flow's times as a page read them: the list a save sends whole, and the stamp it is made from. */
export interface TimesRead {
  entries: Entry[]
  stamp: string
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
}

/**
 * The switch and the delete of a time: each saves its flow's whole list, with its stamp, as the page had it when the
 * button was pressed. Done or stale, the page reads again, `busy` until that read has ended, and nothing is written
 * meanwhile. Done says what was done; stale and a refused switch are `alert`.
 */
export function useTimeChanges({ timesOf, reread, say, ask, called = (_, name) => name }: TimesPage) {
  const writing = ref(false)
  const settling = ref(false)
  const busy = computed(() => writing.value || settling.value)
  const alert = ref<string | null>(null)

  /** Keeps the page busy over the read after a write, for the list before it is old. */
  async function settle(read: () => Promise<unknown>): Promise<void> {
    settling.value = true

    try {
      await read()
    } finally {
      settling.value = false
    }
  }

  /** Saves the list that `change` makes of what was read; `said` is what the page says once it is done. */
  async function write(
    slug: string,
    read: TimesRead,
    change: (list: Entry[]) => Entry[],
    said: string,
  ): Promise<{ done: boolean; stale: boolean; alert: string | null }> {
    if (busy.value) {
      return { done: false, stale: false, alert: null }
    }

    writing.value = true
    alert.value = null
    const outcome = await saveTimes(slug, change(read.entries), read.stamp)

    writing.value = false

    if (outcome.done || outcome.stale) {
      await settle(reread)
    }

    if (outcome.done) {
      say(said)
    }

    return outcome
  }

  async function switchTime(slug: string, name: string): Promise<void> {
    const read = timesOf(slug)
    const entry = read?.entries.find((one) => one.name === name)

    if (read === null || entry === undefined || busy.value) {
      return
    }

    const outcome = await write(slug, read, (list) => switched(list, name), saidOf(entry.on ? 'off' : 'on', called(slug, name)))

    if (!outcome.done) {
      alert.value = outcome.alert
    }
  }

  function deleteTime(slug: string, name: string): void {
    // Taken before the question: a read that comes while it stands does not move what is deleted from.
    const read = timesOf(slug)

    if (read === null || busy.value) {
      return
    }

    const time = called(slug, name)

    // A stale answer counts as finished for the question: the page says it, beside the times as they are now.
    ask(deleteTimeWords(time), async () => {
      const outcome = await write(slug, read, (list) => without(list, name), saidOf('deleted', time))

      if (outcome.stale) {
        alert.value = outcome.alert
      }

      return { done: outcome.done || outcome.stale, alert: outcome.alert }
    })
  }

  return { writing, busy, alert, settle, switchTime, deleteTime }
}
