import { expect, it } from 'vitest'
import canvas from './pages/Canvas.vue?raw'
import filesSource from './knowledge/files.ts?raw'
import writeSource from './knowledge/write.ts?raw'
import { noteProblem } from './evaluations/overrule'
import { descriptionCount } from './knowledge/write'
import { LINE, NOTE } from './limits'

// Fails without: the server's two lengths (Lengths::NOTE, Lengths::LINE) named once here; a page that counts otherwise refuses what the server takes.
it('names the longest note and the longest stored line', () => {
  expect(NOTE).toBe(2000)
  expect(LINE).toBe(255)
})

it('is what the overrule note and the canvas note are held to', () => {
  expect(noteProblem('a'.repeat(NOTE))).toBeNull()
  expect(noteProblem('a'.repeat(NOTE + 1))).toBe(`The note is too long: ${NOTE} characters at most.`)
  expect(canvas).toContain(':maxlength="NOTE"')
  expect(canvas).not.toContain('maxlength="2000"')
})

it('is what a description and a file name are held to', () => {
  expect(descriptionCount('a'.repeat(LINE)).over).toBe(false)
  expect(descriptionCount('a'.repeat(LINE + 1))).toEqual({ text: `${LINE + 1} of ${LINE} characters.`, over: true })
  expect(writeSource).not.toMatch(/const LIMIT = 255/)
  expect(filesSource).not.toMatch(/MAX_NAME_BYTES = 255/)
})
