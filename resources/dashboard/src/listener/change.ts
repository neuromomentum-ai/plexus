import { ref, shallowRef, watch } from 'vue'
import { get, gotNoAnswer, isSessionEnded, outcomeOfSend, put } from '../api'
import type { AskSend, AskWords } from '../components/AskFirst.vue'
import { askWords, buttons, LISTENER, modeOutcome, saidOf, TRIGGER_LOST } from '../listener'
import type { Outcome } from '../pageWrites'
import { FLOW_UNREAD } from '../runNow'
import type { useTimeChanges } from '../schedules/change'
import type { FlowListener, KeptFiring } from '../types'

type Mode = FlowListener['mode']

/** The page that holds the trigger, with the one write at a time and the one alert of its box. */
interface ListenerPage extends Pick<ReturnType<typeof useTimeChanges>, 'busy' | 'alert' | 'settle' | 'writeAtOnce' | 'saidIfMade' | 'writeAsked'> {
  slug: () => string
  /** The trigger as the page holds it, a new object at each read of the flow; null where the flow has none. */
  listenerOf: () => FlowListener | null
  /** Why this host cannot start a run; null where it can. */
  queueOf: () => string | null
  /** Whether this person may set the mode. */
  mayOf: () => boolean
  /** Reads the flow again, quietly, and answers whether it came back. */
  reread: () => Promise<boolean>
  /** Puts the question before the trigger is turned on, with what it sends. */
  ask: (words: AskWords, send: AskSend) => void
}

/** What the application gives may have changed with no change of the stamp: a refusal has the box read again, unless the session has ended. */
export function saveMode(slug: string, mode: Mode, stamp: string): Promise<Outcome> {
  return outcomeOfSend(
    () => put<unknown>(`flows/${encodeURIComponent(slug)}/trigger`, { mode, stamp }),
    (status, body) => {
      const outcome = modeOutcome(status, body)

      return outcome.done ? outcome : { ...outcome, readAgain: !isSessionEnded(status), refused: !gotNoAnswer(status) }
    },
  )
}

/**
 * The mode of a trigger at a record, an event, a flow's end or a mail, set with the stamp the page had when the button was
 * pressed or, for `on`, when its question was asked, and the kept firings shown: the read's own, with the earlier ones
 * asked for, until the flow is read again.
 */
export function useListenerChanges({ slug, listenerOf, queueOf, mayOf, reread, ask, busy, alert, settle, writeAtOnce, saidIfMade, writeAsked }: ListenerPage) {
  const firings = shallowRef<KeptFiring[]>([])
  const more = ref(false)
  const loading = ref(false)

  watch(
    listenerOf,
    (listener) => {
      firings.value = listener?.firings ?? []
      more.value = listener?.more ?? false
      loading.value = false
      forgetUnread()
    },
    { immediate: true },
  )

  /** Takes back that the earlier firings could not be read, and no other alert. */
  function forgetUnread(): void {
    if (alert.value === LISTENER.unread) {
      alert.value = null
    }
  }

  /** Whether the page holds the flow's trigger in this mode: a write that got no answer was made then. Null where it does not hold that trigger. */
  function isIn(flow: string, mode: Mode): boolean | null {
    const listener = slug() === flow ? listenerOf() : null

    return listener === null ? null : listener.mode === mode
  }

  async function setMode(mode: Mode): Promise<void> {
    const listener = listenerOf()
    const flow = slug()

    if (listener === null || busy.value) {
      return
    }

    if (mode === 'on') {
      await askToTurnOn(flow)
    } else {
      const outcome = await writeAtOnce(() => saveMode(flow, mode, listener.stamp), saidOf(mode))
      await saidIfMade(outcome, saidOf(mode), () => isIn(flow, mode))
    }
  }

  /**
   * The flow is read again first, with the box held: the page may be hours old, and the question says what turning on
   * would start. A read that fails is said in the box; where the trigger cannot be turned on by then the box shows why.
   */
  async function askToTurnOn(flow: string): Promise<void> {
    if (alert.value === FLOW_UNREAD) {
      alert.value = null
    }

    const came = await settle(reread)

    if (slug() !== flow) {
      return
    }

    if (!came) {
      alert.value = FLOW_UNREAD

      return
    }

    // Taken before the question: a read that comes while it stands does not move what is turned on.
    const listener = listenerOf()

    if (listener !== null && buttons(listener, mayOf()).some((button) => button.mode === 'on')) {
      ask(askWords(listener, queueOf()), writeAsked(() => saveMode(flow, 'on', listener.stamp), saidOf('on'), { words: TRIGGER_LOST, wasMade: () => isIn(flow, 'on') }))
    }
  }

  /** Reads twenty firings older than the last one shown. What comes after the flow was read again is dropped: it follows rows that are gone. */
  async function showMore(): Promise<void> {
    const listener = listenerOf()
    const flow = slug()
    const last = firings.value.at(-1)

    if (last === undefined || loading.value || !more.value) {
      return
    }

    loading.value = true
    forgetUnread()

    let earlier: { firings: KeptFiring[]; more: boolean } | null = null

    try {
      earlier = await get<{ firings: KeptFiring[]; more: boolean }>(`flows/${encodeURIComponent(flow)}/firings?before=${last.id}`)
    } catch {
      // Said below, where the rows it was asked for still stand.
    }

    // Under another address the page may still hold the rows of the flow left, until that flow is read.
    if (slug() !== flow || listenerOf() !== listener) {
      return
    }

    loading.value = false

    if (earlier === null) {
      alert.value = LISTENER.unread

      return
    }

    firings.value = [...firings.value, ...earlier.firings]
    more.value = earlier.more
  }

  return { firings, more, loading, setMode, showMore }
}
