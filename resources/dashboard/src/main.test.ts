import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { read, write } from './drafts/store'
import { draftEntry } from './drafts/testing'
import { configuredAt } from './testing'

vi.mock('./App.vue', () => ({ default: { render: () => null } }))
vi.mock('./router', () => ({ router: { install: () => {} } }))

const entry = (id: string, written: string) => draftEntry('skill', id, { written })

beforeEach(() => {
  vi.useFakeTimers({ toFake: ['Date'] })
  vi.setSystemTime(new Date('2026-12-23T10:00:00Z'))
  localStorage.clear()
  configuredAt('/plexus', 'anna')
  document.body.insertAdjacentHTML('beforeend', '<div id="plexus"></div>')
})

afterEach(() => {
  vi.useRealTimers()
  localStorage.clear()
  document.body.innerHTML = ''
})

// Fails without: a draft past its thirty days stays in the browser, counted and listed, for as long as the storage does.
it('removes the drafts older than thirty days as the dashboard starts', async () => {
  write(entry('old', '2026-11-22T10:00:00Z'))
  write(entry('young', '2026-11-24T10:00:00Z'))

  await import('./main')

  expect(read('skill', 'old')).toBeNull()
  expect(read('skill', 'young')).not.toBeNull()
})
