import { watch } from 'vue'
import { useRoute, useRouter, type RouteLocationRaw } from 'vue-router'
import { NEW_TIME } from '../drafts/offer'
import { given } from '../plain'

/** A time's id among the kept edits: its flow's slug and its name, or `NEW_TIME` for the name of one begun on its flow's page. */
export const timeId = (slug: string, name: string | null): string => `${slug}/${name ?? NEW_TIME}`

/** The flow and the time an id is of; a new time begun on Schedules is of no flow. */
export function timeOf(id: string): { slug: string | null; name: string | null } {
  const at = id.indexOf('/')
  const name = id.slice(at + 1)

  return { slug: at === -1 ? null : id.slice(0, at), name: name === NEW_TIME ? null : name }
}

/** The page that opens a time by its id: Schedules, or the flow's page for a new time begun there. */
export function timePlace(id: string): RouteLocationRaw {
  const { slug, name } = timeOf(id)

  return slug !== null && name === null ? { name: 'versions', params: { slug }, query: { time: NEW_TIME } } : { name: 'schedules', query: { time: id } }
}

/** What a page knows of a time its address asks for. */
export interface AskedTime {
  id: string
  /** False for a time that is gone; a new one is there. */
  there: boolean
  may: boolean
  /** Opens its dialog. */
  open: () => void
}

/**
 * Opens the time the address asks for as `time` once the page has read its times, and takes it out of the address. One
 * that is gone, or not the person's to change, has the line of its kept edits shown by the form instead. `find` gives
 * null for a time the page could not read, and for an address that names none.
 */
export function useAskedTime(read: () => boolean, find: (asked: string) => AskedTime | null, form: () => { offer: (id: string, state: 'missing' | 'forbidden') => void } | null): void {
  const route = useRoute()
  const router = useRouter()

  watch(
    () => (read() ? given(route.query, 'time') : ''),
    async (asked) => {
      if (asked === '') {
        return
      }

      const { time: _time, ...query } = route.query

      await router.replace({ query })

      const time = find(asked)

      if (time?.there && time.may) {
        time.open()
      } else if (time !== null) {
        form()?.offer(time.id, time.there ? 'forbidden' : 'missing')
      }
    },
    { immediate: true },
  )
}
