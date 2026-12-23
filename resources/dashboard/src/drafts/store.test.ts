import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { configuredAt } from '../testing'
import { DAYS, keeps, listed, read, remove, sweep, until, watch, write, type Entry, type Place } from './store'
import { draftEntry } from './testing'

const DAY = 24 * 60 * 60 * 1000

const entry = (over: Partial<Entry> = {}): Entry => draftEntry('case', '7', { held: { text: 'kept' }, ...over })

function key(path: string, person: string, place: Place, id: string): string {
  return `plexus:unsaved:${path}:${person}:${place}:${id}`
}

beforeEach(() => {
  localStorage.clear()
  configuredAt('/plexus', 'anna')
})

afterEach(() => {
  vi.restoreAllMocks()
  localStorage.clear()
})

describe('the storage of unsaved edits', () => {
  // Fails without: write() and read() would not agree on the key and the stored form, so a kept entry would not come back.
  it('reads back what it wrote', () => {
    expect(write(entry())).toBe(true)
    expect(read('case', '7')).toEqual(entry({ written: read('case', '7')?.written }))
  })

  // Fails without: a person would be offered another person's edits.
  it('does not read or list another person\'s entry', () => {
    write(entry())
    configuredAt('/plexus', 'ben')

    expect(read('case', '7')).toBeNull()
    expect(listed()).toEqual([])
  })

  // Fails without: two dashboards of one origin would share drafts.
  it('keeps another dashboard path apart', () => {
    write(entry())
    configuredAt('/other', 'anna')

    expect(read('case', '7')).toBeNull()
  })

  // Fails without: a full storage would throw into the page instead of being a state it says.
  it('says false when the storage refuses a write, and throws nothing when it cannot be reached', () => {
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('full')
    })
    expect(write(entry())).toBe(false)
    vi.restoreAllMocks()

    vi.spyOn(window, 'localStorage', 'get').mockImplementation(() => {
      throw new Error('blocked')
    })
    expect(write(entry())).toBe(false)
    expect(read('case', '7')).toBeNull()
    expect(listed()).toEqual([])
    expect(() => {
      remove('case', '7')
      sweep(new Date())
    }).not.toThrow()
  })

  // Fails without: a host that turned the keeping off would still have edits written.
  it('writes nothing where no person is named', () => {
    configuredAt('/plexus', null)

    expect(keeps()).toBe(false)
    expect(write(entry())).toBe(false)
    expect(localStorage.length).toBe(0)
  })

  // Fails without: drafts of a past age and unreadable ones would stay for good.
  it('sweeps what is older than the days kept or cannot be read, of anyone, and leaves the rest', () => {
    const now = new Date()
    const old = (days: number): string => new Date(now.getTime() - days * DAY).toISOString()

    localStorage.setItem(key('/plexus', 'ben', 'case', 'old'), JSON.stringify(entry({ written: old(DAYS + 1) })))
    localStorage.setItem(key('/plexus', 'ben', 'case', 'young'), JSON.stringify(entry({ written: old(DAYS - 1) })))
    localStorage.setItem(key('/plexus', 'ben', 'case', 'broken'), 'not json')
    localStorage.setItem(key('/plexus', 'ben', 'case', 'shapeless'), JSON.stringify({ ...entry(), shape: undefined }))
    localStorage.setItem('plexus:clipboard', 'kept')
    localStorage.setItem(key('/other', 'ben', 'case', 'old'), JSON.stringify(entry({ written: old(DAYS + 1) })))

    sweep(now)

    expect(localStorage.getItem(key('/plexus', 'ben', 'case', 'young'))).not.toBeNull()
    expect(localStorage.getItem(key('/plexus', 'ben', 'case', 'old'))).toBeNull()
    expect(localStorage.getItem(key('/plexus', 'ben', 'case', 'broken'))).toBeNull()
    expect(localStorage.getItem(key('/plexus', 'ben', 'case', 'shapeless'))).toBeNull()
    expect(localStorage.getItem('plexus:clipboard')).toBe('kept')
    expect(localStorage.getItem(key('/other', 'ben', 'case', 'old'))).not.toBeNull()
  })

  // Fails without: the list would not show the latest edit first.
  it('lists the person\'s own, newest first', () => {
    write(entry({ id: 'a', written: '2026-12-01T10:00:00.000Z' }))
    write(entry({ id: 'b', written: '2026-12-03T10:00:00.000Z' }))
    write(entry({ id: 'c', place: 'skill', written: '2026-12-02T10:00:00.000Z' }))

    expect(listed().map((one) => one.id)).toEqual(['b', 'c', 'a'])
  })

  // Fails without: until() would not add the days kept to the written time, so the list would name the wrong last day.
  it('names the last day as the written time and the days kept', () => {
    expect(until(entry({ written: '2026-12-01T10:00:00.000Z' })).toISOString()).toBe(new Date(Date.parse('2026-12-01T10:00:00.000Z') + DAYS * DAY).toISOString())
  })

  describe('watch', () => {
    // Fails without: the head's count would not follow another tab.
    it('hears another tab\'s write and removal, as the window says them', () => {
      const heard = vi.fn()
      const stop = watch(heard)
      const own = key('/plexus', 'anna', 'case', 'a:b')
      const held = entry({ id: 'a:b' })

      window.dispatchEvent(new StorageEvent('storage', { key: own, newValue: JSON.stringify(held), storageArea: localStorage }))
      window.dispatchEvent(new StorageEvent('storage', { key: own, newValue: null, storageArea: localStorage }))
      window.dispatchEvent(new StorageEvent('storage', { key: key('/plexus', 'ben', 'case', 'x'), newValue: JSON.stringify(held), storageArea: localStorage }))

      expect(heard).toHaveBeenNthCalledWith(1, 'case', 'a:b', held)
      expect(heard).toHaveBeenNthCalledWith(2, 'case', 'a:b', null)
      expect(heard).toHaveBeenCalledTimes(2)
      stop()
    })

    // Fails without: a storage another tab cleared whole, which names no key, goes unheard; the count and the page would speak of drafts that are gone.
    it('hears the removal of all where another tab clears the storage, and of none where the session\'s is cleared', () => {
      const heard = vi.fn()
      const stop = watch(heard)

      window.dispatchEvent(new StorageEvent('storage', { key: null, storageArea: sessionStorage }))
      expect(heard).not.toHaveBeenCalled()

      window.dispatchEvent(new StorageEvent('storage', { key: null, storageArea: localStorage }))
      expect(heard.mock.calls).toEqual([[null, null, null]])
      stop()
    })

    // Fails without: the storage event does not fire in the writing tab, so its own count would stand still.
    it('hears this tab\'s own write and removal, and stops when told', () => {
      const heard = vi.fn()
      const stop = watch(heard)

      write(entry())
      remove('case', '7')

      expect(heard).toHaveBeenCalledTimes(2)
      expect(heard.mock.calls[0]?.[2]).toMatchObject({ id: '7' })
      expect(heard.mock.calls[1]).toEqual(['case', '7', null])

      stop()
      write(entry())
      expect(heard).toHaveBeenCalledTimes(2)
    })
  })
})
